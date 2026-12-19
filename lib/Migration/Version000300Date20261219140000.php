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
 * Worked hours per competence, member and customer, their import batches, the
 * mapping of external customers and Kimai users, the contracted hours per
 * customer and the Kimai connection (the API token is not stored here: it
 * lives encrypted in the Nextcloud credentials manager).
 *
 * Same portability rules as the first migration: durations in BIGINT
 * seconds, competences as YYYY-MM strings, timestamps as BIGINT Unix seconds.
 */
final class Version000300Date20261219140000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('lfcp_hour_batches')) {
			$t = $schema->createTable('lfcp_hour_batches');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('competence', 'string', ['notnull' => true, 'length' => 7]);
			$t->addColumn('source', 'string', ['notnull' => true, 'length' => 8]);
			$t->addColumn('row_count', 'integer', ['notnull' => true]);
			$t->addColumn('entry_count', 'integer', ['notnull' => true]);
			$t->addColumn('skipped_count', 'integer', ['notnull' => true]);
			$t->addColumn('total_seconds', 'bigint', ['notnull' => true]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['space_id', 'competence'], 'lfcp_hb_comp');
		}

		if (!$schema->hasTable('lfcp_work_hours')) {
			$t = $schema->createTable('lfcp_work_hours');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('competence', 'string', ['notnull' => true, 'length' => 7]);
			$t->addColumn('member_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('contact_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('seconds', 'bigint', ['notnull' => true]);
			$t->addColumn('entry_count', 'integer', ['notnull' => true]);
			$t->addColumn('source', 'string', ['notnull' => true, 'length' => 8]);
			$t->addColumn('batch_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['space_id', 'competence', 'source', 'member_id', 'contact_id'], 'lfcp_wh_key');
			$t->addIndex(['batch_id'], 'lfcp_wh_batch');
		}

		if (!$schema->hasTable('lfcp_contracted_hours')) {
			$t = $schema->createTable('lfcp_contracted_hours');
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('competence', 'string', ['notnull' => true, 'length' => 7]);
			$t->addColumn('contact_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('seconds', 'bigint', ['notnull' => true]);
			$t->addColumn('source', 'string', ['notnull' => true, 'length' => 8]);
			$t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', 'bigint', ['notnull' => true]);
			// One contract per source: a manual one shadows the Kimai-derived one.
			$t->setPrimaryKey(['space_id', 'competence', 'contact_id', 'source']);
		}

		if (!$schema->hasTable('lfcp_customer_map')) {
			$t = $schema->createTable('lfcp_customer_map');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('source', 'string', ['notnull' => true, 'length' => 8]);
			$t->addColumn('external_id', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('external_name', 'string', ['notnull' => false, 'length' => 255]);
			$t->addColumn('contact_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['space_id', 'source', 'external_id'], 'lfcp_cm_ext');
		}

		if (!$schema->hasTable('lfcp_member_links')) {
			$t = $schema->createTable('lfcp_member_links');
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('source', 'string', ['notnull' => true, 'length' => 8]);
			$t->addColumn('member_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('external_id', 'string', ['notnull' => true, 'length' => 190]);
			$t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['space_id', 'source', 'member_id']);
			$t->addUniqueIndex(['space_id', 'source', 'external_id'], 'lfcp_ml_ext');
		}

		if (!$schema->hasTable('lfcp_kimai')) {
			$t = $schema->createTable('lfcp_kimai');
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('base_url', 'string', ['notnull' => true, 'length' => 255]);
			$t->addColumn('user_field', 'string', ['notnull' => true, 'length' => 16]);
			$t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['space_id']);
		}

		return $schema;
	}
}
