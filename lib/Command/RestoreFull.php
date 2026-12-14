<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Command;

use OCA\NgBackup\Db\Run;
use OCA\NgBackup\Db\Target;
use OCA\NgBackup\Service\BackupService;
use OCA\NgBackup\Service\PruneService;
use OCA\NgBackup\Service\RestoreFullService;
use OCA\NgBackup\Service\TargetService;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class RestoreFull extends Command {
	public function __construct(
		private TargetService $targets,
		private RestoreFullService $restoreFull,
		private IUserManager $userManager,
		private \OCP\App\IAppManager $appManager,
		private BackupService $backups,
		private PruneService $prune,
		private \OCA\NgBackup\Db\RunMapper $runs,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('backup:restore:full')
			->setDescription('Restore the database, data directory and config: on a fresh installation (disaster recovery), or with --in-place on this running one')
			->addArgument('target', InputArgument::REQUIRED, 'Location name or id')
			->addArgument('snapshot', InputArgument::REQUIRED, 'Snapshot id (see backup:list)')
			->addOption('force', null, InputOption::VALUE_NONE, 'Also on an installation that already has more than one user, and without asking')
			->addOption('install-apps', null, InputOption::VALUE_NONE, 'First install (from the app store) or enable the apps that were enabled at backup time and are missing here')
			->addOption('skip-missing-tables', null, InputOption::VALUE_NONE, 'Older backups only: leave out tables that do not exist here and whose structure the backup does not record')
			->addOption('salvage', null, InputOption::VALUE_NONE, 'Restore what can be restored: leave out files that cannot be read, and when the database cannot be restored, put the files in a folder of their own')
			->addOption('in-place', null, InputOption::VALUE_NONE, 'Put this running installation back as it was at the restore point (see below)')
			->addOption('no-safety-backup', null, InputOption::VALUE_NONE, 'With --in-place: no backup of the installation as it is now before the restore (it cannot be undone then)')
			->addOption('compare-content', null, InputOption::VALUE_NONE, 'Also compare the content of files that look unchanged (same size and time): slower, as every file is read; use it after ransomware or other tampering')
			->setHelp(<<<'HELP'
Two uses.

On a FRESH Nextcloud installation (disaster recovery): same major version as the backup, right
after occ maintenance:install, occ backup:key:import and occ backup:target:add -- before anyone
else uses this instance.

With --in-place, on THIS running installation: everything goes back to the restore point (after
a failed upgrade, ransomware, or a large mistake). First a backup of the installation as it is
now is made and pinned, so the restore can be undone (--no-safety-backup leaves it out). Files
that are already as in the restore point stay and are not downloaded again: by size and
modification time, with --compare-content by their content too. Files and folders made since
the restore point are not deleted but moved to ngb-moved-<date>-<time>-<snapshot> in the data
directory, which users do not see. What a backup leaves out (previews, logs, caches) stays. The
same major version of Nextcloud is required, as on a fresh installation.

Apps: --install-apps first installs (from the app store) or enables every app that was enabled
when the snapshot was taken. Apps that are not in the app store (own builds) must be copied into
custom_apps by hand; the command lists what is still missing. Tables of apps that are missing or
were removed long ago are created from the structure recorded in the backup (backups made with
1.0.0-rc.2 or later), so they do not block the restore. Older backups do not record it: the
command then lists those tables per app, and --skip-missing-tables leaves them out.

Nextcloud is in maintenance mode while the restore runs. Before the database is replaced, the
restore waits until no other session on the database is busy (a background job or installation
that was already running), for up to 2 minutes; if one still is, it stops before it changes
the database or files (apps that --install-apps installed stay). Not on SQLite: there the restore waits for the database's write lock.

Steps: the database is replaced (consistent, in one transaction); the data directory is restored
directly in place; config.php is merged in -- everything from the backup except the database
connection and data directory settings, which stay as occ maintenance:install configured them
here. Other files under config/ (if any) are not restored.

Afterwards: check trusted_domains and overwritehost/overwriteprotocol match this server, and
occ maintenance:repair.
When the backup is damaged: --salvage restores what can be restored. Files whose data cannot be
read or decrypted are left out and listed. When the database cannot be restored (its dump is
damaged, or it does not fit this installation), the database stays as occ maintenance:install
made it, and the data directory and config of the backup go to ngb-salvage-<snapshot> in the
data directory instead: from there, the files can be put back by hand. The command then exits
with code 2.

Examples:
  occ backup:restore:full offsite 537bf7e9c1a4...
  occ backup:restore:full offsite 537bf7e9c1a4... --in-place
HELP);
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$force = (bool)$input->getOption('force');
		$inPlace = (bool)$input->getOption('in-place');
		if ($input->getOption('no-safety-backup') && !$inPlace) {
			$output->writeln('<error>--no-safety-backup goes with --in-place.</error>');
			return 1;
		}
		// A whole-server restore replaces the database and data directory of THIS instance. On
		// anything but a fresh install (only the admin from occ maintenance:install) that is
		// almost certainly a mistake, so it needs --force, or --in-place when it is meant.
		$users = $this->userManager->countUsersTotal(2);
		if (!$force && !$inPlace && ($users === false || $users > 1)) {
			$output->writeln('<error>This installation already has more than one user: backup:restore:full would replace its whole database and data directory. It is meant for a fresh installation. To put this running installation back to the restore point, use --in-place.</error>');
			return 1;
		}
		if (!$force && $input->isInteractive()) {
			$q = new ConfirmationQuestion($inPlace
				? 'This puts this installation back as it was at the restore point: its database, files and config.php. Changes since then are undone; files made since then are moved aside. Continue? [y/N] '
				: 'This replaces the database, the data directory and config.php of this installation. Continue? [y/N] ', false);
			if (!(new QuestionHelper())->ask($input, $output, $q)) {
				$output->writeln('Cancelled.');
				return 1;
			}
		}
		$safety = null;
		$target = null;
		$started = false; // restoreFull() was called: from then on something may have changed
		try {
			$target = $this->targets->get($input->getArgument('target'));
			$snapshot = (string)$input->getArgument('snapshot');
			$skipMissingTables = (bool)$input->getOption('skip-missing-tables');
			$salvage = (bool)$input->getOption('salvage');
			if ($inPlace) {
				$check = $this->restoreFull->checkCompatibility($target, $snapshot, $skipMissingTables);
				// Tables that are only missing because an app is not installed yet are left to
				// --install-apps: the restore checks again after it installed them.
				$appsMayFix = $input->getOption('install-apps') && $check['currentMajor'] === $check['snapshotMajor']
					&& $check['prefixMismatch'] === null && $check['missingApps'] !== [];
				if (!$check['ok'] && !$appsMayFix) {
					throw new \RuntimeException("This restore point does not fit this installation:\n" . $this->restoreFull->describeBlockers($check) . "\nNothing was changed.");
				}
				$this->restoreFull->checkInPlace($target, $snapshot);
				if (!$input->getOption('no-safety-backup')) {
					$safety = $this->safetyBackup($target, $snapshot, $output);
					if ($safety === null) {
						return 1;
					}
				}
			}
			if ($input->getOption('install-apps')) {
				$check = $this->restoreFull->checkCompatibility($target, $snapshot, $skipMissingTables, $salvage);
				foreach ($check['missingApps'] as $app) {
					$this->installApp($app, $output);
				}
			}
			$output->writeln('Nextcloud is in maintenance mode while the restore runs; it is switched off when the restore completes.');
			$started = true;
			$result = $this->restoreFull->restoreFull($target, $snapshot, $skipMissingTables, $salvage,
				static fn (string $message) => $output->writeln($message), $inPlace, (bool)$input->getOption('compare-content'));
		} catch (\Throwable $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			// Before restoreFull() nothing changed (a refused check, a safety backup that could not
			// start). In place, a restore that changed something leaves maintenance mode on: with it
			// off, it stopped before that. Never advise to run it again without a safety backup then.
			$maintenance = \OCP\Server::get(\OCP\IConfig::class)->getSystemValueBool('maintenance', false);
			$interrupted = \OCP\Server::get(\OCP\IAppConfig::class)->getValueInt(\OCA\NgBackup\AppInfo\Application::APP_ID, RestoreFullService::INTERRUPTED_KEY, 0) > 0;
			$refusedNow = !$started || $e instanceof \OCA\NgBackup\Service\NothingChangedException;
			// This attempt changed nothing. After an earlier restore that stopped halfway, maintenance
			// mode stays on, and running it again goes as after any partial restore (below).
			if (($refusedNow && !($maintenance && $interrupted)) || ($inPlace && !$maintenance)) {
				$output->writeln('Nothing was restored by this attempt; maintenance mode is ' . ($maintenance ? 'on.' : 'off.'));
				if ($interrupted && !$maintenance) {
					$output->writeln('<comment>An earlier restore stopped halfway: this installation may be partly restored. Switch maintenance mode on (occ maintenance:mode --on) until a restore has completed.</comment>');
				}
				if (!$input->getOption('salvage') && Restore::backupLooksDamaged($e)) {
					$output->writeln('The backup itself looks damaged here. --salvage restores everything that can be read and lists the rest.');
				}
				if ($safety !== null && $target !== null) {
					$output->writeln('The safety backup ' . $safety . ' stays pinned. When it is no longer needed: occ backup:pin --unpin ' . escapeshellarg($target->getName()) . ' ' . $safety);
				}
				return 1;
			}
			$retry = $inPlace ? ' --in-place --no-safety-backup' . ($input->getOption('compare-content') ? ' --compare-content' : '') : ' --force';
			if ($maintenance) {
				$output->writeln(($refusedNow ? 'This attempt changed nothing, but an earlier restore stopped halfway' : 'The restore had started')
					. ': the instance may be partly restored, and maintenance mode stays on so that nobody uses it like that.');
				$output->writeln('Fix the cause, then switch maintenance mode off and run the command again, in one line:');
				$again = 'occ backup:restore:full ' . escapeshellarg((string)$input->getArgument('target')) . ' ' . escapeshellarg((string)$input->getArgument('snapshot'))
					. ($input->getOption('skip-missing-tables') ? ' --skip-missing-tables' : '') . ($input->getOption('salvage') ? ' --salvage' : '') . $retry . ' --no-interaction';
				$output->writeln('  occ maintenance:mode --off && ' . $again);
				$output->writeln('(Without --install-apps, so the instance is open only for the seconds until the restore starts again. Apps the first run could not install are listed at the end: install those afterwards.)');
			} else {
				$output->writeln('If this happened after the restore had started, the instance may be partly restored: fix the cause and run the same command again with' . $retry . '.');
			}
			$output->writeln('If occ then says that Nextcloud needs an upgrade (the database is already the old server\'s), run occ upgrade first.');
			if (!$input->getOption('salvage') && Restore::backupLooksDamaged($e)) {
				$output->writeln('The backup itself looks damaged here. --salvage restores everything that can be read and lists the rest.');
			}
			return 1;
		}
		if ($result['dbError'] !== null) {
			$output->writeln('<error>Salvage: ' . $result['dbError'] . '</error>');
			$output->writeln(sprintf('The database stays as occ maintenance:install made it. The data directory and config of the backup (<info>%d</info> data files) are in:', $result['dataFiles']));
			$output->writeln('  ' . $result['salvageDir']);
			$output->writeln('Each user\'s files are in data/<user>/files there. Put back what is needed by hand, for example into the files of new users (then occ files:scan).');
			Restore::reportSkipped($result['skipped'], $output);
			return 2;
		}
		$output->writeln(sprintf(
			'Database restored (<info>%d</info> tables, <info>%d</info> unchanged), config merged (<info>%d</info> keys), <info>%d</info> data files restored.',
			count($result['dbReport']['restored']),
			count($result['dbReport']['skipped']),
			$result['configKeys'],
			$result['dataFiles'],
		));
		if ($result['dbReport']['created'] !== []) {
			$output->writeln(sprintf('Created <info>%d</info> tables that did not exist here (apps that are missing or were removed): %s',
				count($result['dbReport']['created']), implode(', ', $result['dbReport']['created'])));
		}
		foreach ($result['dbReport']['foreignKeyErrors'] ?? [] as $error) {
			$output->writeln('<comment>Could not add a foreign key to a created table (the data is restored): ' . $error . '</comment>');
		}
		if ($result['dbReport']['missing'] !== []) {
			$output->writeln('<comment>Left out (structure unknown): ' . implode(', ', $result['dbReport']['missing']) . '</comment>');
		}
		if ($result['missingApps'] !== []) {
			$output->writeln('<comment>These apps were enabled on the old server but are not installed here. Their data is restored; install them so they work again:</comment>');
			foreach ($result['missingApps'] as $app) {
				$output->writeln("  occ app:install $app   (not in the app store? copy it into custom_apps and run occ app:enable $app)");
			}
		}
		if (!$result['dbConsistent']) {
			$output->writeln('<comment>Warning: this snapshot\'s database dump was made over several steps (web cron), so it is not one consistent point in time. Check the instance carefully; prefer a snapshot made with system cron.</comment>');
		}
		if ($result['moved'] !== null) {
			$output->writeln(sprintf('Made since the restore point, moved aside (not deleted): <info>%d</info> files and <info>%d</info> folders, in %s',
				$result['moved']['files'], $result['moved']['folders'], $result['moved']['folder']));
		}
		if ($result['maintenanceLeftOn']) {
			$output->writeln('<comment>Maintenance mode was on before the restore and stays on: switch it off with occ maintenance:mode --off when the instance is ready.</comment>');
		}
		$output->writeln($inPlace
			? 'Next: occ maintenance:repair (and occ upgrade first if occ status says Nextcloud needs one).'
			: 'Next: check trusted_domains and overwritehost/overwriteprotocol match this server, then occ maintenance:repair.');
		$code = 0;
		if ($result['configError'] !== null) {
			$output->writeln('<comment>Salvage: config.php of the backup was not merged (' . $result['configError'] . '). Set at least \'instanceid\', \'passwordsalt\' and \'secret\' to the old server\'s values if you have them, or data encrypted with them (server-side encryption, stored passwords) cannot be read.</comment>');
			$code = 2;
		}
		return max($code, Restore::reportSkipped($result['skipped'], $output));
	}

	/**
	 * In place: back up the installation as it is now and pin that restore point, so the restore
	 * can be undone. Its snapshot id; null (and said why) when it did not complete, or could not
	 * read everything: nothing was restored.
	 */
	private function safetyBackup(Target $target, string $snapshot, OutputInterface $output): ?string {
		$start = microtime(true);
		$progress = function (Run $r) use ($output, $start): void {
			$f = json_decode($r->getStats() ?? '{}', true)['files'] ?? [];
			$output->writeln(sprintf('  %5.0fs  %-6s files %d, uploaded %.1f MiB', microtime(true) - $start, $r->getPhase(), $f['files'] ?? 0, ($f['uploaded'] ?? 0) / 1048576));
		};
		// A backup already running would be continued by start(): it began earlier, so it is
		// finished first, and the safety backup is one of its own after it.
		foreach ($this->runs->findRunning($target->getId(), BackupService::KIND_FULL) as $running) {
			$output->writeln('A backup to this location is running; it is finished first ...');
			$this->backups->runToCompletion($running, $progress);
		}
		$output->writeln('Safety backup of this installation as it is now, so that this restore can be undone ...');
		$output->writeln('  (What users change while it runs may be in neither restore point: ask them to stop working first.)');
		$run = $this->backups->start($target, 'Before restoring ' . substr($snapshot, 0, 8));
		$run = $this->backups->runToCompletion($run, $progress);
		if ($run->getStatus() !== Run::DONE) {
			$output->writeln('<error>The safety backup did not complete (' . $run->getStatus() . ': ' . $run->getError() . '). Nothing was restored. Fix the cause and try again, or restore without it: --no-safety-backup.</error>');
			return null;
		}
		$safety = (string)$run->getSnapshotId();
		$unreadable = (int)(json_decode($run->getStats() ?? '{}', true)['files']['unreadable'] ?? 0);
		if ($unreadable > 0) {
			$output->writeln('<error>The safety backup ' . $safety . ' could not read ' . $unreadable . ' files or folders (see occ backup:status): the restore could replace them, and they could not be put back. Nothing was restored. Fix their permissions and try again, or restore without a safety backup: --no-safety-backup.</error>');
			return null;
		}
		$this->prune->setPinned($target, $safety, true);
		$output->writeln('Safety backup done: <info>' . $safety . '</info>, pinned so that a cleanup keeps it.');
		$output->writeln('  To undo this restore: occ backup:restore:full ' . escapeshellarg($target->getName()) . ' ' . $safety . ' --in-place --no-safety-backup --compare-content');
		$output->writeln('  When it is no longer needed: occ backup:pin --unpin ' . escapeshellarg($target->getName()) . ' ' . $safety);
		return $safety;
	}

	/** Enable an app that is here but switched off, or install it from the app store. */
	private function installApp(string $app, OutputInterface $output): void {
		try {
			$this->appManager->getAppPath($app);
			$command = 'app:enable'; // here, but switched off
		} catch (\OCP\App\AppPathNotFoundException) {
			$command = 'app:install';
		}
		$output->writeln("Running occ $command $app ...");
		try {
			$code = $this->getApplication()?->find($command)->run(new \Symfony\Component\Console\Input\ArrayInput(['app-id' => $command === 'app:enable' ? [$app] : $app]), $output);
		} catch (\Throwable $e) {
			$code = 1;
			$output->writeln('<comment>' . $e->getMessage() . '</comment>');
		}
		if ($code !== 0) {
			$output->writeln("<comment>Could not $command $app (not in the app store?). Copy it into custom_apps and enable it, or restore without it.</comment>");
		}
	}
}
