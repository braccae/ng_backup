<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

use OCA\NgBackup\Db\DbDumper;
use OCA\NgBackup\Db\OtherSessions;
use OCA\NgBackup\Db\Target;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\LockedException;

/**
 * Disaster recovery on a fresh Nextcloud installation (same major version): replace the
 * database, restore the data directory and merge the backed-up config.php (docs/DISASTER-RECOVERY.md).
 *
 * In place ($inPlace) it puts a running installation back as the snapshot had it: files that
 * are already right stay (by size and time, with $compareContent by content too), what was made
 * since goes aside (StrayFiles), and the database and config.php are replaced as on a fresh one.
 * The safety backup before it is the caller's (RestoreFull).
 */
final class RestoreFullService {
	/**
	 * Config keys that must keep pointing at THIS installation's actual, already-working
	 * database and data directory (set by occ maintenance:install), never at the old server's.
	 */
	/** App setting: when a full restore started that has not completed (see restoreFull()). */
	public const INTERRUPTED_KEY = 'restore_full_started';

	private const CONNECTION_KEYS = [
		'dbtype', 'dbhost', 'dbport', 'dbname', 'dbuser', 'dbpassword', 'dbpersistent',
		'dbtableprefix', 'dbdriveroptions', 'datadirectory',
		// set by restoreFull() itself for the length of the restore
		'maintenance',
	];

	public function __construct(
		private TargetService $targets,
		private RestoreService $restore,
		private LeaseService $leases,
		private IConfig $config,
		private IDBConnection $db,
		private IAppManager $appManager,
		private KeyService $keys,
		private BackupService $backups,
	) {
	}

	/** Apps that only exist in a particular setup and are never needed elsewhere. */
	private const ENVIRONMENT_APPS = ['nextcloud-aio'];

	/**
	 * Whether this installation can receive $snapshotId, all problems at once:
	 * - the same Nextcloud major version is required;
	 * - apps that were enabled at backup time but are not here (they work again once installed);
	 * - tables in the backup that do not exist here: a backup made from 1.0.0-rc.2 on records
	 *   their structure and the restore creates them, an older one cannot (missingTables).
	 *
	 * With $salvage, a database dump that cannot be read does not block: dbUnreadable says why, and
	 * the restore then salvages the files instead (see restoreFull()).
	 *
	 * @return array{ok:bool, currentMajor:string, snapshotMajor:string, missingApps:list<string>, missingTables:list<string>, prefixMismatch:?array{0:string, 1:string}, dbUnreadable?:string}
	 */
	public function checkCompatibility(Target $target, string $snapshotId, bool $skipMissingTables = false, bool $salvage = false): array {
		$repo = $this->targets->repository($target);
		$meta = $repo->snapshotMeta($snapshotId);
		$currentMajor = explode('.', $this->config->getSystemValueString('version'))[0];
		$snapshotMajor = explode('.', (string)($meta['nextcloud'] ?? ''))[0];
		$enabled = array_flip($this->appManager->getEnabledApps());
		$missingApps = array_values(array_diff(array_keys($meta['apps'] ?? []), array_keys($enabled), self::ENVIRONMENT_APPS));
		$missingTables = [];
		$prefixMismatch = null;
		$dbUnreadable = null;
		$manifest = null;
		if (isset($meta['db'])) {
			try {
				$manifest = json_decode($repo->getObject($meta['db']), true, 512, JSON_THROW_ON_ERROR);
			} catch (\Throwable $e) {
				if (!$salvage) {
					throw $e;
				}
				$dbUnreadable = 'the database dump cannot be read: ' . $e->getMessage();
			}
		}
		if (is_array($manifest)) {
			$prefix = $this->config->getSystemValueString('dbtableprefix', 'oc_');
			$sourcePrefix = DbDumper::dumpPrefix($manifest);
			if ($sourcePrefix !== null && $sourcePrefix !== $prefix) {
				$prefixMismatch = [$sourcePrefix, $prefix];
			}
			$dumper = new DbDumper($this->db->getInner(), $prefix);
			$missingTables = array_values(array_filter($dumper->missingTables($manifest),
				fn (string $t) => !isset($manifest['tables'][$t]['schema']) && !str_starts_with($t, $prefix . 'ngb_')));
		}
		return [
			'ok' => $currentMajor === $snapshotMajor && $prefixMismatch === null && ($missingTables === [] || $skipMissingTables),
			'currentMajor' => $currentMajor,
			'snapshotMajor' => $snapshotMajor,
			'missingApps' => $missingApps,
			'missingTables' => $prefixMismatch === null ? $missingTables : [],
			'prefixMismatch' => $prefixMismatch,
		] + ($dbUnreadable !== null ? ['dbUnreadable' => $dbUnreadable] : []);
	}

	/**
	 * With $salvage, restore whatever can be restored instead of stopping:
	 * - a file that cannot be read or decrypted is left out and listed (skipped);
	 * - when the database cannot be restored here (its dump is unreadable or damaged, or it does
	 *   not fit this installation), the fresh database stays as it is, and the data directory and
	 *   config of the backup go to a folder of their own (salvageDir) instead: the files are what
	 *   matters most, and putting Nextcloud back together from there is work by hand;
	 * - a config.php that cannot be read is not merged (configError).
	 *
	 * With $inPlace, what is in the data directory but not in the snapshot is moved aside first
	 * (moved: where to, and how much), and with $compareContent a file with the snapshot's size and
	 * time is only left when its content is the snapshot's too.
	 *
	 * @return array{dbReport:array, dataFiles:int, configKeys:int, dbConsistent:bool, missingApps:list<string>, maintenanceLeftOn:bool, skipped:array<string, string>, dbError:?string, salvageDir:?string, configError:?string, moved:?array{folder:string, files:int, folders:int}}
	 */
	public function restoreFull(Target $target, string $snapshotId, bool $skipMissingTables = false, bool $salvage = false, ?\Closure $notice = null, bool $inPlace = false, bool $compareContent = false): array {
		// Maintenance mode for the whole restore: background jobs (cron.php stops in maintenance
		// mode), page visits (AJAX cron) and users must not write into tables or the data
		// directory while they are being replaced; a row written in between would collide with a
		// restored one or be silently lost. Switched off after a restore that completed. After an
		// error it stays on: the instance may be partly restored, and must not be used like that.
		// occ only offers app commands outside maintenance mode, so the admin switches it off
		// right before running the restore again (see RestoreFull). Already on before: left on.
		// On before the checks below, so that a run again after an error leaves the partly
		// restored instance open for seconds at most; off again when they refuse (nothing changed).
		// A marker in ng_backup's own app settings (which the restore keeps) says a restore started
		// and did not complete: then the instance may be partly restored, and a check that refuses
		// a run again must not open it.
		$appConfig = \OCP\Server::get(\OCP\IAppConfig::class);
		$interrupted = $appConfig->getValueInt(\OCA\NgBackup\AppInfo\Application::APP_ID, self::INTERRUPTED_KEY, 0) > 0;
		$wasInMaintenance = $this->config->getSystemValueBool('maintenance', false);
		$this->config->setSystemValue('maintenance', true);
		$reopen = function () use ($wasInMaintenance, $interrupted): void {
			if (!$wasInMaintenance && !$interrupted) {
				$this->config->setSystemValue('maintenance', false);
			}
		};
		try {
			$check = $this->checkCompatibility($target, $snapshotId, $skipMissingTables, $salvage);
		} catch (\Throwable $e) {
			$reopen();
			throw new NothingChangedException($e->getMessage() . ' Nothing was changed.', 0, $e);
		}
		if (!$check['ok']) {
			if (!$salvage) {
				$reopen();
				throw new NothingChangedException($this->describeBlockers($check) . "\nNothing was changed.");
			}
			// The database cannot go into this installation; the files can.
			$check['dbUnreadable'] = 'the database cannot be restored here: ' . $this->describeBlockers($check);
		}
		if ($interrupted) {
			// A restore that was killed leaves its leases, for up to two hours: they would keep
			// the first backup of the recovered server waiting after this restore completes.
			// In maintenance mode, on a partly restored instance, nothing else reads the location.
			$this->leases->dropShared(PruneService::lockKey($target));
		}
		$appConfig->setValueInt(\OCA\NgBackup\AppInfo\Application::APP_ID, self::INTERRUPTED_KEY, time());
		try {
			$result = $this->restoreInMaintenance($target, $snapshotId, $skipMissingTables, $check, $salvage, $notice, $inPlace, $compareContent);
		} catch (NothingChangedException $e) {
			// Stopped before anything changed: open the instance again, as after a refused check.
			// If that fails, the refusal stays the error reported, with the cleanup failure added.
			try {
				if (!$interrupted) {
					$appConfig->deleteKey(\OCA\NgBackup\AppInfo\Application::APP_ID, self::INTERRUPTED_KEY);
				}
				$reopen();
			} catch (\Throwable $cleanup) {
				throw new NothingChangedException($e->getMessage() . "\nMaintenance mode could not be switched back: " . $cleanup->getMessage()
					. ' Check it with occ maintenance:mode.', 0, $e);
			}
			throw $e;
		}
		$appConfig->deleteKey(\OCA\NgBackup\AppInfo\Application::APP_ID, self::INTERRUPTED_KEY);
		if (!$wasInMaintenance) {
			$this->config->setSystemValue('maintenance', false);
		}
		return $result + ['maintenanceLeftOn' => $wasInMaintenance];
	}

	/** @return array{dbReport:array, dataFiles:int, configKeys:int, dbConsistent:bool, missingApps:list<string>, skipped:array<string, string>, dbError:?string, salvageDir:?string, configError:?string, moved:?array{folder:string, files:int, folders:int}} */
	private function restoreInMaintenance(Target $target, string $snapshotId, bool $skipMissingTables, array $check, bool $salvage, ?\Closure $notice, bool $inPlace, bool $compareContent): array {
		return $this->withSharedLock($target, function (callable $refresh) use ($target, $snapshotId, $skipMissingTables, $check, $salvage, $notice, $inPlace, $compareContent) {
			$beat = LeaseService::throttled($refresh);
			$repo = $this->targets->repository($target);
			$meta = $repo->snapshotMeta($snapshotId);

			$dbReport = null;
			$manifest = [];
			$dbError = $check['dbUnreadable'] ?? null;
			$skipped = $salvage ? [] : null;
			$dataDir = rtrim($this->config->getSystemValueString('datadirectory'), '/');
			if ($dbError === null && isset($meta['db'])) {
				$this->waitForOtherSessions($beat, $notice);
			}
			$moved = null;
			$stray = [];
			if ($inPlace) {
				if ($dbError !== null) {
					// Not the salvage of a fresh installation: this one is in use, its database stays.
					throw new NothingChangedException('In place, the database must be restored too, and here it cannot be: ' . $dbError . "\nNothing was changed.");
				}
				if (!isset($meta['db'])) {
					throw new NothingChangedException('In place, the database must be restored too, and this restore point has none. Nothing was changed.');
				}
				$this->checkOwnRestorePoint($meta);
				// Found and checked before the database, moved after it: a refusal (something on
				// another file system) changes nothing, and a database that cannot be restored
				// leaves every file where the running installation expects it.
				$stray = $this->findStrays($repo, $meta, $snapshotId, $dataDir, $beat, $notice);
			}
			if ($dbError === null) {
				try {
					$this->restoreDatabase($repo, $meta, $manifest, $dbReport, $beat, $skipMissingTables);
				} catch (DatabaseAlreadyRestoredException $e) {
					throw $e;
				} catch (\Throwable $e) {
					if (!$salvage || $inPlace) {
						throw $e; // in place: rolled back, the installation is as it was
					}
					// DbDumper::restore() rolled its transaction back: the database is the fresh one.
					$dbError = 'the database could not be restored: ' . $e->getMessage();
					$dbReport = null;
				}
			}
			if ($dbError !== null) {
				$salvageDir = $dataDir . '/ngb-salvage-' . substr($snapshotId, 0, 12);
				$dataFiles = $this->restore->restoreToDirectory($target, $snapshotId, 'data', $salvageDir . '/data', stripPrefix: true, heartbeat: $beat, skipped: $skipped, keepUnchanged: true);
				$this->restore->restoreToDirectory($target, $snapshotId, 'config', $salvageDir . '/config', stripPrefix: true, heartbeat: $beat, skipped: $skipped);
				return ['dbReport' => ['skipped' => [], 'restored' => [], 'created' => [], 'missing' => []], 'dataFiles' => $dataFiles, 'configKeys' => 0,
					'dbConsistent' => true, 'missingApps' => $check['missingApps'], 'skipped' => $skipped ?? [], 'dbError' => $dbError,
					'salvageDir' => $salvageDir, 'configError' => null, 'moved' => $moved];
			}

			// Read (but do not yet apply) the backed-up config.php before touching the data
			// directory: once applied, 'secret' may differ from what ng_backup's own Target
			// options were encrypted with (see restoreFull()'s docblock), and every further
			// repository access through $this->targets would fail to decrypt them.
			$configError = null;
			try {
				/** @var array<string, mixed> $backupConfig */
				$backupConfig = $this->fetchBackupConfig($target, $snapshotId, $salvage);
			} catch (\OCA\NgBackup\Repository\RestoreTargetException $e) {
				throw $e; // nowhere to put it: not a config.php that cannot be read
			} catch (\Throwable $e) {
				if (!$salvage) {
					throw $e;
				}
				$configError = $e->getMessage();
				$backupConfig = [];
			}

			if ($stray !== []) {
				$folder = StrayFiles::FOLDER_PREFIX . date('Ymd-His') . '-' . substr($snapshotId, 0, 8);
				if ($notice !== null) {
					$notice(sprintf('Moving %d files and folders that are not in the restore point to %s', count($stray), $dataDir . '/' . $folder));
				}
				$moved = ['folder' => $dataDir . '/' . $folder] + StrayFiles::move($dataDir, $stray, $folder);
			}
			$dataFiles = $this->restore->restoreToDirectory($target, $snapshotId, 'data', $dataDir, stripPrefix: true, heartbeat: $beat, skipped: $skipped, keepUnchanged: true, compareContent: $compareContent);

			// Last step: nothing after this may need $this->targets->repository($target) again.
			if ($backupConfig !== []) {
				$this->targets->reencryptOptionsAround(
					fn (): mixed => $this->keys->reencryptForSecretRotation(fn (): mixed => $this->config->setSystemValues($backupConfig)),
				);
			}

			return ['dbReport' => $dbReport ?? ['skipped' => [], 'restored' => [], 'created' => [], 'missing' => []], 'dataFiles' => $dataFiles, 'configKeys' => count($backupConfig),
				'dbConsistent' => (bool)($manifest['consistent'] ?? true), 'missingApps' => $check['missingApps'],
				'skipped' => $skipped ?? [], 'dbError' => null, 'salvageDir' => null, 'configError' => $configError, 'moved' => $moved];
		});
	}

	/**
	 * In place, before the safety backup (which can take as long as a backup): refuse now what the
	 * restore itself would refuse, so that nobody waits for that first. The restore checks again:
	 * files can change in between.
	 *
	 * @throws NothingChangedException
	 */
	public function checkInPlace(Target $target, string $snapshotId): void {
		$appConfig = \OCP\Server::get(\OCP\IAppConfig::class);
		if ($appConfig->getValueInt(\OCA\NgBackup\AppInfo\Application::APP_ID, self::INTERRUPTED_KEY, 0) > 0) {
			// Run again after a restore that stopped halfway: checked in maintenance mode only,
			// where a refusal leaves it on (restoreFull()); here it would leave the instance open.
			return;
		}
		try {
			$repo = $this->targets->repository($target);
			$meta = $repo->snapshotMeta($snapshotId);
		} catch (\Throwable $e) {
			throw new NothingChangedException($e->getMessage() . ' Nothing was changed.', 0, $e);
		}
		if (!isset($meta['db'])) {
			throw new NothingChangedException('In place, the database must be restored too, and this restore point has none. Nothing was changed.');
		}
		$this->checkOwnRestorePoint($meta);
		$dataDir = rtrim($this->config->getSystemValueString('datadirectory'), '/');
		$this->findStrays($repo, $meta, $snapshotId, $dataDir, static function (): void {
		}, null);
	}

	/**
	 * A restore point of another server on the same location (a copy, a test server) would put its
	 * database and secrets here. A server recovered from this location keeps the instance id of
	 * the old one, so that still fits.
	 *
	 * @param array<string, mixed> $meta
	 */
	private function checkOwnRestorePoint(array $meta): void {
		$here = $this->config->getSystemValueString('instanceid');
		$theirs = $meta['instanceid'] ?? '';
		$theirs = is_string($theirs) ? $theirs : '';
		if ($theirs !== '' && $theirs !== $here) {
			throw new NothingChangedException('This restore point was made by another Nextcloud installation (instance id ' . $theirs . ', here ' . $here . '). In place only restores this installation\'s own restore points; to move another server here, restore it onto a fresh installation. Nothing was changed.');
		}
	}

	/**
	 * In place: what is in the data directory but not in the snapshot (StrayFiles), leaving alone
	 * what a backup leaves out, what it could not read, and NG Backup's own folders; checked that
	 * it can be moved. Nothing is changed yet: any failure is a NothingChangedException.
	 *
	 * @param array<string, mixed> $meta the snapshot's meta record
	 * @return list<string> relative to the data directory
	 */
	private function findStrays(\OCA\NgBackup\Repository\Repository $repo, array $meta, string $snapshotId, string $dataDir, callable $beat, ?\Closure $notice): array {
		try {
			return $this->findStraysOrFail($repo, $meta, $snapshotId, $dataDir, $beat, $notice);
		} catch (NothingChangedException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$message = $e->getMessage();
			throw new NothingChangedException((str_ends_with($message, 'Nothing was changed.') ? $message : $message . ' Nothing was changed.'), 0, $e);
		}
	}

	/**
	 * @param array<string, mixed> $meta
	 * @return list<string>
	 */
	private function findStraysOrFail(\OCA\NgBackup\Repository\Repository $repo, array $meta, string $snapshotId, string $dataDir, callable $beat, ?\Closure $notice): array {
		$instanceId = $this->config->getSystemValueString('instanceid');
		$exclude = array_merge($this->backups->excludes($dataDir), [
			'data/' . StrayFiles::FOLDER_PREFIX . '*',
			'data/ngb-salvage-*',
			'data/.ngb-restore-spool-*',
			"data/appdata_$instanceId/ng_backup",
		]);
		$folders = array_merge(array_column($repo->folderTimes($snapshotId), 0), array_column($repo->emptyDirs($snapshotId), 0));
		// Before 1.1.0 a snapshot did not list its folders: a folder it does not know may then
		// have been there, empty. Only files are moved then.
		$foldersComplete = isset($meta['folderTimes']) || isset($meta['emptyDirs']);
		// What the backup could not read or name is not in it, but was there: left alone. Only
		// the first 50 of each are listed in a snapshot.
		$warnings = is_array($meta['warnings'] ?? null) ? $meta['warnings'] : [];
		$keep = [];
		foreach (is_array($warnings['unreadable'] ?? null) ? $warnings['unreadable'] : [] as $path) {
			if (is_string($path)) {
				$keep[] = $path;
			}
		}
		$unreadable = (int)($meta['stats']['unreadable'] ?? 0);
		if ($unreadable > count($keep) && $notice !== null) {
			$notice(sprintf('The restore point could not read %d files or folders when it was made; %d of them are known by name and stay where they are. Others among them may be moved aside with the files made since.', $unreadable, count($keep)));
		}
		$stray = StrayFiles::find($dataDir, fn (): \Generator => $repo->entries($snapshotId), $folders, $exclude, $beat, $keep, $foldersComplete);
		StrayFiles::checkMovable($dataDir, $stray, $beat);
		StrayFiles::checkWritable($dataDir, fn (): \Generator => $repo->entries($snapshotId), $stray, $beat, $folders);
		return $stray;
	}

	/**
	 * Wait until no other session is busy on the database (see OtherSessions), up to
	 * restore_full_wait_seconds (app setting, default 120): maintenance mode keeps new work out,
	 * but a background job or an installer that was already running goes on, and a row it
	 * writes while tables are being replaced collides with a restored one. Still busy then: stop
	 * before anything changed (OtherDatabaseSessionsException).
	 */
	public function waitForOtherSessions(callable $beat, ?\Closure $notice): void {
		$sessions = new OtherSessions($this->db);
		$limit = max(0, \OCP\Server::get(\OCP\IAppConfig::class)->getValueInt(\OCA\NgBackup\AppInfo\Application::APP_ID, 'restore_full_wait_seconds', 120));
		$deadline = time() + $limit;
		$told = false;
		while (true) {
			try {
				$busy = $sessions->busy() ?? [];
				$beat();
			} catch (\Throwable $e) {
				// as when they stay busy: nothing has been replaced yet
				throw new OtherDatabaseSessionsException('Could not check for other sessions on the database, so the restore did not start; the database and files were not changed: ' . $e->getMessage(), 0, $e);
			}
			if ($busy === []) {
				break;
			}
			if (time() >= $deadline) {
				throw new OtherDatabaseSessionsException(sprintf(
					"Other sessions on the database are still busy after %d seconds, so the restore did not start:\n  %s\n"
					. 'Maintenance mode keeps new work out, but a background job or an installation that was already running goes on. '
					. 'The database and files were not changed. Wait until they have finished (or stop them), then run the same command again.',
					$limit, implode("\n  ", $busy)));
			}
			if (!$told && $notice !== null) {
				$notice(sprintf("Waiting until other sessions on the database have finished (up to %d seconds):\n  %s", $limit, implode("\n  ", $busy)));
				$told = true;
			}
			sleep(1);
		}
		if ($told && $notice !== null) {
			$notice('The other sessions have finished; the restore starts.');
		}
	}

	/**
	 * Replace the database with the snapshot's dump (one transaction, see DbDumper::restore()).
	 *
	 * @param array<string, mixed> $meta the snapshot's meta record
	 * @param array $manifest set to the dump's manifest
	 */
	private function restoreDatabase(\OCA\NgBackup\Repository\Repository $repo, array $meta, array &$manifest, ?array &$dbReport, callable $beat, bool $skipMissingTables): void {
		if (!isset($meta['db'])) {
			return;
		}
		$manifest = json_decode($repo->getObject($meta['db']), true, 512, JSON_THROW_ON_ERROR);
		$prefix = $this->config->getSystemValueString('dbtableprefix', 'oc_');
		// ng_backup's own tables (and its own rows in the shared appconfig table) must
		// survive this restore untouched: they describe the backup/key/target that is
		// actively performing it right now, on THIS installation, not the one that was
		// backed up. Overwriting them mid-restore would pull the rug from under it.
		foreach (array_keys($manifest['tables']) as $table) {
			/** @var string $table */
			if (str_starts_with($table, $prefix . 'ngb_')) {
				unset($manifest['tables'][$table]);
			}
		}
		// Sequences are keyed separately from tables; excluding a table does not exclude
		// its sequence, which would otherwise rewind a retained ngb_* table's sequence
		// below its current ids (PostgreSQL only -- see DbDumper::restoreSequences()).
		foreach (array_keys($manifest['sequences'] ?? []) as $seq) {
			/** @var string $seq */
			if (str_starts_with((string)($manifest['sequences'][$seq]['table'] ?? ''), $prefix . 'ngb_')) {
				unset($manifest['sequences'][$seq]);
			}
		}
		$ownAppConfig = $this->preserveOwnAppConfig();
		$dumper = new DbDumper($this->db->getInner(), $prefix);
		try {
			$dumper->restore($repo, $manifest, $dbReport, $beat, $skipMissingTables);
		} catch (\Throwable $e) {
			try {
				$this->restoreOwnAppConfig($ownAppConfig);
			} catch (\Throwable) {
				// rolled back, so they are still there: the error that brought us here is the one to report
			}
			throw $e;
		}
		try {
			$this->restoreOwnAppConfig($ownAppConfig);
		} catch (\Throwable $e) {
			// The old server's database is in place by now: not a case for "the database stays as
			// the fresh installation made it" under --salvage. A run again restores these rows.
			throw new DatabaseAlreadyRestoredException('The database was restored, but NG Backup could not put back its own settings: ' . $e->getMessage(), 0, $e);
		}
	}

	/**
	 * @return array<string, mixed> config.php's $CONFIG from the backup, minus the connection keys
	 * @throws \RuntimeException with $salvage, when config.php itself cannot be read
	 */
	private function fetchBackupConfig(Target $target, string $snapshotId, bool $salvage = false): array {
		$tmp = sys_get_temp_dir() . '/ngb-restore-config-' . bin2hex(random_bytes(6));
		try {
			$skipped = $salvage ? [] : null;
			$this->restore->restoreToDirectory($target, $snapshotId, 'config', $tmp, stripPrefix: true, skipped: $skipped);
			if (isset($skipped['config/config.php'])) {
				throw new \RuntimeException('config.php cannot be read: ' . $skipped['config/config.php']);
			}
			$path = $tmp . '/config.php';
			if (!is_file($path)) {
				return []; // nothing to merge; the live config.php stays as occ maintenance:install made it
			}
			$backupConfig = (static function () use ($path): array {
				$CONFIG = [];
				include $path;
				return $CONFIG;
			})();
			foreach (self::CONNECTION_KEYS as $key) {
				unset($backupConfig[$key]);
			}
			return $backupConfig;
		} finally {
			$this->rmrf($tmp);
		}
	}

	/** @return list<array<string, mixed>> raw appconfig rows (appid, configkey, configvalue, type, lazy) */
	private function preserveOwnAppConfig(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('appconfig')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter(\OCA\NgBackup\AppInfo\Application::APP_ID)));
		/** @var list<array<string, mixed>> */
		return $qb->executeQuery()->fetchAll();
	}

	/**
	 * @param list<array<string, mixed>> $rows raw appconfig rows, as returned by preserveOwnAppConfig()
	 *
	 * Runs in its own transaction (DbDumper::restore() already committed its own by the time
	 * this is called): not a full guarantee against a crash spanning both, but means this step
	 * itself cannot leave ng_backup's appconfig rows half deleted, half reinserted.
	 */
	private function restoreOwnAppConfig(array $rows): void {
		$this->db->beginTransaction();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('appconfig')
				->where($qb->expr()->eq('appid', $qb->createNamedParameter(\OCA\NgBackup\AppInfo\Application::APP_ID)));
			$qb->executeStatement();
			foreach ($rows as $row) {
				$ins = $this->db->getQueryBuilder();
				$ins->insert('appconfig')->values([
					'appid' => $ins->createNamedParameter($row['appid']),
					'configkey' => $ins->createNamedParameter($row['configkey']),
					'configvalue' => $ins->createNamedParameter($row['configvalue']),
					'type' => $ins->createNamedParameter($row['type'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
					'lazy' => $ins->createNamedParameter($row['lazy'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
				]);
				$ins->executeStatement();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	private function rmrf(string $dir): void {
		if (!is_dir($dir)) {
			return;
		}
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
			$f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
		}
		rmdir($dir);
	}

	public function describeBlockers(array $check): string {
		$parts = [];
		if ($check['currentMajor'] !== $check['snapshotMajor']) {
			$parts[] = "this installation is Nextcloud {$check['currentMajor']}, the backup is from {$check['snapshotMajor']} (same major version required)";
		}
		if (($check['prefixMismatch'] ?? null) !== null) {
			[$source, $here] = $check['prefixMismatch'];
			$parts[] = "the backup's tables use the prefix '$source', this installation '$here': install Nextcloud again with 'dbtableprefix' => '$source' in config/config.php before occ maintenance:install, and restore again";
		}
		if ($check['missingTables'] !== []) {
			$prefix = $this->config->getSystemValueString('dbtableprefix', 'oc_');
			$parts[] = DbDumper::describeMissing($check['missingTables'], $prefix);
		}
		return implode("\n", $parts);
	}

	private function withSharedLock(Target $target, callable $fn): mixed {
		// Refreshed during the database and data restore (per row batch, per blob), so a
		// cleanup cannot take over the location while a long restore is still reading it.
		// Only a refusal to take the lease means that nothing changed; an error inside the
		// restore itself does not.
		$id = LeaseService::newId();
		try {
			$this->leases->acquire(PruneService::lockKey($target), LeaseService::SHARED, 7200, $id);
		} catch (LockedException) {
			throw new NothingChangedException($target->getName() . ' is busy (a cleanup or another change of it); try again in a moment. Nothing was changed.');
		}
		$release = function () use ($id): void {
			try {
				$this->leases->release($id);
			} catch (\Throwable) {
				// the lease expires
			}
		};
		try {
			$result = $fn(fn () => $this->leases->refresh($id, 7200));
		} catch (\Throwable $e) {
			$release();
			throw $e;
		}
		$release();
		return $result;
	}
}
