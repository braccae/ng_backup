<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

use OCA\NgBackup\Job\TreeWalker;
use OCA\NgBackup\Repository\Repository;

/**
 * An in-place full restore puts the data directory back as a snapshot had it. What is there now
 * but not in the snapshot (made since, unknown to the restored database) is moved into a folder of
 * its own in the data directory, not deleted: the administrator decides what happens to it. That
 * folder is outside every user's files, so Nextcloud does not show it.
 */
final class StrayFiles {
	/** The folder in the data directory: "ngb-moved-<date>-<time>-<snapshot>". */
	public const FOLDER_PREFIX = 'ngb-moved-';

	/**
	 * What is in $dataDir and not in the snapshot: files, and folders the snapshot does not have
	 * (as one path: everything in them is new too). Paths relative to $dataDir.
	 *
	 * The data directory is walked in the order a backup walks it (TreeWalker), and the snapshot
	 * stores its files in that order too: the two are compared side by side, without a list of
	 * all files in memory. A snapshot in another order is compared through such a list instead.
	 *
	 * @param \Closure(): iterable<array{p: string, ...}> $entries a new pass over the snapshot's
	 *                                                           entries, in stored order
	 * @param list<string> $folders the snapshot's folders, logical ("data/...")
	 * @param list<string> $exclude logical paths and patterns that are left alone (as TreeWalker)
	 * @param list<string> $keep logical paths that are left alone too, with what is in them (what
	 *                           the backup could not read)
	 * @param bool $foldersComplete false: $folders may miss folders that were there (an old
	 *                              snapshot); a folder not in it is then gone through, not moved
	 * @return list<string>
	 */
	public static function find(string $dataDir, \Closure $entries, array $folders, array $exclude, ?callable $beat = null, array $keep = [], bool $foldersComplete = true): array {
		$dataDir = rtrim($dataDir, '/');
		$dirs = array_fill_keys($folders, true);
		$keepSet = array_fill_keys($keep, true);
		$ordered = true;
		$previous = null;
		$n = 0;
		foreach ($entries() as $entry) {
			if ($beat !== null && (++$n & 1023) === 0) {
				$beat();
			}
			$path = $entry['p'];
			if (!str_starts_with($path, 'data/')) {
				continue;
			}
			if ($previous !== null && TreeWalker::compare($previous, $path) >= 0) {
				$ordered = false;
			}
			$previous = $path;
			for ($dir = dirname($path); $dir !== 'data' && $dir !== '.' && !isset($dirs[$dir]); $dir = dirname($dir)) {
				$dirs[$dir] = true;
			}
		}
		$files = null;
		if (!$ordered) {
			$files = [];
			foreach ($entries() as $entry) {
				if ($beat !== null && (++$n & 1023) === 0) {
					$beat();
				}
				if (str_starts_with($entry['p'], 'data/')) {
					$files[$entry['p']] = true;
				}
			}
		}

		$cursor = null;
		$next = null;
		if ($files === null) {
			$cursor = (static function () use ($entries): \Generator {
				foreach ($entries() as $entry) {
					if (str_starts_with($entry['p'], 'data/')) {
						yield $entry['p'];
					}
				}
			})();
			$next = $cursor->valid() ? $cursor->current() : null;
		}

		$stray = [];
		$leftAlone = [];
		$unreadable = [];
		$inside = null; // a new folder: everything in it is new too
		$walker = new TreeWalker(['data' => $dataDir], $exclude, static function (string $logical) use (&$unreadable): void {
			$unreadable[] = $logical;
		}, true);
		foreach ($walker->walk() as $logical => $abs) {
			if ($beat !== null) {
				$beat();
			}
			if ($logical === 'data') {
				continue;
			}
			if ($inside !== null && str_starts_with($logical, $inside . '/')) {
				continue;
			}
			$inside = null;
			// A name a snapshot cannot hold, or what the backup could not read: the backup left it
			// out, so it was there. Left alone, with what is in it.
			if (!mb_check_encoding($logical, 'UTF-8') || !Repository::isSafePath($logical) || isset($keepSet[$logical])) {
				$inside = $logical;
				$leftAlone[] = $logical;
				continue;
			}
			if ($walker->atFolderWithContent() || (is_dir($abs) && !is_link($abs))) {
				if (!isset($dirs[$logical]) && $foldersComplete && !self::holdsLeftAlone($logical, $exclude, $keep)) {
					$stray[] = substr($logical, 5);
					$inside = $logical;
				}
				// A known folder, or one that holds something to leave alone: what is in it is
				// compared one by one.
				continue;
			}
			if ($files !== null) {
				$known = isset($files[$logical]);
			} else {
				while ($cursor !== null && $next !== null && TreeWalker::compare($next, $logical) < 0) {
					$cursor->next();
					$next = $cursor->valid() ? $cursor->current() : null;
				}
				$known = $next === $logical;
			}
			if (!$known) {
				$stray[] = substr($logical, 5);
			}
		}
		// A folder that cannot be listed may hold files made since, which the restore would then
		// leave in place: refused, unless it is moved or left alone as a whole anyway.
		$whole = [...$leftAlone, ...$keep, ...array_map(static fn (string $p): string => 'data/' . $p, $stray)];
		foreach ($unreadable as $logical) {
			if (!mb_check_encoding($logical, 'UTF-8') || !Repository::isSafePath($logical)) {
				continue; // a name a snapshot cannot hold: left alone, as above
			}
			foreach ($whole as $root) {
				if ($logical === $root || str_starts_with($logical, $root . '/')) {
					continue 2;
				}
			}
			throw new \RuntimeException('Cannot read the folder ' . substr($logical, 5) . ' in the data directory, so files made in it since the restore point cannot be found. Make it readable for the web server user, or move it out of the data directory, first. Nothing was changed.');
		}
		return $stray;
	}

	/**
	 * Whether something below folder $logical is excluded or kept: the folder cannot then be moved
	 * as a whole. A pattern's "*" matches one segment (as TreeWalker).
	 *
	 * @param list<string> $exclude
	 * @param list<string> $keep
	 */
	private static function holdsLeftAlone(string $logical, array $exclude, array $keep): bool {
		$prefix = $logical . '/';
		foreach ($keep as $path) {
			if (str_starts_with($path, $prefix)) {
				return true;
			}
		}
		$segments = explode('/', $logical);
		foreach ($exclude as $pattern) {
			$parts = explode('/', $pattern);
			if (count($parts) <= count($segments)) {
				continue; // matches the folder itself or above it: then it was not walked into
			}
			if (str_contains($pattern, '*')
				? fnmatch(implode('/', array_slice($parts, 0, count($segments))), $logical, FNM_PATHNAME)
				: str_starts_with($pattern, $prefix)) { // a path without "*" is compared as it is (as TreeWalker)
				return true;
			}
		}
		return false;
	}

	/**
	 * Refuse when the restore could not write a file of the snapshot where it belongs, once $stray
	 * is moved aside: a symbolic link on its path (the restore never writes through one), or a
	 * folder where the snapshot has a file that is not moved (an old snapshot without its folder
	 * list, or a folder that holds something left alone). Checked before anything changes, so the
	 * restore does not stop halfway at it.
	 *
	 * @param \Closure(): iterable<array{p: string, ...}> $entries
	 * @param list<string> $stray from find()
	 * @param list<string> $folders the snapshot's folders, logical ("data/..."): empty folders and
	 *                              folder times are written too
	 */
	public static function checkWritable(string $dataDir, \Closure $entries, array $stray, ?callable $beat = null, array $folders = []): void {
		$dataDir = rtrim($dataDir, '/');
		$moved = array_fill_keys($stray, true);
		$checked = [];
		$n = 0;
		foreach ($folders as $folder) {
			if (!str_starts_with($folder, 'data/')) {
				continue;
			}
			$prefix = '';
			foreach (explode('/', substr($folder, 5)) as $part) {
				$prefix = $prefix === '' ? $part : $prefix . '/' . $part;
				if (isset($moved[$prefix])) {
					break;
				}
				if (isset($checked[$prefix])) {
					continue;
				}
				$checked[$prefix] = true;
				self::checkFolder($dataDir, $prefix);
			}
		}
		foreach ($entries() as $entry) {
			$path = $entry['p'];
			if (!str_starts_with($path, 'data/')) {
				continue;
			}
			if ($beat !== null && (++$n & 1023) === 0) {
				$beat();
			}
			$relative = substr($path, 5);
			$parts = explode('/', $relative);
			$prefix = '';
			$freed = false; // under something that is moved aside: written fresh
			foreach ($parts as $i => $part) {
				$prefix = $prefix === '' ? $part : $prefix . '/' . $part;
				if (isset($moved[$prefix])) {
					$freed = true;
					break;
				}
				if ($i === count($parts) - 1 || isset($checked[$prefix])) {
					continue;
				}
				$checked[$prefix] = true;
				self::checkFolder($dataDir, $prefix);
			}
			if ($freed) {
				continue;
			}
			$abs = $dataDir . '/' . $relative;
			if (is_link($abs)) {
				throw new \RuntimeException("Cannot restore $relative: it is a symbolic link now. Move it away first. Nothing was changed.");
			}
			if (is_dir($abs)) {
				throw new \RuntimeException("Cannot restore $relative: it is a folder now, and a file in the restore point. Move the folder away first. Nothing was changed.");
			}
		}
	}

	/** A folder of the snapshot, $relative in $dataDir, that is not moved aside: it must be a real folder, or nothing yet. */
	private static function checkFolder(string $dataDir, string $relative): void {
		$abs = $dataDir . '/' . $relative;
		if (is_link($abs)) {
			throw new \RuntimeException("Cannot restore into $relative: it is a symbolic link now, and the restore does not write through one. Put the folder back in its place first. Nothing was changed.");
		}
		if (file_exists($abs) && !is_dir($abs)) {
			throw new \RuntimeException("Cannot restore into $relative: it is a file now, and a folder in the restore point. Move the file away first. Nothing was changed.");
		}
	}

	/**
	 * Refuse when one of $stray, or a folder in it, is on another file system than the data
	 * directory, or is a mount point: moving it would be a copy, or fail halfway on a mount inside
	 * it. A bind mount can have the same device number: the mount table is checked too.
	 *
	 * @param list<string> $stray
	 * @param list<string>|null $mounts absolute mount points; null: read from /proc/self/mountinfo
	 */
	public static function checkMovable(string $dataDir, array $stray, ?callable $beat = null, ?array $mounts = null): void {
		$dataDir = rtrim($dataDir, '/');
		$mounts ??= self::mountPoints();
		$resolved = $mounts === [] ? false : realpath($dataDir);
		$real = $resolved === false ? $dataDir : $resolved;
		foreach ($stray as $path) {
			$abs = $real . '/' . $path;
			foreach ($mounts as $mount) {
				if ($mount === $abs || str_starts_with($mount, $abs . '/')) {
					throw new \RuntimeException("Cannot move $path aside: " . ($mount === $abs ? 'it is' : substr($mount, strlen($real) + 1) . ' in it is')
						. ' a mount point. Nothing was changed.');
				}
			}
		}
		$stat = @stat($dataDir);
		$device = $stat === false ? null : $stat['dev'];
		foreach ($stray as $path) {
			$todo = [$path];
			while ($todo !== []) {
				$current = array_pop($todo);
				$abs = $dataDir . '/' . $current;
				$stat = @lstat($abs);
				if ($stat === false) {
					continue; // gone meanwhile
				}
				if ($device === null || $stat['dev'] !== $device) {
					throw new \RuntimeException("Cannot move $path aside: " . ($current === $path ? 'it is' : "$current in it is")
						. ' on another file system than the data directory (a mount?). Nothing was changed.');
				}
				if (is_dir($abs) && !is_link($abs)) {
					if ($beat !== null) {
						$beat();
					}
					$names = @scandir($abs);
					foreach ($names === false ? [] : $names as $name) {
						if ($name !== '.' && $name !== '..' && is_dir($abs . '/' . $name) && !is_link($abs . '/' . $name)) {
							$todo[] = $current . '/' . $name;
						}
					}
				}
			}
		}
	}

	/**
	 * The mount points of this system (Linux), real paths; none where that cannot be read.
	 *
	 * @return list<string>
	 */
	private static function mountPoints(): array {
		$lines = @file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES);
		$mounts = [];
		foreach ($lines === false ? [] : $lines as $line) {
			$fields = explode(' ', $line);
			if (isset($fields[4])) {
				// Spaces and the like are written as \040 (octal)
				$mounts[] = (string)preg_replace_callback('/\\\\([0-7]{3})/', static fn (array $m): string => chr((int)octdec($m[1])), $fields[4]);
			}
		}
		return $mounts;
	}

	/**
	 * Move $stray (from find()) into $dataDir/$folder, keeping their paths. All of them must be on
	 * the data directory's own file system (a rename, not a copy): checkMovable() first, before
	 * anything else changes.
	 *
	 * @param list<string> $stray
	 * @return array{files: int, folders: int}
	 */
	public static function move(string $dataDir, array $stray, string $folder): array {
		$dataDir = rtrim($dataDir, '/');
		$to = $dataDir . '/' . $folder;
		$counts = ['files' => 0, 'folders' => 0];
		foreach ($stray as $path) {
			$from = $dataDir . '/' . $path;
			if (!file_exists($from) && !is_link($from)) {
				continue;
			}
			$dest = $to . '/' . $path;
			$parent = dirname($dest);
			if (!is_dir($parent) && !@mkdir($parent, 0750, true) && !is_dir($parent)) {
				throw new \RuntimeException("Cannot create $parent (disk full, or no permission?)");
			}
			$isDir = is_dir($from) && !is_link($from);
			if (!@rename($from, $dest)) {
				throw new \RuntimeException("Cannot move $path to $folder");
			}
			$counts[$isDir ? 'folders' : 'files']++;
		}
		return $counts;
	}
}
