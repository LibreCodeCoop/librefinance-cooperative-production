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
 * Annual FRRA settlement: the FRRA a member's statement releases in the FRRA
 * settlement month (lfcp_run_members.annual_frra_cents; null in the other
 * months, for legal entities and for rows before 0.8.1). Same portability
 * rules as the earlier migrations.
 */
final class Version000801Date20261220090000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$members = $schema->getTable('lfcp_run_members');
		if ($members->hasColumn('annual_frra_cents')) {
			return null;
		}
		$members->addColumn('annual_frra_cents', 'bigint', ['notnull' => false]);
		return $schema;
	}
}
