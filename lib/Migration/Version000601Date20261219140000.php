<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.6.1: the accounts of the capital retention entry move to their own table
 * (lfcp_retention_settings), so a workspace without production settings (one
 * that only imports historical closings) can configure them. Accounts saved
 * in 0.6.0 (cap_* columns of lfcp_settings) are copied after the schema
 * change; those columns are no longer read. The external key of imported
 * runs is no longer unique, so a replaced historical closing keeps its key on
 * the superseded run (lfcp_run_ext becomes the plain index lfcp_run_extkey;
 * imports keep one approved run per key under the competence's guard row).
 * Same portability rules as the earlier migrations.
 */
final class Version000601Date20261219140000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('lfcp_retention_settings')) {
			$t = $schema->createTable('lfcp_retention_settings');
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('debit_account_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('credit_account_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['space_id']);
		}

		$runs = $schema->getTable('lfcp_runs');
		if ($runs->hasIndex('lfcp_run_ext')) {
			$runs->dropIndex('lfcp_run_ext');
		}
		if (!$runs->hasIndex('lfcp_run_extkey')) {
			$runs->addIndex(['space_id', 'competence', 'import_source', 'external_key'], 'lfcp_run_extkey');
		}
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('lfcp_settings') || !$schema->getTable('lfcp_settings')->hasColumn('cap_updated_at')) {
			return;
		}
		$q = $this->db->getQueryBuilder();
		$q->select('space_id', 'cap_debit_account_id', 'cap_credit_account_id', 'cap_updated_by', 'cap_updated_at')
			->from('lfcp_settings')
			->where($q->expr()->isNotNull('cap_updated_at'));
		$result = $q->executeQuery();
		while (($row = $result->fetchAssociative()) !== false) {
			if ($row['cap_debit_account_id'] === null || $row['cap_credit_account_id'] === null) {
				continue;
			}
			$this->db->insertIgnoreConflict('lfcp_retention_settings', [
				'space_id' => (int)$row['space_id'],
				'debit_account_id' => (int)$row['cap_debit_account_id'],
				'credit_account_id' => (int)$row['cap_credit_account_id'],
				'updated_by' => (string)$row['cap_updated_by'],
				'updated_at' => (int)$row['cap_updated_at'],
			]);
		}
		$result->closeCursor();
	}
}
