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
 * Production runs and their calculation memory: the run header (status,
 * input hash, approval, supersession, imported closings), one row per member
 * statement, one row per indicator and one row per input line with the core
 * ids it came from. The closing guard (lfcp_closings): one row per worked
 * competence holding its approved run, and one lock row per workspace
 * (competence '*'), both changed only by conditional updates inside the
 * approval transaction so concurrent approvals and imports cannot close a
 * competence twice or appropriate a receipt beyond its face value. Module-side overrides of core entries (financial
 * competence, fixed discount, production treatment, customer) and the
 * category roles of the settings.
 *
 * Same portability rules as the earlier migrations: money in BIGINT cents,
 * decimals as canonical strings, competences as YYYY-MM strings, timestamps
 * as BIGINT Unix seconds, JSON in TEXT, short index names.
 */
final class Version000400Date20261219160000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$settings = $schema->getTable('lfcp_settings');
		foreach (['customer_cost_category_ids', 'internal_expense_category_ids', 'surplus_category_ids',
			'capital_category_ids'] as $column) {
			if (!$settings->hasColumn($column)) {
				// Nullable: rows saved before 0.4.0 have no roles (null = none).
				$settings->addColumn($column, 'text', ['notnull' => false]);
			}
		}

		if (!$schema->hasTable('lfcp_overrides')) {
			$t = $schema->createTable('lfcp_overrides');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('entity_kind', 'string', ['notnull' => true, 'length' => 8]);
			$t->addColumn('entity_key', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('competence', 'string', ['notnull' => false, 'length' => 7]);
			$t->addColumn('discount_percent', 'string', ['notnull' => false, 'length' => 25]);
			$t->addColumn('treatment', 'string', ['notnull' => false, 'length' => 16]);
			$t->addColumn('customer_contact_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['space_id', 'entity_kind', 'entity_key'], 'lfcp_ov_key');
		}

		if (!$schema->hasTable('lfcp_runs')) {
			$t = $schema->createTable('lfcp_runs');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('competence', 'string', ['notnull' => true, 'length' => 7]);
			$t->addColumn('revenue_competence', 'string', ['notnull' => true, 'length' => 7]);
			$t->addColumn('source', 'string', ['notnull' => true, 'length' => 16]);
			$t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
			$t->addColumn('input_hash', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('kernel_version', 'string', ['notnull' => true, 'length' => 32]);
			$t->addColumn('import_source', 'string', ['notnull' => false, 'length' => 32]);
			$t->addColumn('external_key', 'string', ['notnull' => false, 'length' => 64]);
			$t->addColumn('blockers', 'text', ['notnull' => false]);
			$t->addColumn('warnings', 'text', ['notnull' => false]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'bigint', ['notnull' => true]);
			$t->addColumn('approved_by', 'string', ['notnull' => false, 'length' => 64]);
			$t->addColumn('approved_at', 'bigint', ['notnull' => false]);
			$t->addColumn('superseded_by', 'bigint', ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('superseded_at', 'bigint', ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['space_id', 'competence'], 'lfcp_run_comp');
			// Imported closings are idempotent by key; calculated runs leave both NULL.
			$t->addUniqueIndex(['space_id', 'competence', 'import_source', 'external_key'], 'lfcp_run_ext');
		}

		if (!$schema->hasTable('lfcp_run_members')) {
			$t = $schema->createTable('lfcp_run_members');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('run_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('member_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('tax_id', 'string', ['notnull' => true, 'length' => 14]);
			$t->addColumn('seconds', 'bigint', ['notnull' => true]);
			$t->addColumn('shifts', 'integer', ['notnull' => false]);
			$t->addColumn('weight', 'string', ['notnull' => false, 'length' => 25]);
			$t->addColumn('dependents', 'smallint', ['notnull' => false]);
			$t->addColumn('production_cents', 'bigint', ['notnull' => true]);
			$t->addColumn('surplus_cents', 'bigint', ['notnull' => false]);
			$t->addColumn('frra_cents', 'bigint', ['notnull' => false]);
			$t->addColumn('allowance_cents', 'bigint', ['notnull' => false]);
			$t->addColumn('gross_cents', 'bigint', ['notnull' => false]);
			$t->addColumn('taxable_cents', 'bigint', ['notnull' => false]);
			$t->addColumn('inss_cents', 'bigint', ['notnull' => false]);
			$t->addColumn('irpf_base_cents', 'bigint', ['notnull' => false]);
			$t->addColumn('irpf_cents', 'bigint', ['notnull' => false]);
			$t->addColumn('other_discounts_cents', 'bigint', ['notnull' => false]);
			$t->addColumn('discounts_cents', 'bigint', ['notnull' => true]);
			$t->addColumn('net_cents', 'bigint', ['notnull' => true]);
			$t->addColumn('transfer_cents', 'bigint', ['notnull' => false]);
			$t->addColumn('tax_year', 'smallint', ['notnull' => false]);
			$t->addColumn('tax_month', 'smallint', ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['run_id', 'member_id'], 'lfcp_rm_key');
			$t->addIndex(['space_id', 'member_id'], 'lfcp_rm_member');
		}

		if (!$schema->hasTable('lfcp_run_memory')) {
			$t = $schema->createTable('lfcp_run_memory');
			$t->addColumn('run_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('indicator', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('value', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('unit', 'string', ['notnull' => true, 'length' => 8]);
			$t->setPrimaryKey(['run_id', 'indicator']);
		}

		if (!$schema->hasTable('lfcp_run_lines')) {
			$t = $schema->createTable('lfcp_run_lines');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('run_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('line_no', 'integer', ['notnull' => true]);
			$t->addColumn('kind', 'string', ['notnull' => true, 'length' => 24]);
			$t->addColumn('line_key', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('identity', 'string', ['notnull' => false, 'length' => 64]);
			$t->addColumn('document_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('journal_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('category_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('contact_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('member_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('amount_cents', 'bigint', ['notnull' => true]);
			$t->addColumn('detail', 'text', ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['run_id', 'line_no'], 'lfcp_rl_run');
			$t->addIndex(['space_id', 'identity'], 'lfcp_rl_ident');
		}

		if (!$schema->hasTable('lfcp_closings')) {
			$t = $schema->createTable('lfcp_closings');
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			// YYYY-MM of the worked competence, or '*' for the workspace lock row.
			$t->addColumn('competence', 'string', ['notnull' => true, 'length' => 7]);
			$t->addColumn('approved_run_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('version', 'bigint', ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['space_id', 'competence']);
		}

		return $schema;
	}
}
