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
 * Valued production entries: the workspace's production model (nullable
 * column of lfcp_settings; rows saved before 0.7.0 keep the revenue
 * distribution) and lfcp_production_entries, one row per valued entry posted
 * by a source app, unique per workspace, source and external key. Same
 * portability rules as the earlier migrations (short index names, no
 * database-specific types).
 */
final class Version000700Date20261219220000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$settings = $schema->getTable('lfcp_settings');
		if (!$settings->hasColumn('production_model')) {
			$settings->addColumn('production_model', 'string', ['notnull' => false, 'length' => 24]);
		}

		if (!$schema->hasTable('lfcp_production_entries')) {
			$t = $schema->createTable('lfcp_production_entries');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('competence', 'string', ['notnull' => true, 'length' => 7]);
			$t->addColumn('source', 'string', ['notnull' => true, 'length' => 32]);
			$t->addColumn('external_key', 'string', ['notnull' => true, 'length' => 128]);
			$t->addColumn('member_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('contact_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('contract_ref', 'string', ['notnull' => false, 'length' => 80]);
			$t->addColumn('units', 'string', ['notnull' => true, 'length' => 24]);
			$t->addColumn('units_kind', 'string', ['notnull' => true, 'length' => 8]);
			$t->addColumn('amount_cents', 'bigint', ['notnull' => true]);
			$t->addColumn('evidence_ref', 'string', ['notnull' => false, 'length' => 120]);
			$t->addColumn('batch_hash', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['space_id', 'source', 'external_key'], 'lfcp_pe_key');
			$t->addIndex(['space_id', 'competence', 'source'], 'lfcp_pe_comp');
		}
		return $schema;
	}
}
