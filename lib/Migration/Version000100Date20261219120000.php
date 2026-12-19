<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Module settings and cooperative members with the history of their terms.
 *
 * Module-owned lfcp_* tables only; core lf* tables are never touched. Portable
 * types for SQLite, PostgreSQL, MariaDB and MySQL: money in BIGINT minor units,
 * decimals (percentages, weights) as canonical strings, competences as YYYY-MM
 * strings, timestamps as BIGINT Unix seconds. Table and index names stay
 * within the Nextcloud length limits with any table prefix.
 */
final class Version000100Date20261219120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('lfcp_settings')) {
			$t = $schema->createTable('lfcp_settings');
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('reference_percent', 'string', ['notnull' => true, 'length' => 25]);
			$t->addColumn('cap_multiplier', 'string', ['notnull' => true, 'length' => 25]);
			$t->addColumn('hours_per_day', 'smallint', ['notnull' => true]);
			$t->addColumn('frra_divisor', 'smallint', ['notnull' => true]);
			$t->addColumn('allowance_percent', 'string', ['notnull' => true, 'length' => 25]);
			$t->addColumn('internal_contact_ids', 'text', ['notnull' => true]);
			$t->addColumn('production_category_ids', 'text', ['notnull' => true]);
			$t->addColumn('payment_day', 'smallint', ['notnull' => false]);
			$t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['space_id']);
		}

		if (!$schema->hasTable('lfcp_members')) {
			$t = $schema->createTable('lfcp_members');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('contact_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('tax_id', 'string', ['notnull' => true, 'length' => 14]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['space_id', 'contact_id'], 'lfcp_mem_contact');
			$t->addUniqueIndex(['space_id', 'tax_id'], 'lfcp_mem_tax');
		}

		if (!$schema->hasTable('lfcp_member_versions')) {
			$t = $schema->createTable('lfcp_member_versions');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('member_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('effective_from', 'string', ['notnull' => true, 'length' => 7]);
			$t->addColumn('dependents', 'smallint', ['notnull' => true]);
			$t->addColumn('weight', 'string', ['notnull' => true, 'length' => 25]);
			$t->addColumn('contracted_hours', 'smallint', ['notnull' => true]);
			$t->addColumn('active_from', 'string', ['notnull' => true, 'length' => 7]);
			$t->addColumn('active_through', 'string', ['notnull' => false, 'length' => 7]);
			$t->addColumn('capital_deduction_minor', 'bigint', ['notnull' => true]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['member_id', 'effective_from'], 'lfcp_mv_from');
			$t->addIndex(['space_id', 'member_id'], 'lfcp_mv_space');
		}

		return $schema;
	}
}
