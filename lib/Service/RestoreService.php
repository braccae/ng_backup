<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

use OCA\NgBackup\Db\Target;
use OCA\NgBackup\Repository\Repository;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;

/**
 * Restoring from a snapshot.
 *
 * User files (data/<uid>/files/...) are written through the Nextcloud Files API, so the file
 * cache, versions and trash stay consistent: an overwritten file becomes a version and a
 * removed file goes to the trash, which makes a restore itself reversible. Every file is
 * written to a temporary name first and only renamed into place after all its blobs were
 * decrypted and verified.
 *
 * Modes for user files:
 *  - new-folder (default): into "Restored <date>/<same path>", nothing existing is touched
 *  - merge:   into the original place, existing files are overwritten (old content kept as a version)
 *  - replace: like merge, and files that are not in the snapshot are moved to the trash
 */
final class RestoreService {
	public const MODE_NEW_FOLDER = 'new-folder';
	public const MODE_MERGE = 'merge';
	public const MODE_REPLACE = 'replace';

	/** @var array<string, true> folders of the current restore already cleared of stale temporaries */
	private array $cleaned = [];
	/** The current restore may meet files encrypted by server-side encryption (#33). */
	private bool $sseContext = false;

	public function __construct(
		private TargetService $targets,
		private IRootFolder $root,
		private LeaseService $leases,
		private \OCP\IUserManager $users,
		private \OCP\Encryption\IManager $encryption,
		private \OCP\Files\IMimeTypeDetector $mimeTypes,
		private BrowseCache $browseCache,
		private TeamFolders $teamFolders,
	) {
	}

	/** Shared lock on the location while restoring: a cleanup (exclusive) must not delete what is being read. */
	private function withSharedLock(Target $target, callable $fn, int $ttl = 600): mixed {
		try {
			return $this->leases->with(PruneService::lockKey($target), LeaseService::SHARED, $ttl, $fn);
		} catch (\OCP\Lock\LockedException) {
			throw new \RuntimeException('A cleanup of ' . $target->getName() . ' is running; try again later');
		}
	}

	/**
	 * Direct children (files and folders) of a path in a snapshot.
	 *
	 * @return list<array{name:string, type:string, size:int, mtime:int|null, files:int}>
	 */
	public function browse(Target $target, string $snapshotId, string $path = ''): array {
		// The listings come from the cache after the first folder; the location is only read to build it.
		$repo = null;
		return $this->browseCache->children($target, $snapshotId, trim($path, '/'),
			function () use (&$repo, $target, $snapshotId): iterable {
				self::longRead();
				$repo = $this->targets->repository($target);
				return $repo->entries($snapshotId);
			},
			function () use (&$repo, $target, $snapshotId): iterable {
				return ($repo ?? $this->targets->repository($target))->emptyDirs($snapshotId); // read along with the entries
			});
	}

	/**
	 * Reading what browse() keeps (the file list, the names in the database dump) can take minutes on
	 * a large server, more than a web request may: it goes on, also when the browser stops waiting,
	 * so that it is kept and the folder opens at once the next time.
	 */
	private static function longRead(): void {
		@set_time_limit(0);
		ignore_user_abort(true);
	}

	/**
	 * A Team folder keeps the older versions of a file under the file's number ("<id>/<time>", see
	 * historyNames()). When its version folder (TeamFolders::historyRoot()) is listed, the path of
	 * each file is added as 'label', from the file cache in the restore point's database dump: read
	 * once, then kept with the listings (BrowseCache::names()). Labelled items come first, by label.
	 *
	 * @param list<array{name:string, type:string, size:int, mtime:int|null, files:int}> $items browse() of $path
	 * @return array{0: list<array{name:string, type:string, size:int, mtime:int|null, files:int, label?:string}>, 1: ?string}
	 *         the items, and why the names could not be read (the numbers are shown then)
	 */
	public function versionLabels(Target $target, string $snapshotId, string $path, array $items): array {
		$path = trim($path, '/');
		if (!preg_match('#^data/__groupfolders/(?:versions/(\d+)|(\d+)/versions)$#', $path, $m)) {
			return [$items, null];
		}
		$id = (int)($m[1] !== '' ? $m[1] : $m[2]);
		if ($this->teamFolders->historyRoot($id, 'versions') !== $path) {
			return [$items, null];
		}
		$ids = [];
		foreach ($items as $item) {
			if ($item['type'] === 'dir' && preg_match('/^\d+$/', $item['name'])) {
				$ids[] = (int)$item['name'];
			}
		}
		if ($ids === []) {
			return [$items, null];
		}
		// How the file cache names its files: on a storage of its own, or in the root storage (as restoreHistory())
		$prefix = ($this->teamFolders->find($id)['separate'] ?? false) ? 'files/' : '__groupfolders/' . $id . '/';
		try {
			$names = $this->browseCache->names($target, $snapshotId, $path . "\n" . $prefix,
				function () use ($target, $snapshotId, $ids, $prefix): array {
					self::longRead();
					return EncryptedFiles::teamPaths($this->targets->repository($target), $snapshotId, $ids, $prefix);
				});
		} catch (\Throwable $e) {
			return [$items, $e->getMessage()];
		}
		foreach ($items as &$item) {
			if ($item['type'] === 'dir' && preg_match('/^\d+$/', $item['name']) && isset($names[(int)$item['name']])) {
				$item['label'] = $names[(int)$item['name']];
			}
		}
		unset($item);
		usort($items, static function (array $a, array $b): int {
			if (isset($a['label']) !== isset($b['label'])) {
				return isset($a['label']) ? -1 : 1;
			}
			return strnatcasecmp($a['label'] ?? '', $b['label'] ?? '') ?: strnatcmp($a['name'], $b['name']);
		});
		return [$items, null];
	}

	/**
	 * Restore user files from "data/<uid>/files[/<path>]" into that user's Nextcloud files.
	 *
	 * @return array{restored:int, trashed:int, target:string}
	 */
	public function restoreUserFiles(Target $target, string $snapshotId, string $logicalPath, string $mode = self::MODE_NEW_FOLDER, ?callable $progress = null, ?array &$skipped = null, ?string $by = null): array {
		return $this->restorePaths($target, $snapshotId, [$logicalPath], $mode, $progress, $skipped, $by);
	}

	/**
	 * Restore several files and folders of one folder in one go, as restoreUserFiles() does one:
	 * the same mode for all, and with new-folder all in the same new folder. See selectionKind().
	 *
	 * @param list<string> $paths
	 * @return array{restored:int, trashed:int, target:string}
	 */
	public function restorePaths(Target $target, string $snapshotId, array $paths, string $mode = self::MODE_NEW_FOLDER, ?callable $progress = null, ?array &$skipped = null, ?string $by = null): array {
		$kind = $this->selectionKind($paths);
		if ($kind === null || $paths === []) {
			throw new \InvalidArgumentException(count($paths) > 1
				? 'Select files and folders in one folder, of one user, Team folder, trash or version history'
				: 'Expected a path like data/<user>/files/..., data/<user>/files_trashbin/files/..., data/<user>/files_versions/..., or the files, trash or versions of a Team folder (data/__groupfolders/<id>/...)');
		}
		return $this->withSharedLock($target, function (callable $refresh) use ($target, $snapshotId, $paths, $kind, $mode, $progress, &$skipped, $by) {
			$last = time();
			// Keep the lease alive while files are being written.
			$beat = function (int $done, int $total, string $name) use ($refresh, $progress, &$last): void {
				if (time() - $last >= 60) {
					$refresh();
					$last = time();
				}
				if ($progress !== null) {
					$progress($done, $total, $name);
				}
			};
			return $this->doRestoreUserFiles($target, $snapshotId, $paths, $kind, $mode, $beat, $skipped, $by);
		// Refreshed per file written; reading the file list of a large restore point first, or a run
		// of files that cannot be read, can take longer than 10 minutes without one.
		}, 7200);
	}

	/**
	 * What a path in a restore point restores to through Nextcloud, or null when it cannot:
	 * - files: data/<user>/files[/...], into the user's files (all modes);
	 * - trash: data/<user>/files_trashbin/files[/...], the user's deleted files, into a new folder;
	 * - versions: data/<user>/files_versions[/...], older versions of the user's files, into a new folder;
	 * - team: the files of a Team folder that exists here, into it (all modes, see TeamFolders);
	 * - team-trash, team-versions: the deleted files and older versions of such a Team folder, into a
	 *   new folder in it.
	 */
	public function restoreKind(string $path): ?string {
		if (!Repository::isSafePath($path)) {
			return null;
		}
		foreach (['trash', 'versions'] as $part) {
			if (preg_match('#^data/__groupfolders/(?:' . $part . '/(\d+)|(\d+)/' . $part . ')(?:/|$)#', $path, $m)) {
				$root = $this->teamFolders->historyRoot((int)($m[1] !== '' ? $m[1] : $m[2]), $part);
				if ($root !== null && ($path === $root || str_starts_with($path, $root . '/'))) {
					return 'team-' . $part;
				}
				// else perhaps a folder "trash" in the files of a Team folder without separate storage
			}
		}
		if (preg_match('#^data/__groupfolders/(\d+)(?:/|$)#', $path, $m)) {
			$root = $this->teamFolders->sourceRoot((int)$m[1]);
			return $root !== null && ($path === $root || str_starts_with($path, $root . '/')) ? 'team' : null;
		}
		if (preg_match('#^data/[^/]+/files(/.*)?$#', $path)) {
			return 'files';
		}
		if (preg_match('#^data/[^/]+/files_trashbin/files(/.*)?$#', $path)) {
			return 'trash';
		}
		if (preg_match('#^data/[^/]+/files_versions(/.*)?$#', $path)) {
			return 'versions';
		}
		return null;
	}

	/**
	 * What a selection restores to (see restoreKind()), or null when it cannot be restored in one go:
	 * one path, or several in the same folder, which is itself in the files of one user or Team
	 * folder, or in one trash or version history.
	 *
	 * @param list<string> $paths
	 */
	public function selectionKind(array $paths): ?string {
		if ($paths === [] || count(array_unique($paths)) !== count($paths)) {
			return null;
		}
		if (count($paths) === 1) {
			return $this->restoreKind($paths[0]);
		}
		$parent = dirname($paths[0]);
		$kind = $this->restoreKind($parent);
		foreach ($paths as $path) {
			if (dirname($path) !== $parent || $this->restoreKind($path) !== $kind) {
				return null;
			}
		}
		return $kind;
	}

	/**
	 * @param non-empty-list<string> $paths checked by selectionKind()
	 * @param array<string, string>|null $skipped see Repository::restore()
	 */
	private function doRestoreUserFiles(Target $target, string $snapshotId, array $paths, string $kind, string $mode, ?callable $progress, ?array &$skipped, ?string $by): array {
		if (self::isHistory($kind)) {
			if ($mode !== self::MODE_NEW_FOLDER) {
				throw new \InvalidArgumentException('Deleted files and older versions are restored into a new folder only (mode new-folder)');
			}
			return $this->restoreHistory($target, $snapshotId, $paths, $kind, $progress, $skipped, $by);
		}
		// Several: the folder they are in, restored with only them in it.
		$only = count($paths) > 1 ? array_map(static fn (string $p): string => substr($p, (int)strrpos($p, '/') + 1), $paths) : null; // basename() depends on the locale
		$logicalPath = $only === null ? $paths[0] : dirname($paths[0]);
		if ($kind === 'team') {
			preg_match('#^data/__groupfolders/(\d+)#', $logicalPath, $m);
			$id = (int)$m[1];
			$root = (string)$this->teamFolders->sourceRoot($id);
			[$base, $writer] = $this->teamFolders->writableFolder($id, $by);
			return $this->restoreInto($target, $snapshotId, $base, $root, trim(substr($logicalPath, strlen($root)), '/'), null, $mode, $progress, $skipped,
				'Team folder ' . $base->getName() . ' (written as ' . $writer . ')', $only);
		}
		if ($kind !== 'files' || !preg_match('#^data/([^/]+)/files(?:/(.*))?$#', $logicalPath, $m)) {
			throw new \InvalidArgumentException('Expected a path like data/<user>/files/..., data/<user>/files_trashbin/files/..., data/<user>/files_versions/... or the files of a Team folder (data/__groupfolders/<id>/...)');
		}
		[$uid, $rel] = [$m[1], trim($m[2] ?? '', '/')];
		return $this->restoreInto($target, $snapshotId, $this->root->getUserFolder($uid), 'data/' . $uid . '/files', $rel, $uid, $mode, $progress, $skipped, $uid, $only);
	}

	/**
	 * Restore $root/$rel of the restore point into $base (a user's files or a Team folder).
	 *
	 * @param string|null $uid the user whose files these are; null for a Team folder (its files
	 *                         encrypted by server-side encryption are then refused, per file)
	 * @param array<string, string>|null $skipped see Repository::restore()
	 * @param list<string>|null $only names in $rel: only these are restored, as if they were all it holds
	 * @return array{restored:int, trashed:int, target:string}
	 */
	private function restoreInto(Target $target, string $snapshotId, Folder $userFolder, string $root, string $rel, ?string $uid, string $mode, ?callable $progress, ?array &$skipped, string $label, ?array $only = null): array {
		$repo = $this->targets->repository($target);
		$source = $root . ($rel === '' ? '' : '/' . $rel);
		$selected = $only === null ? null : array_flip($only);
		// Whether a path relative to $source is part of the restore ('' is $source itself)
		$within = static fn (string $relative): bool => $selected === null || ($relative !== '' && isset($selected[explode('/', $relative, 2)[0]]));

		$entries = [];
		$single = false;
		// Server-side encryption (#33): the keys of the files, under files_encryption/keys/files/<same path>/.
		// (a Team folder: none, see restoreInto()'s $uid)
		$keysSource = $uid === null ? "\0" : 'data/' . $uid . '/files_encryption/keys/files' . ($rel === '' ? '' : '/' . $rel);
		$keyEntries = [];
		$userPrefix = dirname($root) . '/'; // data/<user>/, or the Team folder's own folder
		$inUser = false;
		foreach ($repo->entries($snapshotId) as $e) {
			// Entries come depth first, so everything of this user (Team folder) is together: past it, stop.
			if (str_starts_with($e['p'], $userPrefix)) {
				$inUser = true;
			} elseif ($inUser) {
				break;
			}
			if ($e['p'] === $source && $selected === null) {
				$single = true;
				$entries[''] = $e;
			} elseif (str_starts_with($e['p'], $source . '/') && $within(substr($e['p'], strlen($source) + 1))) {
				$entries[substr($e['p'], strlen($source) + 1)] = $e;
			} elseif (str_starts_with($e['p'], $keysSource . '/') && $within(substr($e['p'], strlen($keysSource) + 1))) {
				$keyEntries[substr($e['p'], strlen($keysSource) + 1)] = $e;
			}
		}
		if ($single) {
			$entries = ['' => $entries['']];
		}
		$encrypted = [];
		// With encryption on here, or keys in the restore point, a file can be encrypted even when
		// its keys are missing (unreadable at the backup): writeFile() then refuses its bytes.
		$this->sseContext = $keyEntries !== [] || $this->encryption->isEnabled() || $uid === null;
		if ($this->sseContext && $uid !== null) {
			try {
				// Only what is restored: an encrypted file next to the selection must not stop it.
				$encrypted = array_filter(EncryptedFiles::fromDump($repo, $snapshotId, $uid, $source),
					static fn ($relative): bool => $within((string)$relative), ARRAY_FILTER_USE_KEY);
			} catch (\RuntimeException $e) {
				if ($keyEntries !== []) {
					throw $e;
				}
				// no usable dump and no keys: plain files restore as usual, encrypted bytes are refused per file
			}
			if ($encrypted !== [] && !$this->encryption->isEnabled()) {
				throw new \RuntimeException('These files were encrypted by Nextcloud\'s server-side encryption when they were backed up, and it is off now: turn it on again (occ encryption:enable) to restore them, or restore them raw with occ backup:restore -d');
			}
			if ($encrypted !== [] && !self::usesMasterKey()) {
				// Per-user keys only open in that user's own session: not for an admin, occ or cron.
				throw new \RuntimeException('These files were encrypted with per-user keys (server-side encryption without a master key), which only open in the user\'s own session. NG Backup can restore them only with master key encryption (the default); restore them raw with occ backup:restore -d, or restore the whole server');
			}
		}
		// Folders without anything in them, relative to $source ('' when $source itself is one).
		/** @var array<array-key, int> $emptyDirs modification times; a folder called "2026" is an integer key */
		$emptyDirs = [];
		foreach ($single ? [] : $repo->emptyDirs($snapshotId) as [$dir, $mtime]) {
			if ($dir === $source && $selected === null) {
				$emptyDirs[''] = $mtime;
			} elseif (str_starts_with($dir, $source . '/') && $within(substr($dir, strlen($source) + 1))) {
				$emptyDirs[substr($dir, strlen($source) + 1)] = $mtime;
			}
		}
		if ($entries === [] && $emptyDirs === []) {
			throw new NotFoundException("Nothing at $source in snapshot $snapshotId");
		}
		if ($only !== null) {
			$found = [];
			foreach ([...array_keys($entries), ...array_keys($emptyDirs)] as $relative) {
				$found[explode('/', (string)$relative, 2)[0]] = true;
			}
			$absent = array_filter($only, static fn (string $name): bool => !isset($found[$name]));
			if ($absent !== []) {
				throw new NotFoundException('Not in snapshot ' . $snapshotId . ': ' . implode(', ', array_map(static fn (string $name): string => $source . '/' . $name, $absent)));
			}
		}

		// Where to write. new-folder mirrors the path under "Restored <date>" in the user's root.
		$parentRel = $single ? (dirname($rel) === '.' ? '' : dirname($rel)) : $rel;
		if ($mode === self::MODE_NEW_FOLDER) {
			$parentRel = trim(self::freshName($userFolder, 'Restored ' . date('Y-m-d H.i')) . '/' . $parentRel, '/');
		} elseif ($mode !== self::MODE_MERGE && $mode !== self::MODE_REPLACE) {
			throw new \InvalidArgumentException("Unknown mode $mode");
		}
		$destExisted = $parentRel === '' || $userFolder->nodeExists($parentRel);
		$dest = $this->ensureFolder($userFolder, $parentRel);
		/** @var array<array-key, array{p:string, s:int, m:int, b:list<string>}> $names a file called "2026" is an integer key */
		$names = $single ? [basename($rel) => $entries['']] : $entries;

		// The folders with something in them that this restore creates get their time back; one that
		// was already there keeps its own, as its content changes now. Noted before anything is written.
		/** @var array<array-key, int> $newFolders a folder called "2026" is an integer key */
		$newFolders = [];
		foreach ($single ? [] : $repo->folderTimes($snapshotId) as [$dir, $mtime]) {
			$relative = $dir === $source ? '' : (str_starts_with($dir, $source . '/') ? substr($dir, strlen($source) + 1) : null);
			if ($relative !== null && $within($relative) && ($relative === '' ? !$destExisted : !$dest->nodeExists($relative))) {
				$newFolders[$relative] = $mtime;
			}
		}

		$this->cleaned = [];
		$restored = 0;
		foreach ($names as $relPath => $entry) {
			// for a single file its entry is under '' in $encrypted and $keyEntries
			$sourceRel = $single ? '' : (string)$relPath;
			try {
				if (isset($encrypted[$sourceRel])) {
					$this->writeEncryptedFile($repo, (string)$uid, $userFolder, $dest, (string)$relPath, $entry,
						$encrypted[$sourceRel], EncryptedFiles::keysOf($keyEntries, $sourceRel));
				} else {
					$this->writeFile($repo, $dest, (string)$relPath, $entry);
				}
			} catch (\OCA\NgBackup\Repository\RepositoryException|\OCA\NgBackup\Backend\BackendException|\OCA\NgBackup\Crypto\CryptoException $e) {
				// Damaged or missing on the location (writeFile removed its temporary)
				if ($skipped === null) {
					throw $e;
				}
				$skipped[$entry['p']] = $e->getMessage();
				continue;
			}
			$restored++;
			if ($progress !== null) {
				$progress($restored, count($names), (string)$relPath);
			}
		}

		foreach ($emptyDirs as $dir => $mtime) {
			$dir = (string)$dir;
			$existed = $dir === '' ? $destExisted : $dest->nodeExists($dir); // one that is there keeps its own time
			$folder = $this->ensureFolder($dest, $dir);
			if (!$existed) {
				$folder->touch($mtime);
			}
			if ($progress !== null) {
				$progress($restored, count($names), $dir); // keeps the lease alive too
			}
		}

		$trashed = 0;
		if ($mode === self::MODE_REPLACE && !$single) {
			$keep = array_flip(array_keys($names)) + $emptyDirs;
			if ($selected === null) {
				$trashed = $this->trashExtras($dest, '', $keep);
			}
			// Only within the selected folders: what is next to them in this folder is not selected.
			foreach ($only ?? [] as $name) {
				if ($dest->nodeExists($name) && ($node = $dest->get($name)) instanceof Folder && (isset($emptyDirs[$name]) || self::hasUnder($keep, $name))) {
					$trashed += $this->trashExtras($node, $name, $keep);
				}
			}
		}
		// Last and deepest first: a change in a folder also touches the folders above it.
		foreach (array_reverse($newFolders, true) as $dir => $mtime) {
			$this->ensureFolder($dest, (string)$dir)->touch($mtime);
			if ($progress !== null) {
				$progress($restored, count($names), (string)$dir); // keeps the lease alive too
			}
		}
		return ['restored' => $restored, 'trashed' => $trashed, 'target' => $label . ':' . $userFolder->getRelativePath($dest->getPath())];
	}

	/**
	 * Deleted files (data/<user>/files_trashbin/files/...) or older versions
	 * (data/<user>/files_versions/...) of a user, into a new folder in the user's files, or those of a
	 * Team folder (TeamFolders::historyRoot()) into a new folder in the Team folder:
	 * "Restored <date> (deleted files)" with "report (deleted <date>).odt", or
	 * "Restored <date> (versions)" with "report (version <date>).odt", each in its own folder
	 * path. Not back into the trash or the version history: those have their own records.
	 *
	 * @param non-empty-list<string> $paths in one folder (selectionKind())
	 * @param array<string, string>|null $skipped see Repository::restore()
	 * @return array{restored:int, trashed:int, target:string}
	 */
	private function restoreHistory(Target $target, string $snapshotId, array $paths, string $kind, ?callable $progress, ?array &$skipped, ?string $by = null): array {
		$hit = []; // the selected paths that something was found for
		$selected = static function (string $path) use ($paths, &$hit): bool {
			foreach ($paths as $p) {
				if ($path === $p || str_starts_with($path, $p . '/')) {
					$hit[$p] = true;
					return true;
				}
			}
			return false;
		};
		$trash = $kind === 'trash' || $kind === 'team-trash';
		if ($kind === 'team-trash' || $kind === 'team-versions') {
			preg_match('#^data/__groupfolders/(?:(?:trash|versions)/)?(\d+)#', $paths[0], $m);
			$id = (int)$m[1];
			$root = (string)$this->teamFolders->historyRoot($id, $trash ? 'trash' : 'versions');
			[$userFolder, $writer] = $this->teamFolders->writableFolder($id, $by);
			$label = 'Team folder ' . $userFolder->getName() . ' (written as ' . $writer . ')';
			$userPrefix = $root . '/';
			// How the file cache names its files: on a storage of its own, or in the root storage
			$cachePrefix = ($this->teamFolders->find($id)['separate'] ?? false) ? 'files/' : '__groupfolders/' . $id . '/';
		} else {
			preg_match('#^data/([^/]+)/#', $paths[0], $m);
			$uid = $m[1];
			$root = 'data/' . $uid . ($trash ? '/files_trashbin/files' : '/files_versions');
			/** @psalm-suppress MissingDependency IRootFolder extends a private interface; the same as for $this->root elsewhere */
			$userFolder = $this->root->getUserFolder($uid);
			$label = $uid;
			$userPrefix = 'data/' . $uid . '/';
		}
		$repo = $this->targets->repository($target);
		/** @var array<array-key, array{p:string, s:int, m:int, b:list<string>}> $found a file called "2026" is an integer key */
		$found = [];
		$inUser = false;
		foreach ($repo->entries($snapshotId) as $e) {
			if (str_starts_with($e['p'], $userPrefix)) {
				$inUser = true;
			} elseif ($inUser) {
				break;
			}
			if ($selected($e['p']) && str_starts_with($e['p'], $root . '/')) {
				$found[substr($e['p'], strlen($root) + 1)] = $e;
			}
		}
		$found = $this->historyNames($repo, $snapshotId, $kind, $found, $cachePrefix ?? '', $progress);
		/** @var array<array-key, int> $emptyDirs folders without anything in them, with their times (the trash only) */
		$emptyDirs = [];
		foreach ($trash ? $repo->emptyDirs($snapshotId) : [] as [$dir, $mtime]) {
			if ($selected($dir) && str_starts_with($dir, $root . '/')) {
				$emptyDirs[self::deletedName(substr($dir, strlen($root) + 1), true)] = $mtime;
			}
		}
		if ($found === [] && $emptyDirs === []) {
			throw new NotFoundException('No files at ' . implode(', ', $paths) . " in snapshot $snapshotId");
		}
		$absent = array_diff($paths, array_keys($hit));
		if ($absent !== []) {
			throw new NotFoundException("Not in snapshot $snapshotId: " . implode(', ', $absent));
		}
		$dest = $userFolder->newFolder(self::freshName($userFolder, 'Restored ' . date('Y-m-d H.i') . ($trash ? ' (deleted files)' : ' (versions)')));
		// Encrypted by server-side encryption: refused per file (restore those raw with occ backup:restore -d)
		$this->sseContext = true;
		$this->cleaned = [];
		$restored = 0;
		foreach ($found as $relPath => $entry) {
			try {
				$this->writeFile($repo, $dest, (string)$relPath, $entry);
			} catch (\OCA\NgBackup\Repository\RepositoryException|\OCA\NgBackup\Backend\BackendException|\OCA\NgBackup\Crypto\CryptoException $e) {
				if ($skipped === null) {
					throw $e;
				}
				$skipped[$entry['p']] = $e->getMessage();
				continue;
			}
			$restored++;
			if ($progress !== null) {
				$progress($restored, count($found), (string)$relPath);
			}
		}
		foreach ($emptyDirs as $dir => $mtime) {
			$this->ensureFolder($dest, (string)$dir)->touch($mtime);
			if ($progress !== null) {
				$progress($restored, count($found), (string)$dir); // keeps the lease alive too
			}
		}
		return ['restored' => $restored, 'trashed' => 0, 'target' => $label . ':' . $userFolder->getRelativePath($dest->getPath())];
	}

	/** Deleted files and older versions: restored into a new folder only. */
	public static function isHistory(?string $kind): bool {
		return in_array($kind, ['trash', 'versions', 'team-trash', 'team-versions'], true);
	}

	/**
	 * The names that deleted files and older versions get in the new folder, see restoreHistory().
	 * A Team folder keeps its versions per file id ("<id>/<time>"): the path comes from the file
	 * cache in the restore point's database dump, or else the id stays ("file <id>"): a file deleted
	 * before the backup, or a restore point without a dump.
	 *
	 * @param array<array-key, array{p:string, s:int, m:int, b:list<string>}> $found by path below the trash or version folder
	 * @param string $cachePrefix see EncryptedFiles::teamPaths()
	 * @return array<array-key, array{p:string, s:int, m:int, b:list<string>}>
	 */
	private function historyNames(Repository $repo, string $snapshotId, string $kind, array $found, string $cachePrefix, ?callable $progress): array {
		$paths = [];
		if ($kind === 'team-versions' && $found !== []) {
			$ids = [];
			foreach (array_keys($found) as $rel) {
				if (preg_match('#^(\d+)/#', (string)$rel, $m)) {
					$ids[(int)$m[1]] = true;
				}
			}
			try {
				$paths = EncryptedFiles::teamPaths($repo, $snapshotId, array_keys($ids), $cachePrefix,
					$progress === null ? null : static function () use ($progress, $found): void {
						$progress(0, count($found), '');
					}); // keeps the lease alive
			} catch (\Throwable $e) {
				// Before anything is written: a damaged dump is said, not hidden behind "file <id>" names.
				throw new \RuntimeException('The names of the older versions could not be read from the database in the restore point: ' . $e->getMessage(), 0, $e);
			}
		}
		$named = [];
		foreach ($found as $rel => $entry) {
			$rel = (string)$rel;
			$id = preg_match('#^(\d+)/(\d+)$#', $rel, $m) ? $m[1] : null;
			$name = match ($kind) {
				'trash', 'team-trash' => self::deletedName($rel),
				'team-versions' => self::versionName($id !== null ? ($paths[(int)$id] ?? 'file ' . $id) . '.v' . $m[2] : $rel),
				default => self::versionName($rel),
			};
			if ($id !== null && isset($named[$name])) {
				// a file called "file <id>", or a path that two ids had: in a folder per id instead of one lost
				$name = 'file ' . $id . '/' . $name;
				// that can clash too (a file that was called "file <id>/..."): numbered then
				for ($base = $name, $n = 2; isset($named[$name]); $n++) {
					$name = $base . ' (' . $n . ')';
				}
			}
			$named[$name] = $entry;
		}
		return $named;
	}

	/** A folder of its own for each restore: another restore point can have other content for the same name. */
	private static function freshName(Folder $in, string $base): string {
		$name = $base;
		for ($n = 2; $in->nodeExists($name); $n++) {
			$name = $base . ' ' . $n;
		}
		return $name;
	}

	/** "Folder.d1700000000/sub/a.txt" → "Folder (deleted <date>)/sub/a.txt": the first part carries the time it was deleted. */
	public static function deletedName(string $rel, bool $isDir = false): string {
		$parts = explode('/', $rel);
		if (preg_match('/^(.+)\.d(\d{9,11})$/', $parts[0], $m)) {
			$parts[0] = self::withSuffix($m[1], ' (deleted ' . date('Y-m-d H.i.s', (int)$m[2]) . ')', !$isDir && count($parts) === 1);
		}
		return implode('/', $parts);
	}

	/** "Docs/report.odt.v1700000000" → "Docs/report (version <date>).odt". */
	public static function versionName(string $rel): string {
		$parts = explode('/', $rel);
		$last = count($parts) - 1;
		if (preg_match('/^(.+)\.v(\d{9,11})$/', $parts[$last], $m)) {
			$parts[$last] = self::withSuffix($m[1], ' (version ' . date('Y-m-d H.i.s', (int)$m[2]) . ')', true);
		}
		return implode('/', $parts);
	}

	/** The suffix before a file's extension ("report (x).odt"), after a folder's name. */
	private static function withSuffix(string $name, string $suffix, bool $isFile): string {
		$dot = strrpos($name, '.');
		return $isFile && $dot !== false && $dot > 0 ? substr($name, 0, $dot) . $suffix . substr($name, $dot) : $name . $suffix;
	}

	/**
	 * Raw restore of any snapshot path to a local directory (administrators, disaster recovery).
	 *
	 * @param bool $stripPrefix write into $directory itself instead of $directory/$prefix (see
	 *             Repository::restore()); used to restore "data/" or "config/" straight into the
	 *             real data/config directory for occ backup:restore:full.
	 * @param bool $keepUnchanged leave files already in place with the snapshot's size and
	 *             modification time (see Repository::restore()): a full restore that runs again
	 *             goes on where it stopped
	 * @param bool $compareContent with $keepUnchanged, compare their content too (see Repository::restore())
	 */
	public function restoreToDirectory(Target $target, string $snapshotId, string $prefix, string $directory, bool $stripPrefix = false, ?callable $heartbeat = null, ?array &$skipped = null, bool $keepUnchanged = false, bool $compareContent = false): int {
		if ($prefix !== '' && !Repository::isSafePath($prefix)) {
			throw new \InvalidArgumentException('Invalid path: ' . $prefix);
		}
		if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
			throw new \OCA\NgBackup\Repository\RestoreTargetException("Cannot create $directory (disk full, or no permission?)");
		}
		return $this->withSharedLock($target, function (callable $refresh) use ($target, $snapshotId, $prefix, $directory, $stripPrefix, $heartbeat, &$skipped, $keepUnchanged, $compareContent): int {
			$own = LeaseService::throttled($refresh);
			$beat = static function () use ($own, $heartbeat): void {
				$own();
				if ($heartbeat !== null) {
					$heartbeat();
				}
			};
			return $this->targets->repository($target)->restore($snapshotId, $directory, trim($prefix, '/') === '' ? '' : trim($prefix, '/') . '/', $stripPrefix, $beat, $skipped, $keepUnchanged, $compareContent);
		}, 3600);
	}

	private function folderFor(Folder $dest, string $relPath): Folder {
		$dir = dirname($relPath);
		$folder = $dir === '.' ? $dest : $this->ensureFolder($dest, $dir);
		if (!isset($this->cleaned[$folder->getPath()])) {
			$this->removeStaleTemporaries($folder);
			$this->cleaned[$folder->getPath()] = true;
		}
		return $folder;
	}

	private function writeFile(Repository $repo, Folder $dest, string $relPath, array $entry): void {
		// each blob is verified on read
		$chunks = $repo->readBlobs($entry['b']);
		$this->writeContent($this->folderFor($dest, $relPath), $relPath,
			$this->sseContext ? self::refuseEncrypted($chunks, $relPath) : $chunks, (int)$entry['s'], (int)$entry['m']);
	}

	/**
	 * The content as it is, unless it starts as a file encrypted by server-side encryption: such
	 * bytes without their keys or version would be encrypted a second time (#33).
	 *
	 * @param iterable<string> $chunks
	 * @return \Generator<string>
	 */
	private static function refuseEncrypted(iterable $chunks, string $relPath): \Generator {
		$first = true;
		foreach ($chunks as $data) {
			if ($first && str_starts_with($data, EncryptedFiles::HEADER)) {
				$head = substr($data, 0, 8192);
				if (str_contains($head, 'oc_encryption_module') && str_contains($head, 'HEND')) {
					throw new \OCA\NgBackup\Repository\RepositoryException("$relPath was encrypted by server-side encryption, but its keys or encryption version are not in this restore point; restore it raw with occ backup:restore -d");
				}
			}
			$first = false;
			yield $data;
		}
	}

	/**
	 * A file that server-side encryption had encrypted (#33): its encrypted bytes and keys go back
	 * as they were, under a temporary name in the same folder, with the encryption version and
	 * size from the database dump. Reading it through the Files API then gives the content, which
	 * is written like any other file. The temporary is removed from disk and the file cache
	 * directly, so it does not end up in the user's trash.
	 *
	 * @param array{version: int, size: int} $info
	 * @param array<string, array> $keys "<module>/<key file>" => snapshot entry
	 */
	private function writeEncryptedFile(Repository $repo, string $uid, Folder $userFolder, Folder $dest, string $relPath, array $entry, array $info, array $keys): void {
		$folder = $this->folderFor($dest, $relPath);
		if ($keys === []) {
			throw new \OCA\NgBackup\Repository\RepositoryException("The encryption keys of $relPath are not in this restore point");
		}
		$user = $this->users->get($uid);
		if ($user === null) {
			throw new \RuntimeException("User $uid does not exist");
		}
		// The bytes go straight to disk, past Nextcloud's encryption: only the user's own home
		// storage on the local disk can take them that way (not a share or another mount).
		// (isLocal() says false here: the trash bin and encryption layers wrap the local storage.)
		$storage = $folder->getStorage();
		$homeId = 'home::' . $uid;
		$home = rtrim($user->getHome(), '/');
		$inUser = trim($userFolder->getRelativePath($folder->getPath()) ?? '', '/');
		if ($folder->getMountPoint()->getMountPoint() !== '/' . $uid . '/'
			|| $storage->getId() !== (strlen($homeId) > 64 ? md5($homeId) : $homeId)
			|| $folder->getInternalPath() !== trim('files/' . $inUser, '/')
			|| !is_dir($home . '/files/' . $inUser)) {
			throw new \RuntimeException("$relPath was encrypted by server-side encryption; it can only be restored into the user's own files on this server's disk, not into a share or another storage");
		}
		// Only a capped prefix of the file name: that one can already be near NAME_MAX (255 bytes).
		$stageName = '.' . Repository::restoreTemporaryPrefix(basename($relPath)) . '.ngb-restore-' . bin2hex(random_bytes(6));
		$stageRel = ($inUser === '' ? '' : $inUser . '/') . $stageName;
		$stageFile = $home . '/files/' . $stageRel;
		$stageKeys = $home . '/files_encryption/keys/files/' . $stageRel;
		try {
			if (!is_dir(dirname($stageFile))) {
				throw new \RuntimeException("The folder of $relPath is not on the local disk where it was expected");
			}
			$this->writeRaw($stageFile, $repo->readBlobs($entry['b']), (int)$entry['s'], $relPath);
			foreach ($keys as $keyPath => $keyEntry) {
				$this->writeRaw($stageKeys . '/' . $keyPath, $repo->readBlobs($keyEntry['b']), (int)$keyEntry['s'], $relPath . ' (key)');
			}
			$head = (string)file_get_contents($stageFile, false, null, 0, strlen(EncryptedFiles::HEADER));
			$isEncrypted = $head === EncryptedFiles::HEADER;
			// Into the file cache directly, with the encryption version and size from the dump: a scan
			// would go through the encryption layer, which then remembers the file as not encrypted.
			$internal = trim($folder->getInternalPath() . '/' . $stageName, '/');
			$cache = $storage->getCache();
			$cache->put($internal, [
				'mtime' => time(), 'storage_mtime' => (int)filemtime($stageFile),
				'size' => $isEncrypted ? $info['size'] : (int)$entry['s'],
				'mimetype' => $this->mimeTypes->detectPath($stageName),
				'etag' => bin2hex(random_bytes(8)),
				'permissions' => \OCP\Constants::PERMISSION_ALL & ~\OCP\Constants::PERMISSION_CREATE,
				'encrypted' => $isEncrypted, 'encryptedVersion' => $isEncrypted ? $info['version'] : 0,
				'unencrypted_size' => $isEncrypted ? $info['size'] : 0,
			]);
			$stage = $folder->get($stageName);
			if (!$stage instanceof File) {
				throw new \RuntimeException("Nextcloud does not see the restored file $relPath");
			}
			$in = $stage->fopen('rb');
			if (!is_resource($in)) {
				throw new \RuntimeException("Nextcloud cannot read the restored file $relPath");
			}
			try {
				$this->writeContent($folder, $relPath, self::chunks($in, $relPath), $isEncrypted ? $info['size'] : (int)$entry['s'], (int)$entry['m']);
			} finally {
				fclose($in);
			}
		} finally {
			// Put there past the Files API, removed the same way: not to the trash.
			@unlink($stageFile);
			self::removeTree($stageKeys);
			try {
				$storage->getCache()->remove(trim($folder->getInternalPath() . '/' . $stageName, '/'));
			} catch (\Throwable) {
				// a cache entry without a file: the next scan of this folder removes it
			}
		}
	}

	/** A folder of key files this restore made, with everything in it. */
	private static function removeTree(string $dir): void {
		if (!is_dir($dir)) {
			return;
		}
		$items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($items as $item) {
			$item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}
		@rmdir($dir);
	}

	/** Whether the Default Encryption Module uses one master key (its default) rather than keys per user. */
	private static function usesMasterKey(): bool {
		try {
			$value = \OCP\Server::get(\OCP\IAppConfig::class)->getValueString('encryption', 'useMasterKey', '1');
		} catch (\Throwable) {
			$value = \OCP\Server::get(\OCP\IAppConfig::class)->getValueBool('encryption', 'useMasterKey', true) ? '1' : '0';
		}
		return !in_array(strtolower(trim($value)), ['0', 'false', 'no'], true);
	}

	/**
	 * The content of a stream in parts; a read error (a wrong key or version) is a damaged file.
	 *
	 * @param resource $in
	 * @return \Generator<string>
	 */
	private static function chunks($in, string $relPath): \Generator {
		while (!feof($in)) {
			try {
				$data = fread($in, 1048576);
			} catch (\Throwable $e) {
				throw new \OCA\NgBackup\Repository\RepositoryException("Nextcloud cannot decrypt the restored file $relPath: " . $e->getMessage(), 0, $e);
			}
			if ($data === false) {
				throw new \OCA\NgBackup\Repository\RepositoryException("Nextcloud cannot decrypt the restored file $relPath");
			}
			if ($data !== '') {
				yield $data;
			}
		}
	}

	/** @param iterable<string> $chunks */
	private function writeRaw(string $file, iterable $chunks, int $size, string $what): void {
		if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0770, true) && !is_dir(dirname($file))) {
			throw new \RuntimeException("Cannot write $what (disk full, or no permission?)");
		}
		$out = fopen($file, 'xb');
		if ($out === false) {
			throw new \RuntimeException("Cannot write $what (disk full, or no permission?)");
		}
		$written = 0;
		foreach ($chunks as $data) {
			if (fwrite($out, $data) !== strlen($data)) {
				fclose($out);
				throw new \RuntimeException("Write failed for $what");
			}
			$written += strlen($data);
		}
		if (!fclose($out)) {
			throw new \RuntimeException("Write failed for $what");
		}
		if ($written !== $size) {
			throw new \OCA\NgBackup\Repository\RepositoryException("Size mismatch restoring $what");
		}
	}

	/**
	 * Write content to $folder/<name of $relPath>: to a temporary name first, renamed into place
	 * (or put into the existing file, whose content becomes a version) only when all of it was
	 * read and has the expected size.
	 *
	 * @param iterable<string> $chunks
	 */
	private function writeContent(Folder $folder, string $relPath, iterable $chunks, int $size, int $mtime): void {
		$name = basename($relPath);
		// Only a capped prefix of $name: that one can already be near NAME_MAX (255 bytes).
		$tmpName = '.' . Repository::restoreTemporaryPrefix($name) . '.ngb-restore-' . bin2hex(random_bytes(6));
		$tmp = $folder->newFile($tmpName);
		try {
			$out = $tmp->fopen('wb');
			$written = 0;
			foreach ($chunks as $data) {
				if (fwrite($out, $data) !== strlen($data)) {
					throw new \RuntimeException('Write failed for ' . $relPath);
				}
				$written += strlen($data);
			}
			if (!fclose($out)) {
				throw new \RuntimeException('Write failed for ' . $relPath);
			}
			if ($written !== $size) {
				throw new \OCA\NgBackup\Repository\RepositoryException("Size mismatch restoring $relPath");
			}
			if ($folder->nodeExists($name)) {
				$existing = $folder->get($name);
				if (!$existing instanceof File) {
					throw new \RuntimeException("$relPath exists and is not a file");
				}
				// Overwrite through the Files API: the current content becomes a version.
				$in = $tmp->fopen('rb');
				$existing->putContent($in);
				if (is_resource($in)) {
					fclose($in);
				}
				$tmp->delete();
				$existing->touch($mtime);
			} else {
				$tmp->move($folder->getPath() . '/' . $name);
				$folder->get($name)->touch($mtime);
			}
		} catch (\Throwable $e) {
			try {
				$tmp->delete();
			} catch (\Throwable) {
			}
			throw $e;
		}
	}

	/** See Repository::removeStaleTemporaries(): what a restore that was stopped left in this folder. */
	private function removeStaleTemporaries(Folder $folder): void {
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node instanceof File && Repository::isRestoreTemporary($node->getName())) {
				try {
					$node->delete();
				} catch (\Throwable) {
					// in the way of nothing: the new temporary gets a name of its own
				}
			}
		}
	}

	/** @param array<array-key, mixed> $keep */
	private static function hasUnder(array $keep, string $folder): bool {
		foreach (array_keys($keep) as $k) {
			if (str_starts_with((string)$k, $folder . '/')) {
				return true;
			}
		}
		return false;
	}

	private function trashExtras(Folder $folder, string $prefix, array $keep): int {
		$count = 0;
		foreach ($folder->getDirectoryListing() as $node) {
			$rel = $prefix === '' ? $node->getName() : $prefix . '/' . $node->getName();
			if ($node instanceof Folder) {
				$hasKept = isset($keep[$rel]); // a folder that was empty in the snapshot
				foreach (array_keys($keep) as $k) {
					if (str_starts_with((string)$k, $rel . '/')) {
						$hasKept = true;
						break;
					}
				}
				if ($hasKept) {
					$count += $this->trashExtras($node, $rel, $keep);
				} else {
					$node->delete(); // to the trash
					$count++;
				}
			} elseif (!isset($keep[$rel])) {
				$node->delete();
				$count++;
			}
		}
		return $count;
	}

	private function ensureFolder(Folder $base, string $path): Folder {
		$path = trim($path, '/');
		if ($path === '' || $path === '.') {
			return $base;
		}
		if ($base->nodeExists($path)) {
			$node = $base->get($path);
			if (!$node instanceof Folder) {
				throw new \RuntimeException("$path exists and is not a folder");
			}
			return $node;
		}
		return $base->newFolder($path);
	}
}
