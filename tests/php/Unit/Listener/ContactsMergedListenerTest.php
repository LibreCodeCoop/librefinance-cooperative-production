<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Listener;

use OCA\LibreFinanceCooperativeProduction\Listener\ContactsMergedListener;
use PHPUnit\Framework\TestCase;

/** Pure parts of the merge; moving the rows runs against LibreFinance in the integration suite. */
final class ContactsMergedListenerTest extends TestCase {
	public function testInternalContactsTakeTheKeptIdOnce(): void {
		self::assertSame([5, 9], ContactsMergedListener::mergedInternalContacts([5, 7, 9, 8], 5, [7, 8]));
		self::assertSame([3, 5], ContactsMergedListener::mergedInternalContacts([3, 7], 5, [7]));
		self::assertSame([], ContactsMergedListener::mergedInternalContacts([], 5, [7]));
	}

	/** A new table of this app that keeps a contact id must follow merges, or it would point to a deleted contact. */
	public function testEveryContactColumnFollowsTheMerge(): void {
		$found = [];
		foreach (glob(dirname(__DIR__, 4) . '/lib/Migration/*.php') ?: [] as $file) {
			$table = null;
			foreach (file($file) ?: [] as $line) {
				if (preg_match("~(?:createTable|getTable)\\('([a-z_]+)'\\)~", $line, $m)) {
					$table = $m[1];
				}
				if ($table !== null && preg_match("~(?:addColumn\\('|^\\s*')([a-z_]*contact_id)'~", $line, $m)) {
					$found[] = $table . '.' . $m[1];
				}
			}
		}
		$covered = [];
		foreach (ContactsMergedListener::REFERENCES as $table => $column) {
			$covered[] = $table . '.' . $column;
		}
		foreach (ContactsMergedListener::MORE_REFERENCES as [$table, $column]) {
			$covered[] = $table . '.' . $column;
		}
		$found = array_values(array_unique($found));
		sort($found);
		sort($covered);
		self::assertSame($found, $covered);
	}
}
