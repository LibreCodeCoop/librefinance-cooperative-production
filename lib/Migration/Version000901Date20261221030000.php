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
 * Payment batches prepared from a published run (lfcp_payment_batches): one
 * row per request, pending while the core creates the draft batch, then the
 * core batch id, its item count and total, and the members left out for
 * lacking a payment destination. Same portability rules as the earlier
 * migrations.
 */
final class Version000901Date20261221030000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('lfcp_payment_batches')) {
			return null;
		}
		$t = $schema->createTable('lfcp_payment_batches');
		$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
		$t->addColumn('run_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
		$t->addColumn('publication_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
		$t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
		$t->addColumn('batch_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
		$t->addColumn('item_count', 'integer', ['notnull' => true, 'default' => 0]);
		$t->addColumn('total_cents', 'bigint', ['notnull' => true, 'default' => 0]);
		$t->addColumn('excluded', 'text', ['notnull' => false]);
		$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
		$t->addColumn('created_at', 'bigint', ['notnull' => true]);
		$t->setPrimaryKey(['id']);
		$t->addIndex(['space_id', 'run_id'], 'lfcp_payb_run');
		return $schema;
	}
}
