<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

use OCA\NgBackup\AppInfo\Application;
use OCA\NgBackup\Db\DbDumper;
use OCA\NgBackup\Db\Target;
use OCA\NgBackup\Repository\Repository;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\LockedException;

/**
 * Only the database of a restore point, or a part of it (occ backup:restore:db): list its
 * tables, write tables to files to read, or put rows of some tables back on this running
 * installation. For a repair after a failed update or a mistake in one table, without a full
 * restore.
 */
final class RestoreDbService {
	/** Held while rows are put back, for the whole installation: see restoreLocked() */
	private const RESTORE_LOCK = 'ng_backup/restore-db';
	private const RESTORE_LOCK_SECONDS = 900;

	public function __construct(
		private TargetService $targets,
		private RestoreFullService $restoreFull,
		private LeaseService $leases,
		private IConfig $config,
		private IDBConnection $db,
	) {
	}

	/** @return array<string, int> the tables in the restore point's database dump, with their number of rows */
	public function tables(Target $target, string $snapshotId): array {
		$tables = [];
		$manifest = $this->withSharedLock($target, fn (): array => $this->manifest($this->targets->repository($target), $snapshotId));
		foreach ($manifest['tables'] as $name => $info) {
			$tables[$name] = $info['rows'] ?? 0;
		}
		ksort($tables);
		return $tables;
	}

	/**
	 * Write tables of the dump to $dir, one CSV file per table (<table>.csv, a header line with
	 * the column names). NULL is an empty field, binary columns are base64, and text that a
	 * spreadsheet would run as a formula gets a ' in front. Nothing in the database changes.
	 *
	 * @param list<string> $names tables, with or without the table prefix; empty: all
	 * @param array<string, string> $where column => value
	 * @return array<string, int> rows written per table
	 */
	public function export(Target $target, string $snapshotId, array $names, array $where, string $dir): array {
		// a cleanup must not repack what this reads
		return $this->withSharedLock($target, fn (callable $refresh): array => $this->exportLocked($target, $snapshotId, $names, $where, $dir, LeaseService::throttled($refresh)));
	}

	/**
	 * @param list<string> $names
	 * @param array<string, string> $where
	 * @return array<string, int>
	 */
	private function exportLocked(Target $target, string $snapshotId, array $names, array $where, string $dir, callable $beat): array {
		$repo = $this->targets->repository($target);
		$manifest = $this->manifest($repo, $snapshotId);
		$tables = $names === [] ? $manifest['tables'] : $this->pick($manifest, $names);
		$this->checkWhere($repo, $tables, $where);
		if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
			throw new \RuntimeException('Cannot create ' . $dir);
		}
		foreach (array_keys($tables) as $table) {
			if (file_exists($dir . '/' . $table . '.csv')) {
				throw new \RuntimeException("$dir/$table.csv already exists: choose an empty directory");
			}
		}
		$written = [];
		foreach ($tables as $table => $info) {
			$path = $dir . '/' . $table . '.csv';
			$old = umask(0077); // only for the owner, also in a directory that others can read
			try {
				$fh = fopen($path, 'xb');
			} finally {
				umask($old);
			}
			if ($fh === false) {
				throw new \RuntimeException('Cannot write ' . $path);
			}
			try {
				$n = 0;
				$read = 0;
				$header = false;
				foreach (DbDumper::rows($repo, $info) as [$columns, $binary, $row]) {
					if (!$header) {
						self::writeCsv($fh, $columns, $path);
						$header = true;
					}
					if (++$read % 1000 === 0) {
						$beat(); // also while no row matches
					}
					if (!DbDumper::matches($columns, $row, $where)) {
						continue;
					}
					$out = [];
					foreach ($columns as $i => $col) {
						$value = $row[$i];
						$out[] = $value === null ? '' : (isset($binary[$col]) ? base64_encode((string)$value) : self::noFormula((string)$value));
					}
					self::writeCsv($fh, $out, $path);
					$n++;
				}
				if (!$header) {
					self::writeCsv($fh, DbDumper::columns($repo, $info), $path);
				}
				$written[$table] = $n;
			} finally {
				fclose($fh);
			}
		}
		return $written;
	}

	/**
	 * Put the rows of some tables back on this installation, in one transaction (see
	 * DbDumper::restoreRows()). Nextcloud is in maintenance mode meanwhile, and the restore waits
	 * until no other session is busy on the database, as a full restore does. When anything
	 * fails, nothing has changed and maintenance mode is off again (unless it was on before).
	 *
	 * @param list<string> $names tables, with or without the table prefix
	 * @param array<string, string> $where column => value
	 * @return array<string, array{deleted: int, inserted: int}>
	 */
	public function restore(Target $target, string $snapshotId, array $names, array $where, ?\Closure $notice = null): array {
		if ($names === []) {
			throw new \InvalidArgumentException('Name the tables to restore (--tables). To restore the whole database, use occ backup:restore:full on a fresh installation.');
		}
		$report = null;
		try {
			// The lock before the repository is opened: a cleanup must not repack what its index points at.
			return $this->withSharedLock($target, function (callable $refresh) use ($target, $snapshotId, $names, $where, $notice, &$report): array {
				return $this->restoreLocked($target, $snapshotId, $names, $where, $notice, LeaseService::throttled($refresh), $report);
			});
		} catch (DatabaseAlreadyRestoredException $e) {
			throw $e;
		} catch (\Throwable $e) {
			/** @psalm-suppress TypeDoesNotContainType set by reference in restoreLocked() */
			if ($report !== null) {
				throw new DatabaseAlreadyRestoredException('The rows were put back, but finishing up failed: ' . $e->getMessage(), 0, $e);
			}
			throw $e;
		}
	}

	/**
	 * @param list<string> $names
	 * @param array<string, string> $where
	 * @param array<string, array{deleted: int, inserted: int}>|null $report set once the rows are committed
	 * @return array<string, array{deleted: int, inserted: int}>
	 */
	private function restoreLocked(Target $target, string $snapshotId, array $names, array $where, ?\Closure $notice, callable $beat, ?array &$report): array {
		$prefix = $this->prefix();
		$repo = $this->targets->repository($target);
		$manifest = $this->manifest($repo, $snapshotId);
		$tables = $this->pick($manifest, $names);
		$dumper = new DbDumper($this->db->getInner(), $prefix);
		$existing = array_flip($this->db->getInner()->createSchemaManager()->listTableNames());
		$problems = [];
		foreach (array_keys($tables) as $table) {
			if (str_starts_with($table, $prefix . 'ngb_')) {
				$problems[] = "$table: NG Backup's own tables are not restored (they describe the backups this restore reads)";
			} elseif (!isset($existing[$table])) {
				$problems[] = "$table: does not exist here (an app that is not installed?)";
			} else {
				$extra = array_diff(DbDumper::columns($repo, $tables[$table]), $dumper->liveColumns($table));
				if ($extra !== []) {
					$problems[] = "$table: columns in the backup that this installation does not have: " . implode(', ', $extra);
				}
			}
		}
		if ($problems !== []) {
			throw new \RuntimeException("Nothing was changed:\n  " . implode("\n  ", $problems));
		}
		$this->checkWhere($repo, $tables, $where);
		$keep = [$prefix . 'appconfig' => ['appid', Application::APP_ID]];

		// One at a time on this installation, from before maintenance mode is read until it is off
		// again: two restores could otherwise switch it off for each other (the lock on the location is
		// shared). Short, as a restore that was killed leaves it; $beat() keeps it while this one works.
		try {
			return $this->leases->with(self::RESTORE_LOCK, LeaseService::EXCLUSIVE, self::RESTORE_LOCK_SECONDS,
				function (callable $refresh) use ($repo, $dumper, $tables, $where, $keep, $notice, $beat, &$report): array {
					$throttled = LeaseService::throttled($refresh);
					$both = static function () use ($beat, $throttled): void {
						$beat();
						$throttled();
					};
					return $this->restoreInMaintenance($repo, $dumper, $tables, $where, $keep, $notice, $both, $refresh, $report);
				});
		} catch (LockedException) {
			throw new \RuntimeException('Another occ backup:restore:db is putting rows back, or one was stopped by force (that clears by itself within '
				. intdiv(self::RESTORE_LOCK_SECONDS, 60) . ' minutes); try again later. Nothing was changed.');
		}
	}

	/**
	 * @param array<string, array{blobs: list<string>, ...}> $tables
	 * @param array<string, string> $where
	 * @param array<string, array{0: string, 1: string}> $keep
	 * @param array<string, array{deleted: int, inserted: int}>|null $report set once the rows are committed
	 * @return array<string, array{deleted: int, inserted: int}>
	 */
	private function restoreInMaintenance(Repository $repo, DbDumper $dumper, array $tables, array $where, array $keep, ?\Closure $notice, \Closure $beat, callable $refresh, ?array &$report): array {
		$wasInMaintenance = $this->config->getSystemValueBool('maintenance', false);
		$this->config->setSystemValue('maintenance', true);
		$failure = null;
		$done = [];
		try {
			$this->restoreFull->waitForOtherSessions($beat, $notice);
			$refresh(); // the rows go back in one transaction: others do not see a refresh in there
			$done = $report = $dumper->restoreRows($repo, $tables, $where, $keep, $beat);
		} catch (\Throwable $e) {
			$failure = $e;
		}
		// one transaction: after an error nothing changed, so the instance can open again
		if (!$wasInMaintenance) {
			try {
				$this->config->setSystemValue('maintenance', false);
			} catch (\Throwable $e) {
				$stuck = 'maintenance mode could not be switched off (' . $e->getMessage() . '): run occ maintenance:mode --off';
				if ($failure === null) {
					throw new DatabaseAlreadyRestoredException('The rows were put back, but ' . $stuck, 0, $e);
				}
				throw new \RuntimeException($failure->getMessage() . "\nAlso, " . $stuck, 0, $failure);
			}
		}
		if ($failure !== null) {
			throw $failure;
		}
		return $done;
	}

	/** Users choose part of this text (names, settings); numbers such as -1 stay as they are. */
	public static function noFormula(string $value): string {
		return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($value) ? "'" . $value : $value;
	}

	/**
	 * @param resource $fh
	 * @param list<string> $fields
	 */
	private static function writeCsv($fh, array $fields, string $path): void {
		if (fputcsv($fh, $fields, ',', '"', '') === false) {
			throw new \RuntimeException('Cannot write ' . $path);
		}
	}

	/**
	 * @template T
	 * @param callable(callable):T $fn
	 * @return T
	 */
	private function withSharedLock(Target $target, callable $fn): mixed {
		try {
			return $this->leases->with(PruneService::lockKey($target), LeaseService::SHARED, 7200, $fn);
		} catch (LockedException) {
			throw new \RuntimeException('A cleanup of ' . $target->getName() . ' is in progress; try again later');
		}
	}

	/** @return array{tables: array<string, array{blobs: list<string>, rows?: int, ...}>, ...} */
	private function manifest(Repository $repo, string $snapshotId): array {
		$meta = $repo->snapshotMeta($snapshotId);
		if (!isset($meta['db'])) {
			throw new \RuntimeException('This restore point has no database');
		}
		/** @var array{tables: array<string, array{blobs: list<string>, rows?: int}>} */
		return json_decode($repo->getObject((string)$meta['db']), true, 512, JSON_THROW_ON_ERROR);
	}

	private function prefix(): string {
		return $this->config->getSystemValueString('dbtableprefix', 'oc_');
	}

	/**
	 * The named tables of the dump; a name may leave out the table prefix of the server the
	 * backup was made on.
	 *
	 * @param list<string> $names
	 * @return array<string, array{blobs: list<string>, ...}>
	 */
	private function pick(array $manifest, array $names): array {
		$source = DbDumper::dumpPrefix($manifest) ?? $this->prefix();
		$picked = [];
		$unknown = [];
		foreach ($names as $name) {
			$name = trim($name);
			if ($name === '') {
				continue;
			}
			$table = isset($manifest['tables'][$name]) ? $name : $source . $name;
			if (!isset($manifest['tables'][$table])) {
				$unknown[] = $name;
				continue;
			}
			$picked[$table] = $manifest['tables'][$table];
		}
		if ($unknown !== []) {
			throw new \RuntimeException('Not in this restore point: ' . implode(', ', $unknown) . ' (occ backup:restore:db <location> <snapshot> lists its tables)');
		}
		if ($picked === []) {
			throw new \InvalidArgumentException('No tables named');
		}
		return $picked;
	}

	/**
	 * @param array<string, array{blobs: list<string>, ...}> $tables
	 * @param array<string, string> $where
	 */
	private function checkWhere(Repository $repo, array $tables, array $where): void {
		if ($where === []) {
			return;
		}
		foreach ($tables as $table => $info) {
			$missing = array_diff(array_keys($where), DbDumper::columns($repo, $info));
			if ($missing !== []) {
				throw new \RuntimeException("$table has no column " . implode(', ', $missing) . ' (--where)');
			}
		}
	}
}
