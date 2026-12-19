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
 * Publication of approved runs as LibreFinance bills: the publication
 * settings (nullable columns of lfcp_settings; rows saved before 0.5.0 keep
 * the defaults), one row per publication attempt of a run (lfcp_publications:
 * revision, idempotency key, the exact bill request, status pending →
 * published → voided) and one row per bill the core created
 * (lfcp_publication_bills), and the capital part of each member's discounts
 * (lfcp_run_members.capital_cents). Same portability rules as the earlier migrations.
 */
final class Version000500Date20261219180000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$settings = $schema->getTable('lfcp_settings');
		$columns = [
			'pub_inss_contact_id' => ['bigint', ['notnull' => false, 'unsigned' => true]],
			'pub_irpf_contact_id' => ['bigint', ['notnull' => false, 'unsigned' => true]],
			'pub_production_category_id' => ['bigint', ['notnull' => false, 'unsigned' => true]],
			'pub_frra_category_id' => ['bigint', ['notnull' => false, 'unsigned' => true]],
			'pub_tax_category_id' => ['bigint', ['notnull' => false, 'unsigned' => true]],
			'pub_payment_business_days' => ['smallint', ['notnull' => false]],
			'pub_frra_payment_month' => ['smallint', ['notnull' => false]],
			'pub_country' => ['string', ['notnull' => false, 'length' => 2]],
			'pub_prefixes' => ['string', ['notnull' => false, 'length' => 128]],
			'pub_updated_by' => ['string', ['notnull' => false, 'length' => 64]],
			'pub_updated_at' => ['bigint', ['notnull' => false]],
		];
		foreach ($columns as $name => [$type, $opts]) {
			if (!$settings->hasColumn($name)) {
				$settings->addColumn($name, $type, $opts);
			}
		}

		// The part of a member's discounts retained as capital (cota parte), for calculated
		// (capital deduction of the terms) and imported runs alike; rows before 0.5.0 have none.
		$members = $schema->getTable('lfcp_run_members');
		if (!$members->hasColumn('capital_cents')) {
			$members->addColumn('capital_cents', 'bigint', ['notnull' => false, 'default' => 0]);
		}

		if (!$schema->hasTable('lfcp_publications')) {
			$t = $schema->createTable('lfcp_publications');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('run_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('competence', 'string', ['notnull' => true, 'length' => 7]);
			$t->addColumn('revision', 'integer', ['notnull' => true]);
			$t->addColumn('op_key', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
			$t->addColumn('request', 'text', ['notnull' => true]);
			$t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', 'bigint', ['notnull' => true]);
			$t->addColumn('published_at', 'bigint', ['notnull' => false]);
			$t->addColumn('voided_by', 'string', ['notnull' => false, 'length' => 64]);
			$t->addColumn('voided_at', 'bigint', ['notnull' => false]);
			$t->addColumn('void_reason', 'string', ['notnull' => false, 'length' => 255]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['space_id', 'competence', 'revision'], 'lfcp_pub_rev');
			$t->addUniqueIndex(['space_id', 'op_key'], 'lfcp_pub_key');
			$t->addIndex(['space_id', 'run_id'], 'lfcp_pub_run');
		}

		if (!$schema->hasTable('lfcp_publication_bills')) {
			$t = $schema->createTable('lfcp_publication_bills');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('publication_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('seq', 'integer', ['notnull' => true]);
			$t->addColumn('invoice_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('number', 'string', ['notnull' => true, 'length' => 80]);
			$t->addColumn('status', 'string', ['notnull' => true, 'length' => 24]);
			$t->addColumn('total_cents', 'bigint', ['notnull' => true]);
			$t->addColumn('withheld_cents', 'bigint', ['notnull' => true]);
			$t->addColumn('obligation_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['publication_id', 'seq'], 'lfcp_pubb_seq');
			$t->addIndex(['space_id', 'invoice_id'], 'lfcp_pubb_inv');
		}
		return $schema;
	}
}
