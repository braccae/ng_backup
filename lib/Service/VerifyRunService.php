<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

use OCA\NgBackup\Backend\BackendException;
use OCA\NgBackup\Db\Run;
use OCA\NgBackup\Db\RunMapper;
use OCA\NgBackup\Db\SnapshotMapper;
use OCA\NgBackup\Db\Target;
use OCA\NgBackup\Repository\Repository;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Checks of a restore point from the web interface and on a schedule: a run in steps, as a backup
 * is (see Repository::verifyStep()). occ backup:verify does the same checks in one go.
 *
 * A check gives way to backups: no step starts while one runs, and a step in progress ends within
 * seconds. It needs no lease on the location: a cleanup refuses while the run exists, and a backup
 * can start next to it.
 */
final class VerifyRunService {
	public const KIND = 'verify';
	/** Steps in a row that may fail or be cut off before the run fails. */
	private const ATTEMPTS = 3;
	/** Seconds a location may be out of reach before the run fails: a check of hours must survive a short outage. */
	private const UNREACHABLE_MAX = 3600;
	/** Seconds before a scheduled check that could not be completed is started again. */
	private const RETRY_AFTER = 86400;
	/** Seconds between two looks in a step whether a backup started or the check was cancelled. */
	private const LOOK_EVERY = 10;
	/** The scheduled check, less an hour: the moment of the cron run must not move it a day each week. */
	private const WEEK = 7 * 86400 - 3600;

	/** The lease of the step in progress, for afterFatalError() */
	private ?string $inStep = null;
	private bool $registered = false;

	public function __construct(
		private TargetService $targets,
		private RunMapper $runs,
		private SnapshotMapper $snapshots,
		private BackupService $backups,
		private PruneService $prune,
		private LeaseService $leases,
		private AlertService $alerts,
		private LoggerInterface $logger,
	) {
	}

	public function start(Target $target, string $snapshotId, bool $deep): Run {
		$this->snapshots->findOne($target->getId(), $snapshotId);
		if ($this->runs->findRunning($target->getId(), BackupService::KIND_FULL) !== []) {
			throw new \RuntimeException('A backup to ' . $target->getName() . ' is running; start the check when it is done');
		}
		$run = new Run();
		$run->setTargetId($target->getId());
		$run->setKind(self::KIND);
		$run->setStatus(Run::RUNNING);
		$run->setPhase('index');
		$run->setState(json_encode(['deep' => $deep, 'check' => Repository::startVerify()], JSON_THROW_ON_ERROR));
		$run->setSnapshotId($snapshotId);
		$run->setStartedAt(time());
		$run->setUpdatedAt(time());
		return $this->prune->underStartLock($target, function () use ($target, $snapshotId, $run): Run {
			if ($this->runs->findRunning($target->getId(), self::KIND) !== []) {
				throw new \RuntimeException('A check of ' . $target->getName() . ' is running already');
			}
			$this->snapshots->findOne($target->getId(), $snapshotId); // a cleanup may just have removed it
			return $this->runs->insert($run);
		});
	}

	/** Start the weekly quick check of the newest restore point, where it is on and due. */
	public function startScheduled(): void {
		foreach ($this->targets->list() as $target) {
			if (!$target->getVerifyWeekly() || $this->runs->findRunning($target->getId()) !== []
				|| array_filter($this->runs->startedOrEndedSince($target->getId(), self::KIND, time() - self::WEEK), self::countsForWeek(...)) !== []) {
				continue;
			}
			$newest = $this->snapshots->latest($target->getId(), BackupService::KIND_FULL);
			if ($newest === null) {
				continue;
			}
			try {
				$this->start($target, $newest->getSnapshotId(), false);
			} catch (\Throwable $e) {
				// each minute while a restore or cleanup with occ holds the location: not a warning
				$this->logger->info('NG Backup: scheduled check of ' . $target->getName() . ' not started: ' . $e->getMessage());
			}
		}
	}

	/**
	 * Whether no scheduled check is needed for a week after this one: not when it broke off or was
	 * stopped (it may not have checked anything), then again a day after it ended.
	 */
	private static function countsForWeek(Run $run): bool {
		$brokeOff = $run->getStatus() === Run::CANCELLED
			|| ($run->getStatus() === Run::FAILED && isset(json_decode($run->getState(), true)['check'])); // see doStep()
		return !$brokeOff || ($run->getFinishedAt() ?? $run->getStartedAt()) > time() - self::RETRY_AFTER;
	}

	/**
	 * The checks that wait: for all backups, and for each other.
	 *
	 * @return list<Run>
	 */
	public function queued(): array {
		return array_slice($this->runs->findRunning(null, self::KIND), $this->backups->runsInTurn() === [] ? 1 : 0);
	}

	/** Move the check that is first in turn forward until $deadline, unless a backup runs. */
	public function work(float $deadline): void {
		foreach ($this->runs->findRunning(null, self::KIND) as $run) {
			if (microtime(true) >= $deadline || $this->backups->runsInTurn() !== []) {
				return;
			}
			if ($this->step($run, $deadline)->getStatus() === Run::RUNNING) {
				return; // not finished: the next one waits for its turn
			}
		}
	}

	/** Do one step until $deadline. Safe to call concurrently: a second caller returns at once. */
	public function step(Run $run, float $deadline): Run {
		if (!$this->registered) {
			$this->registered = true;
			register_shutdown_function($this->afterFatalError(...));
		}
		try {
			$lease = $this->leases->acquire('run/' . $run->getId(), LeaseService::EXCLUSIVE, (int)min(3600.0, max(900.0, $deadline - microtime(true) + 600.0)));
		} catch (LockedException) {
			return $run;
		}
		$this->inStep = $lease;
		try {
			$run = $this->runs->find($run->getId()); // fresh state after taking the lease
			return $run->getStatus() === Run::RUNNING && $run->getKind() === self::KIND ? $this->doStep($run, $deadline) : $run;
		} finally {
			$this->inStep = null;
			$this->leases->release($lease);
		}
	}

	/** Without this the next step would wait until the lease expires. Does nothing when no step was cut off. */
	public function afterFatalError(): void {
		$lease = $this->inStep;
		$this->inStep = null;
		if ($lease === null) {
			return;
		}
		try {
			$this->leases->releaseAfterFatalError($lease);
		} catch (\Throwable $e) {
			$this->logger->error('NG Backup: a check was cut off, and releasing its lock failed: ' . $e->getMessage(), ['exception' => $e]);
		}
	}

	private function doStep(Run $run, float $deadline): Run {
		$id = $run->getId();
		$state = json_decode($run->getState(), true, 512, JSON_THROW_ON_ERROR);
		// Counted before the work: a process that runs out of memory or is killed leaves no other trace.
		$attempt = ($state['attempts'] ?? 0) + 1;
		if ($attempt > self::ATTEMPTS) {
			return $this->fail($run, $run->getError() ?? 'The check was cut off several times in a row, by a lack of memory or a time limit: '
				. 'PHP may use ' . (string)ini_get('memory_limit') . ' here (memory_limit)');
		}
		$state['attempts'] = $attempt;
		$run->setState(json_encode($state, JSON_THROW_ON_ERROR));
		$run = $this->runs->updateIfUnchanged($run, $run->getUpdatedAt());
		if ($run === null) {
			return $this->runs->find($id); // cancelled just now
		}
		$loadedAt = $run->getUpdatedAt();
		try {
			$target = $this->targets->get((string)$run->getTargetId());
		} catch (\InvalidArgumentException) {
			// The location was removed: nothing left to check, and not an outage to wait for
			$run->setStatus(Run::CANCELLED);
			$run->setError('The location was removed');
			$run->setFinishedAt(time());
			return $this->runs->updateIfUnchanged($run, $loadedAt) ?? $this->runs->find($id);
		}
		$repo = null;
		try {
			$opening = microtime(true);
			$repo = $this->targets->repository($target);
			$deadline += microtime(true) - $opening; // as in BackupService::step()
			$looked = time();
			$state['check'] = $repo->verifyStep((string)$run->getSnapshotId(), $state['deep'], $state['check'], $deadline, function () use ($id, &$looked): bool {
				if (time() - $looked < self::LOOK_EVERY) {
					return false;
				}
				$looked = time();
				return $this->backups->runsInTurn() !== [] || $this->runs->find($id)->getStatus() !== Run::RUNNING;
			});
		} catch (\Throwable $e) {
			$this->logger->warning('NG Backup check ' . $id . ', attempt ' . $attempt . ': ' . $e->getMessage(), ['exception' => $e]);
			if ($repo === null || $e instanceof BackendException) { // each kind of storage has its own errors on opening
				$state['unreachableSince'] ??= time();
				if (time() - $state['unreachableSince'] >= self::UNREACHABLE_MAX) {
					return $this->fail($run, $e->getMessage());
				}
				unset($state['attempts']);
				$run->setState(json_encode($state, JSON_THROW_ON_ERROR));
			} elseif ($attempt >= self::ATTEMPTS) {
				return $this->fail($run, $e->getMessage());
			}
			$run->setError($e->getMessage()); // shown while the next step tries again
			return $this->runs->updateIfUnchanged($run, $loadedAt) ?? $this->runs->find($id);
		}
		unset($state['attempts'], $state['unreachableSince']);
		$check = $state['check'];
		$run->setError(null);
		$run->setPhase($check['phase']);
		$run->setStats(json_encode(['verify' => [...$check['stats'], 'deep' => $state['deep'], 'examples' => $check['examples']]], JSON_THROW_ON_ERROR));
		if ($check['phase'] === 'done') {
			unset($state['check']);
			$problems = self::problems($check['stats'], $check['examples']);
			$run->setStatus($problems === null ? Run::DONE : Run::FAILED);
			$run->setError($problems);
			$run->setFinishedAt(time());
		}
		$run->setState(json_encode($state, JSON_THROW_ON_ERROR));
		$saved = $this->runs->updateIfUnchanged($run, $loadedAt);
		if ($saved !== null && $saved->getStatus() === Run::FAILED) {
			$this->logger->error('NG Backup check ' . $id . ': ' . (string)$saved->getError());
			$this->notify(fn () => $this->alerts->verifyProblems($saved, $this->targetName($saved)));
		}
		return $saved ?? $this->runs->find($id);
	}

	/** Stop a check; a step in progress notices within seconds, and what it found is dropped. */
	public function cancel(int $runId): Run {
		for ($try = 0; $try < 10; $try++) {
			$run = $this->runs->find($runId);
			if ($run->getKind() !== self::KIND) {
				throw new \InvalidArgumentException("Run $runId is not a check");
			}
			if ($run->getStatus() !== Run::RUNNING) {
				return $run;
			}
			$loadedAt = $run->getUpdatedAt();
			$run->setStatus(Run::CANCELLED);
			$run->setFinishedAt(time());
			if (($cancelled = $this->runs->updateIfUnchanged($run, $loadedAt)) !== null) {
				return $cancelled;
			}
			usleep(100000); // a step saved just now
		}
		throw new \RuntimeException("Run $runId keeps changing; try again");
	}

	/**
	 * What a finished check found, in one line; null when all is well.
	 *
	 * @param array{files:int, blobs:int, bytes:int, missing:int, failed:int, unreadable:int} $stats
	 * @param list<string> $examples
	 */
	public static function problems(array $stats, array $examples): ?string {
		$found = [];
		foreach (['missing' => $stats['missing'], 'damaged' => $stats['failed'], 'could not be read' => $stats['unreadable']] as $text => $count) {
			if ($count > 0) {
				$found[] = $count . ' ' . $text;
			}
		}
		if ($found === []) {
			return null;
		}
		return 'Problems found in the blocks of this restore point: ' . implode(', ', $found)
			. ($examples === [] ? '' : '. In: ' . mb_strimwidth(implode(', ', $examples), 0, 1000, '…'));
	}

	/**
	 * How far the current part of a running check is.
	 *
	 * @return array{fraction: float, approximate: bool}|null
	 */
	public static function progressOf(Run $run): ?array {
		$check = json_decode($run->getState(), true)['check'] ?? null;
		if ($run->getStatus() !== Run::RUNNING || !is_array($check) || ($check['total'] ?? 0) <= 0) {
			return null;
		}
		return ['fraction' => min(0.99, $check['done'] / $check['total']), 'approximate' => false];
	}

	public static function isDeep(Run $run): bool {
		return $run->getKind() === self::KIND && (json_decode($run->getState(), true)['deep'] ?? false) === true;
	}

	private function fail(Run $run, string $error): Run {
		$run->setStatus(Run::FAILED);
		$run->setError($error);
		$run->setFinishedAt(time());
		$failed = $this->runs->updateIfUnchanged($run, $run->getUpdatedAt());
		if ($failed === null) {
			return $this->runs->find($run->getId());
		}
		$this->logger->error('NG Backup check ' . $failed->getId() . ' failed: ' . $error);
		$this->notify(fn () => $this->alerts->runFailed($failed, $this->targetName($failed)));
		return $failed;
	}

	private function notify(\Closure $send): void {
		try {
			$send();
		} catch (\Throwable $e) {
			$this->logger->warning('NG Backup: could not notify about a check: ' . $e->getMessage(), ['exception' => $e]);
		}
	}

	private function targetName(Run $run): string {
		try {
			return $this->targets->get((string)$run->getTargetId())->getName();
		} catch (\Throwable) {
			return '#' . $run->getTargetId(); // removed in the meantime
		}
	}
}
