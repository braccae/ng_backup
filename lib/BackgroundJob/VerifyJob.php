<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\BackgroundJob;

use OCA\NgBackup\Service\VerifyRunService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;

/**
 * Starts the weekly checks and moves a running check forward, a step per cron run. Not part of
 * BackupJob, so that a check that is cut off cannot hold up the backups.
 */
final class VerifyJob extends TimedJob {
	private bool $working = false;

	public function __construct(
		ITimeFactory $time,
		private VerifyRunService $verify,
		private IJobList $jobList,
	) {
		parent::__construct($time);
		$this->setInterval(60); // see BackupJob
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	protected function run($argument): void {
		// Nextcloud 32 keeps a job whose process died reserved for 12 hours.
		$this->working = true;
		register_shutdown_function(function (): void {
			if ($this->working) {
				$this->verify->afterFatalError(); // first: it rolls back an open transaction
				@ini_set('memory_limit', (string)(memory_get_usage(true) + (64 << 20)));
				$this->jobList->unlockJob($this);
			}
		});
		try {
			$this->verify->startScheduled();
			$this->verify->work(microtime(true) + (PHP_SAPI === 'cli' ? 240.0 : 20.0));
		} finally {
			$this->working = false;
		}
	}
}
