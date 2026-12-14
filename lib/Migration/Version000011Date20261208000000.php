<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Weekly quick check of the newest restore point, per location (null: off). */
final class Version000011Date20261208000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('ngb_targets');
		if (!$t->hasColumn('verify_weekly')) {
			$t->addColumn('verify_weekly', Types::BOOLEAN, ['notnull' => false]);
			return $schema;
		}
		return null;
	}
}
