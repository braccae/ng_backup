<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

use OCA\NgBackup\AppInfo\Application;
use OCA\NgBackup\Db\Run;
use OCA\NgBackup\Db\RunMapper;
use OCP\IAppConfig;
use OCP\Security\ISecureRandom;

/**
 * The status for monitoring tools and the key that opens it (MonitoringController). Off until an
 * administrator creates a key. Little on purpose: whoever has the key learns the names of the
 * locations and how their last backups went, no errors, paths, servers or credentials.
 */
final class MonitoringService {
	private const KEY_HASH = 'monitoring_key_hash';

	public function __construct(
		private IAppConfig $appConfig,
		private ISecureRandom $random,
		private TargetService $targets,
		private RunMapper $runs,
		private BackupService $backups,
		private Schedule $schedule,
		private AlertService $alerts,
	) {
	}

	public function enabled(): bool {
		return $this->hash() !== '';
	}

	/** Make a new key, which replaces the one there is. Only its hash is stored: it is shown once. */
	public function createKey(): string {
		$key = $this->random->generate(48, ISecureRandom::CHAR_ALPHANUMERIC);
		// Reported first: an error after the key is stored would replace the old key by one nobody saw.
		$this->alerts->securityEvent('monitoring_key_created');
		$this->appConfig->setValueString(Application::APP_ID, self::KEY_HASH, hash('sha256', $key), sensitive: true);
		return $key;
	}

	public function revokeKey(): void {
		$this->appConfig->deleteKey(Application::APP_ID, self::KEY_HASH);
		$this->alerts->securityEvent('monitoring_key_revoked', [], false);
	}

	public function isKey(#[\SensitiveParameter] string $key): bool {
		$hash = $this->hash();
		return $hash !== '' && hash_equals($hash, hash('sha256', $key));
	}

	private function hash(): string {
		return $this->appConfig->getValueString(Application::APP_ID, self::KEY_HASH, '');
	}

	/**
	 * @return array{status: 'ok'|'nok', locations: list<array{name: string, lastSuccessfulBackup: ?string, size: ?int, lastBackupSuccessful: ?bool}>}
	 */
	public function status(): array {
		$now = time();
		$inTurn = $this->backups->runsInTurn();
		// Backups run one after the other: while the first one moves, those behind it only wait.
		$moving = $inTurn !== [] && CronHealth::waitingFor($inTurn[0], $now) === null;
		$ok = true;
		$locations = [];
		foreach ($this->targets->list() as $t) {
			$done = $this->runs->lastFinished($t->getId(), BackupService::KIND_FULL);
			$last = $this->runs->lastEnded($t->getId(), BackupService::KIND_FULL);
			$running = array_filter($inTurn, static fn (Run $r): bool => $r->getTargetId() === $t->getId()) !== [];
			$since = max($done?->getFinishedAt() ?? $t->getCreatedAt(), (int)$t->getScheduleSince());
			$overdue = self::isOverdue((string)$t->getSchedule(), $this->schedule->zoneOr($t->getScheduleZone()), $since, $now);
			if ($last?->getStatus() === Run::FAILED || ($overdue && !($running && $moving))) {
				$ok = false;
			}
			$stats = json_decode($done?->getStats() ?? 'null', true);
			$locations[] = [
				'name' => $t->getName(),
				'lastSuccessfulBackup' => $done === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int)$done->getFinishedAt()),
				'size' => isset($stats['files']['bytes']) ? (int)$stats['files']['bytes'] : null,
				'lastBackupSuccessful' => $last === null ? null : $last->getStatus() === Run::DONE,
			];
		}
		return ['status' => $ok && $locations !== [] ? 'ok' : 'nok', 'locations' => $locations];
	}

	/**
	 * Whether a scheduled backup was missed: none since the moment before the last one. So the
	 * backup of the last moment has until the next moment to finish, about two days without a
	 * backup with a daily schedule and less with a shorter one. Never without a schedule.
	 *
	 * @param non-empty-string $zone
	 * @param int $since the last successful backup, or when the location or its schedule was set
	 */
	public static function isOverdue(string $schedule, string $zone, int $since, int $now): bool {
		$last = LocationSchedule::lastMoment($schedule, $zone, $now);
		$before = $last === null ? null : LocationSchedule::lastMoment($schedule, $zone, $last - 1);
		return $before !== null && $since < $before;
	}
}
