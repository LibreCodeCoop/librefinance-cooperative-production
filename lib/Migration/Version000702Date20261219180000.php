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
 * Sector contacts: the LibreFinance contact of a legacy customer identity
 * `<tax id>|<sector>` (lfcp_sector_contacts), one row per workspace,
 * normalized tax id and normalized sector. Same portability rules as the
 * earlier migrations (short index names, no database-specific types).
 */
final class Version000702Date20261219180000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('lfcp_sector_contacts')) {
			$t = $schema->createTable('lfcp_sector_contacts');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('tax_id', 'string', ['notnull' => true, 'length' => 40]);
			$t->addColumn('sector', 'string', ['notnull' => true, 'length' => 120]);
			$t->addColumn('contact_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', 'bigint', ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['space_id', 'tax_id', 'sector'], 'lfcp_sc_key');
		}
		return $schema;
	}
}
