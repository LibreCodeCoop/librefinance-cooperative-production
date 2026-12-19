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
 * Member deductions: the category roles liquid discount and member advance
 * (lfcp_settings, JSON in TEXT, null = none) and, per member statement, the
 * liquid discounts and advances deducted from the net (lfcp_run_members,
 * BIGINT cents, null for statements stored before 0.8.0 and imported ones).
 * Same portability rules as the earlier migrations.
 */
final class Version000800Date20261219230000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$settings = $schema->getTable('lfcp_settings');
		foreach (['liquid_discount_category_ids', 'member_advance_category_ids'] as $column) {
			if (!$settings->hasColumn($column)) {
				$settings->addColumn($column, 'text', ['notnull' => false]);
			}
		}
		$members = $schema->getTable('lfcp_run_members');
		foreach (['liquid_discount_cents', 'advances_cents'] as $column) {
			if (!$members->hasColumn($column)) {
				$members->addColumn($column, 'bigint', ['notnull' => false]);
			}
		}
		return $schema;
	}
}
