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
 * Optional Nextcloud account of a member (lfcp_members.user_id): null until a
 * manager links it, at most one member per account in a workspace (several
 * members may stay unlinked). Existing rows read as unlinked.
 */
final class Version000902Date20261221040000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('lfcp_members');
		if ($t->hasColumn('user_id')) {
			return null;
		}
		$t->addColumn('user_id', 'string', ['notnull' => false, 'length' => 64]);
		$t->addUniqueIndex(['space_id', 'user_id'], 'lfcp_mem_user');
		return $schema;
	}
}
