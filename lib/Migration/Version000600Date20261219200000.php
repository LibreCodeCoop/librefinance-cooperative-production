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
 * Capital retained from the payroll, recorded per member in LibreFinance: the
 * two accounts of the entry (nullable columns of lfcp_settings; rows saved
 * before 0.6.0 are not configured) and one row per posting attempt of a run
 * (lfcp_capital_retentions: revision, idempotency key, the exact journal
 * request, the core's answer, status pending → posted → voided). Same
 * portability rules as the earlier migrations.
 */
final class Version000600Date20261219200000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$settings = $schema->getTable('lfcp_settings');
		$columns = [
			'cap_debit_account_id' => ['bigint', ['notnull' => false, 'unsigned' => true]],
			'cap_credit_account_id' => ['bigint', ['notnull' => false, 'unsigned' => true]],
			'cap_updated_by' => ['string', ['notnull' => false, 'length' => 64]],
			'cap_updated_at' => ['bigint', ['notnull' => false]],
		];
		foreach ($columns as $name => [$type, $opts]) {
			if (!$settings->hasColumn($name)) {
				$settings->addColumn($name, $type, $opts);
			}
		}

		if (!$schema->hasTable('lfcp_capital_retentions')) {
			$t = $schema->createTable('lfcp_capital_retentions');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('run_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('competence', 'string', ['notnull' => true, 'length' => 7]);
			$t->addColumn('revision', 'integer', ['notnull' => true]);
			$t->addColumn('op_key', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
			$t->addColumn('request', 'text', ['notnull' => true]);
			$t->addColumn('result', 'text', ['notnull' => false]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'bigint', ['notnull' => true]);
			$t->addColumn('posted_at', 'bigint', ['notnull' => false]);
			$t->addColumn('voided_by', 'string', ['notnull' => false, 'length' => 64]);
			$t->addColumn('voided_at', 'bigint', ['notnull' => false]);
			$t->addColumn('void_reason', 'string', ['notnull' => false, 'length' => 255]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['space_id', 'competence', 'revision'], 'lfcp_cap_rev');
			$t->addUniqueIndex(['space_id', 'op_key'], 'lfcp_cap_key');
			$t->addIndex(['space_id', 'run_id'], 'lfcp_cap_run');
		}
		return $schema;
	}
}
