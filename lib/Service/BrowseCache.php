<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

use OCA\NgBackup\Db\Target;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;

/**
 * The folder listings of a restore point, kept in ng_backup's app data, so that browsing it in
 * the web interface does not read and decrypt the whole file list from the location again for
 * every folder that is opened. A restore point never changes, so a listing never goes stale.
 *
 * A listing file is gzip: a header line, then one line per folder with its direct children
 * ("<folder as JSON>\t<children as JSON>"), then an end line. Opening a folder reads the file up to
 * its line.
 *
 * Normally one file holds the whole restore point. When that does not fit in the memory limit
 * (budget()), the file list is still read once for the folder that was opened, and a marker file
 * ("….big") keeps that folder's own children. Each folder opened below it gets a file of its own
 * part of the tree when that fits, or a marker again, one level deeper each time. So a very large
 * restore point waits once for each large folder that is opened, not on every click.
 *
 * Only the files of the KEEP restore points written to last are kept; the folder is left out of
 * backups (BackupService::excludes()).
 */
final class BrowseCache {
	public const FOLDER = 'browse';
	private const KEEP = 5;
	private const HEADER = "ngb-browse 1\n";
	/** Last line of a listing: without it, a folder that is not found may be in the part that is missing. */
	private const END = "end\n";
	/** First line of a names file (names()). */
	private const NAMES = "ngb-names 1\n";
	/** Suffix of a listing's name: that part was too big to hold, only its own children are kept. */
	private const TOO_BIG = '.big';
	private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

	public function __construct(
		private IAppData $appData,
	) {
	}

	/**
	 * @param callable(): iterable<array{p:string, s:int, m:int, ...}> $entries the restore point's files
	 * @param callable(): iterable<array{0:string, 1:int}> $emptyDirs its empty folders
	 * @return list<array{name:string, type:string, size:int, mtime:int|null, files:int}>
	 */
	public function children(Target $target, string $snapshotId, string $dir, callable $entries, callable $emptyDirs): array {
		$base = sha1($target->getId() . '/' . $snapshotId);
		try {
			$folder = $this->folder();
			[$root, $found] = $this->cached($folder, $base, $dir);
		} catch (\Throwable) {
			$folder = null; // no app data: browsing works, only without the cache
			[$root, $found] = ['', null];
		}
		return $found ?? $this->build($folder, $base, $root, $dir, $entries, $emptyDirs, self::budget());
	}

	/**
	 * Names that go with a listing (RestoreService::versionLabels()): read once by $load, then kept
	 * next to the restore point's listings, and removed with them.
	 *
	 * @param string $key what the names are of
	 * @param callable(): array<int, string> $load
	 * @return array<int, string>
	 */
	public function names(Target $target, string $snapshotId, string $key, callable $load): array {
		$base = sha1($target->getId() . '/' . $snapshotId);
		$name = $base . '-names-' . sha1($key) . '.gz';
		try {
			$folder = $this->folder();
		} catch (\Throwable) {
			return $load(); // no app data: only without the cache
		}
		try {
			if ($folder->fileExists($name)) {
				$raw = @gzdecode($folder->getFile($name)->getContent());
				if (is_string($raw) && str_starts_with($raw, self::NAMES)) {
					$out = [];
					foreach ((array)json_decode(substr($raw, strlen(self::NAMES)), true, 2, JSON_THROW_ON_ERROR) as $id => $path) {
						if (is_string($path)) {
							$out[(int)$id] = $path;
						}
					}
					return $out;
				}
			}
		} catch (\Throwable) {
			// damaged or half written: read again
		}
		$names = $load();
		$this->write($folder, $base, $name, self::NAMES . json_encode((object)$names, self::JSON));
		return $names;
	}

	/**
	 * The children of $dir from a listing file (null: not there), and the part of the tree to build
	 * when they are not.
	 *
	 * @return array{0:string, 1:list<array{name:string, type:string, size:int, mtime:int|null, files:int}>|null}
	 */
	private function cached(ISimpleFolder $folder, string $base, string $dir): array {
		$whole = self::file($base, '');
		if ($folder->fileExists($whole)) {
			return ['', $this->lookup($folder, $whole, $dir)];
		}
		if (!$folder->fileExists($whole . self::TOO_BIG)) {
			return ['', null];
		}
		// Too big as a whole: the part of $dir or of a folder above it, if one was opened before.
		for ($at = $dir; ; $at = self::parent($at)) {
			$file = self::file($base, $at);
			if ($at !== '' && $folder->fileExists($file)) {
				return [$at, $this->lookup($folder, $file, $dir)];
			}
			if ($folder->fileExists($file . self::TOO_BIG)) {
				return [$dir, $at === $dir ? $this->lookup($folder, $file . self::TOO_BIG, $dir, false) : null];
			}
			if ($at === '') {
				return [$dir, null];
			}
		}
	}

	private static function file(string $base, string $root): string {
		return $root === '' ? $base . '.gz' : $base . '-' . sha1($root) . '.gz';
	}

	private static function parent(string $dir): string {
		$slash = strrpos($dir, '/');
		return $slash === false ? '' : substr($dir, 0, $slash);
	}

	/** Bytes the listings of one part of a restore point may take while they are built: a third of what is left. */
	private static function budget(): int {
		$raw = strtolower(trim((string)ini_get('memory_limit')));
		if ($raw === '' || $raw === '-1') {
			return 512 << 20;
		}
		$limit = (int)$raw * match (substr($raw, -1)) {
			'g' => 1 << 30,
			'm' => 1 << 20,
			'k' => 1 << 10,
			default => 1,
		};
		return max(16 << 20, intdiv($limit - memory_get_usage(), 3));
	}

	private function folder(): ISimpleFolder {
		try {
			return $this->appData->getFolder(self::FOLDER);
		} catch (NotFoundException) {
			return $this->appData->newFolder(self::FOLDER);
		}
	}

	/**
	 * @param bool $whole false for a marker file: a folder that is not in it is not known, rather than not there
	 * @return list<array{name:string, type:string, size:int, mtime:int|null, files:int}>|null null: the file cannot be used
	 */
	private function lookup(ISimpleFolder $folder, string $name, string $dir, bool $whole = true): ?array {
		try {
			$file = $folder->getFile($name);
			$fh = $file->read();
			if (!is_resource($fh)) {
				return null;
			}
			try {
				stream_filter_append($fh, 'zlib.inflate', STREAM_FILTER_READ, ['window' => 31]);
				if (@fgets($fh) !== self::HEADER) { // damaged: no notice in the log, it is built again
					return null;
				}
				$key = json_encode($dir, self::JSON) . "\t";
				$last = '';
				while (($line = @fgets($fh)) !== false) {
					$last = $line;
					if (str_starts_with($line, $key)) {
						return self::decode(substr($line, strlen($key)));
					}
				}
				return $whole && $last === self::END ? [] : null; // not a folder in this restore point, or cut off
			} finally {
				fclose($fh);
			}
		} catch (\Throwable) {
			return null; // damaged or half written: built again
		}
	}

	/** @return list<array{name:string, type:string, size:int, mtime:int|null, files:int}> */
	private static function decode(string $json): array {
		$out = [];
		/** @var list<array{0:string, 1:string, 2:int, 3:int|null, 4:int}> $rows */
		$rows = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
		foreach ($rows as [$n, $type, $size, $mtime, $files]) {
			$out[] = ['name' => $n, 'type' => $type, 'size' => $size, 'mtime' => $mtime, 'files' => $files];
		}
		return $out;
	}

	/**
	 * Reads the file list once for the part of the tree under $root, writes its listing file and
	 * returns the children of $dir (in that part). When the part does not fit in $budget, only the
	 * children of $dir are counted from then on, and written as $root's marker file.
	 *
	 * @param callable(): iterable<array{p:string, s:int, m:int, ...}> $entries
	 * @param callable(): iterable<array{0:string, 1:int}> $emptyDirs
	 * @return list<array{name:string, type:string, size:int, mtime:int|null, files:int}>
	 */
	private function build(?ISimpleFolder $folder, string $base, string $root, string $dir, callable $entries, callable $emptyDirs, int $budget): array {
		$prefix = $root === '' ? '' : $root . '/';
		/** @var array<array-key, array<array-key, array{0:string, 1:string, 2:int, 3:int|null, 4:int}>> $tree folder names that are numbers become int keys */
		$tree = [];
		/** @var array<array-key, array{0:string, 1:string, 2:int, 3:int|null, 4:int}>|null $children set when the tree does not fit, or cannot be kept */
		$children = $folder === null ? [] : null;
		$start = memory_get_usage();
		$n = 0;
		foreach ($entries() as $e) {
			if ($prefix !== '' && !str_starts_with($e['p'], $prefix)) {
				continue;
			}
			if ($children === null && ++$n % 4096 === 0 && memory_get_usage() - $start > $budget) {
				$children = $tree[$dir] ?? [];
				$tree = [];
			}
			if ($children !== null) {
				self::count($children, $dir, $e);
				continue;
			}
			$parts = explode('/', substr($e['p'], strlen($prefix)));
			$last = count($parts) - 1;
			$parent = $root;
			foreach ($parts as $i => $part) {
				$isFile = $i === $last;
				$tree[$parent][$part] ??= [$part, $isFile ? 'file' : 'dir', 0, null, 0];
				$tree[$parent][$part][2] += $e['s'];
				$tree[$parent][$part][4]++;
				if ($isFile) {
					$tree[$parent][$part][3] = $e['m'];
				}
				$parent = $parent === '' ? $part : $parent . '/' . $part;
			}
		}
		foreach ($emptyDirs() as [$path]) {
			if ($path === $root && $children === null) {
				$tree[$root] ??= []; // the opened folder itself is empty
				continue;
			}
			if ($prefix !== '' && !str_starts_with($path, $prefix)) {
				continue;
			}
			if ($children === null && ++$n % 4096 === 0 && memory_get_usage() - $start > $budget) {
				$children = $tree[$dir] ?? [];
				$tree = [];
			}
			if ($children !== null) {
				$under = $dir === '' ? '' : $dir . '/';
				if ($under === '' || str_starts_with($path, $under)) {
					$name = explode('/', substr($path, strlen($under)), 2)[0];
					$children[$name] ??= [$name, 'dir', 0, null, 0];
				}
				continue;
			}
			$parent = $root;
			foreach (explode('/', substr($path, strlen($prefix))) as $part) {
				$tree[$parent][$part] ??= [$part, 'dir', 0, null, 0];
				$parent = $parent === '' ? $part : $parent . '/' . $part;
				$tree[$parent] ??= [];
			}
		}

		if ($children !== null) {
			$line = self::line($dir, $children);
			try {
				if ($folder?->fileExists(self::file($base, $root))) {
					$folder->getFile(self::file($base, $root))->delete(); // a damaged one, it would come first
				}
			} catch (\Throwable) {
			}
			if ($root !== $dir) {
				$this->write($folder, $base, self::file($base, $root) . self::TOO_BIG, self::HEADER);
			}
			$this->write($folder, $base, self::file($base, $dir) . self::TOO_BIG, self::HEADER . $line);
			return self::decode(self::rowsOf($line));
		}
		if ($tree === []) {
			return []; // not a folder in this restore point
		}
		$out = self::HEADER;
		$result = [];
		foreach ($tree as $parent => $rows) {
			$line = self::line((string)$parent, $rows);
			$out .= $line;
			if ((string)$parent === $dir) {
				$result = self::decode(self::rowsOf($line));
			}
		}
		unset($tree);
		$this->write($folder, $base, self::file($base, $root), $out . self::END);
		return $result;
	}

	/**
	 * Counts a file in the children of $dir.
	 *
	 * @param array<array-key, array{0:string, 1:string, 2:int, 3:int|null, 4:int}> $children
	 * @param array{p:string, s:int, m:int, ...} $e
	 */
	private static function count(array &$children, string $dir, array $e): void {
		$under = $dir === '' ? '' : $dir . '/';
		if ($under !== '' && !str_starts_with($e['p'], $under)) {
			return;
		}
		$rest = substr($e['p'], strlen($under));
		$slash = strpos($rest, '/');
		$name = $slash === false ? $rest : substr($rest, 0, $slash);
		$children[$name] ??= [$name, $slash === false ? 'file' : 'dir', 0, null, 0];
		$children[$name][2] += $e['s'];
		$children[$name][4]++;
		if ($slash === false) {
			$children[$name][3] = $e['m'];
		}
	}

	/**
	 * One folder's line in a listing file, children sorted by name.
	 *
	 * @param array<array-key, array{0:string, 1:string, 2:int, 3:int|null, 4:int}> $children
	 */
	private static function line(string $dir, array $children): string {
		ksort($children, SORT_STRING);
		return json_encode($dir, self::JSON) . "\t" . json_encode(array_values($children), self::JSON) . "\n";
	}

	/** The children part of a line: the folder name is JSON, so it has no tab of its own. */
	private static function rowsOf(string $line): string {
		return rtrim(explode("\t", $line, 2)[1] ?? '[]', "\n");
	}

	private function write(?ISimpleFolder $folder, string $base, string $name, string $content): void {
		if ($folder === null) {
			return;
		}
		try {
			$gz = (string)gzencode($content, 6);
			if ($folder->fileExists($name)) {
				$folder->getFile($name)->putContent($gz); // a damaged one
			} else {
				$folder->newFile($name, $gz);
			}
			$this->trim($folder, $base);
		} catch (\Throwable) {
			// No room or no write access: browsing works, only without the cache.
		}
	}

	/** Keep the files of the KEEP restore points written to last, and those of $base. */
	private function trim(ISimpleFolder $folder, string $base): void {
		$files = $folder->getDirectoryListing();
		/** @var array<string, int> $latest restore point => last written */
		$latest = [];
		foreach ($files as $f) {
			$point = 'p' . substr($f->getName(), 0, 40); // 'p': never an int key
			$latest[$point] = max($latest[$point] ?? 0, $f->getMTime());
		}
		if (count($latest) <= self::KEEP) {
			return;
		}
		arsort($latest);
		$keep = array_slice(array_keys($latest), 0, self::KEEP);
		$keep[] = 'p' . $base;
		foreach ($files as $f) {
			if (!in_array('p' . substr($f->getName(), 0, 40), $keep, true)) {
				$f->delete();
			}
		}
	}
}
