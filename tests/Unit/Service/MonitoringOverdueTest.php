<?php

declare(strict_types=1);

namespace OCA\NgBackup\Tests\Unit\Service;

use OCA\NgBackup\Service\MonitoringService as M;
use PHPUnit\Framework\TestCase;

class MonitoringOverdueTest extends TestCase {
	private static function overdue(string $schedule, string $last, string $now): bool {
		return M::isOverdue($schedule, 'UTC', (int)strtotime($last . ' UTC'), (int)strtotime($now . ' UTC'));
	}

	public function testDaily(): void {
		$this->assertFalse(self::overdue('02:00', '2026-12-07 02:30', '2026-12-08 02:01'), 'the backup of today runs');
		$this->assertFalse(self::overdue('02:00', '2026-12-07 02:30', '2026-12-09 01:59'), 'and has until the next moment');
		$this->assertTrue(self::overdue('02:00', '2026-12-07 02:30', '2026-12-09 02:00'));
	}

	public function testAShorterScheduleIsOverdueSooner(): void {
		$this->assertFalse(self::overdue('02:00/6', '2026-12-08 02:30', '2026-12-08 13:59'));
		$this->assertTrue(self::overdue('02:00/6', '2026-12-08 02:30', '2026-12-08 14:00'));
		$this->assertFalse(self::overdue('02:00/6', '2026-12-08 20:30', '2026-12-09 07:59'), 'over midnight');
	}

	public function testWithoutAScheduleNeverOverdue(): void {
		$this->assertFalse(self::overdue('', '2020-01-01 00:00', '2026-12-08 12:00'));
	}
}
