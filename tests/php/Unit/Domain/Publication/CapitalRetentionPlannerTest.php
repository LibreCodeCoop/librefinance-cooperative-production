<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Publication;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Publication\CapitalRetentionPlanner;
use PHPUnit\Framework\TestCase;

/** One balanced journal per member with retained capital (synthetic members and amounts). */
final class CapitalRetentionPlannerTest extends TestCase {
	public function testOneJournalPerMemberWithRetainedCapital(): void {
		$members = [
			['member_id' => 3, 'capital_cents' => 2500],
			['member_id' => 2, 'capital_cents' => 0],
			['member_id' => 1, 'capital_cents' => 3000],
			['member_id' => 4],
		];
		$plan = (new CapitalRetentionPlanner())->plan(['id' => 10, 'competence' => '2026-02'], $members,
			[1 => 500, 2 => 501, 3 => 502, 4 => 503], 71, 72);
		self::assertSame([['memberId' => 1, 'capitalCents' => 3000], ['memberId' => 3, 'capitalCents' => 2500]], $plan['meta']);
		self::assertSame([
			'date' => '2026-02-28',
			'description' => 'Integralização de capital retida na folha 2026-02',
			'reference' => 'run:10:member:1',
			'lines' => [
				['accountId' => 71, 'debitMinor' => 3000, 'memberContactId' => 500],
				['accountId' => 72, 'creditMinor' => 3000, 'memberContactId' => 500],
			],
		], $plan['journals'][0]);
		self::assertSame(502, $plan['journals'][1]['lines'][1]['memberContactId']);
	}

	public function testNothingToRetainAndUnknownMembersAreRefused(): void {
		foreach ([
			'nothing_to_retain' => [[['member_id' => 1, 'capital_cents' => 0]], [1 => 500]],
			'member_not_found' => [[['member_id' => 9, 'capital_cents' => 10]], [1 => 500]],
		] as $code => [$members, $contacts]) {
			try {
				(new CapitalRetentionPlanner())->plan(['id' => 1, 'competence' => '2026-12'], $members, $contacts, 1, 2);
				self::fail('expected ' . $code);
			} catch (DomainException $e) {
				self::assertSame($code, $e->getMessage());
			}
		}
	}
}
