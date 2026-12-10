<?php

declare(strict_types=1);

namespace OCA\DutyCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Weekly Plan Overview (FM-01): flat weekly Soll for non-rotation orgs.
 *
 * `dc_employees.weekly_target_minutes` is a nullable additive column:
 * NULL = "no flat target" (never 0 — 0 would render as a real 0 h Soll).
 * Uninstall needs no extra step: UninstallDropTables drops the table wholesale.
 * Portable (MySQL/PostgreSQL) and idempotent via hasColumn guard.
 */
class Version1023Date20261209120000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('dc_employees')) {
			$table = $schema->getTable('dc_employees');
			if (!$table->hasColumn('weekly_target_minutes')) {
				$table->addColumn('weekly_target_minutes', Types::INTEGER, ['notnull' => false]);
			}
		}

		return $schema;
	}
}
