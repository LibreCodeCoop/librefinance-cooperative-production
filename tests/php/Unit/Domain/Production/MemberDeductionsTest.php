<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Production;

use OCA\LibreFinanceCooperativeProduction\Domain\Production\MemberDeductions;
use PHPUnit\Framework\TestCase;

/**
 * Liquid discounts and advances of a revenue month, the legacy
 * atualizaDescontosLiquido / atualizaAdiantamentos rules on LibreFinance
 * documents and journals. Synthetic categories, contacts and money only.
 */
final class MemberDeductionsTest extends TestCase {
	private const MONTH = '2026-04';
	private const DISCOUNT_ROOT = 40;
	private const DISCOUNT_CHILD = 41;
	private const ADVANCE = 42;
	private const OTHER_EXPENSE = 43;
	private const CONTACT_A = 500;
	private const CONTACT_B = 501;
	private const CONTACT_IDLE = 502;
	private const NOT_A_MEMBER = 600;
	private const MEMBERS = [self::CONTACT_A => 1, self::CONTACT_B => 2, self::CONTACT_IDLE => 3];
	private const TAX_IDS = ['00011122233' => 1, '11122233344' => 2, '22233344455' => 3];
	/** Members 1 and 2 have a statement in the run; member 3 has no production in the month. */
	private const SETTLED = [1 => true, 2 => true];

	/** @return array<int, array{kind: string, parentId: ?int}> */
	private static function categories(): array {
		return InputFixtures::categories() + [
			self::DISCOUNT_ROOT => ['kind' => 'expense', 'parentId' => null],
			self::DISCOUNT_CHILD => ['kind' => 'expense', 'parentId' => self::DISCOUNT_ROOT],
			self::ADVANCE => ['kind' => 'expense', 'parentId' => null],
			self::OTHER_EXPENSE => ['kind' => 'expense', 'parentId' => null],
		];
	}

	/** @return array<string, mixed> */
	private static function bill(int $id, int $category, string $due, int $total, string $status, ?int $contact): array {
		return InputFixtures::document($id, 'bill', $category, $due, $total, 0, $status,
			$status === 'paid' ? $total : 0, 0, $contact);
	}

	/**
	 * @param list<array<string, mixed>> $documents
	 * @param list<array<string, mixed>> $events
	 * @param array<string, array<string, mixed>> $overrides
	 * @return array<string, mixed>
	 */
	private static function select(array $documents, array $events = [], array $overrides = [],
		array $roots = ['liquidDiscount' => [self::DISCOUNT_ROOT], 'memberAdvance' => [self::ADVANCE]]): array {
		return (new MemberDeductions())->select(self::MONTH, $events, $documents, self::categories(), $roots, $overrides,
			self::MEMBERS, self::TAX_IDS, self::SETTLED);
	}

	/** @param array<string, mixed> $selected @return array<string, ?string> line key → excluded reason (null: counted) */
	private static function reasons(array $selected): array {
		return array_column($selected['lines'], 'reason', 'key');
	}

	public function testAdvancesArePaidBillsOfTheMemberInTheMonthEachKeptApart(): void {
		// Legacy ProducaoCooperativistaTest::testPaidAdvancesCanBeFetchedOnceAndAssignedToEachCooperado: one
		// read grouped per member, each advance kept as its own row; a document read twice is counted once.
		$documents = [
			self::bill(1, self::ADVANCE, '2026-04-05', 5000, 'paid', self::CONTACT_A),
			self::bill(2, self::ADVANCE, '2026-04-20', 2000, 'paid', self::CONTACT_A),
			self::bill(3, self::ADVANCE, '2026-04-21', 2000, 'paid', self::CONTACT_B),
			// Not paid: the legacy reads status paid only.
			self::bill(4, self::ADVANCE, '2026-04-22', 900, 'issued', self::CONTACT_A),
			self::bill(5, self::ADVANCE, '2026-04-23', 800, 'partially_paid', self::CONTACT_A),
			self::bill(6, self::ADVANCE, '2026-04-24', 700, 'draft', self::CONTACT_A),
			self::bill(7, self::ADVANCE, '2026-04-25', 600, 'cancelled', self::CONTACT_A),
			// Another month (by due date) is not read; neither is a sales invoice of the category.
			self::bill(8, self::ADVANCE, '2026-05-01', 500, 'paid', self::CONTACT_A),
			InputFixtures::document(9, 'invoice', self::ADVANCE, '2026-04-02', 400, 0, 'paid', 400, 0, self::CONTACT_A),
		];
		$selected = self::select([...$documents, $documents[0]]);
		self::assertSame([], $selected['blockers']);
		self::assertSame([1 => ['liquidDiscountCents' => 0, 'advancesCents' => [5000, 2000]],
			2 => ['liquidDiscountCents' => 0, 'advancesCents' => [2000]]], $selected['members']);
		self::assertSame(['advance:document:1' => null, 'advance:document:2' => null, 'advance:document:3' => null,
			'advance:document:4' => 'unpaid', 'advance:document:5' => 'unpaid', 'advance:document:6' => 'draft',
			'advance:document:7' => 'cancelled'], self::reasons($selected));
		$line = $selected['lines'][0];
		self::assertSame(['member_advance', 1, self::CONTACT_A, 5000, self::ADVANCE],
			[$line['kind'], $line['memberId'], $line['contactId'], $line['amountCents'], $line['categoryId']]);
		self::assertSame(['deduction' => 'member_advance', 'number' => 'SYN-1', 'dueOn' => '2026-04-05', 'status' => 'paid'],
			$line['detail']);
	}

	public function testLiquidDiscountsAreBillsOfTheRoleSubtreeInAnyStatusButCancelled(): void {
		$selected = self::select([
			self::bill(11, self::DISCOUNT_ROOT, '2026-04-10', 1500, 'issued', self::CONTACT_A),
			self::bill(12, self::DISCOUNT_CHILD, '2026-04-11', 250, 'draft', self::CONTACT_A),
			self::bill(13, self::DISCOUNT_CHILD, '2026-04-12', 300, 'paid', self::CONTACT_B),
			self::bill(14, self::DISCOUNT_CHILD, '2026-04-13', 100, 'cancelled', self::CONTACT_B),
			// Not a role category: not a deduction at all.
			self::bill(15, self::OTHER_EXPENSE, '2026-04-14', 100, 'paid', self::CONTACT_B),
		]);
		self::assertSame([], $selected['blockers']);
		self::assertSame([1 => ['liquidDiscountCents' => 1750, 'advancesCents' => []],
			2 => ['liquidDiscountCents' => 300, 'advancesCents' => []]], $selected['members']);
		self::assertSame(['liquid-discount:document:11' => null, 'liquid-discount:document:12' => null,
			'liquid-discount:document:13' => null, 'liquid-discount:document:14' => 'cancelled'], self::reasons($selected));
	}

	public function testASupplierBillNamesTheMembersInItsLines(): void {
		// Legacy testOneDiscountQueryCanBeSharedAcrossMultipleCooperados: one health plan bill of a supplier
		// names two members (legacy note lines `Cooperado: …, CPF: …, Valor: …`, here the bill lines).
		$bill = self::bill(71, self::DISCOUNT_CHILD, '2026-04-10', 6912, 'issued', self::NOT_A_MEMBER);
		$bill['lines'] = [
			['lineNo' => 1, 'description' => 'Cooperado: A, CPF: 00011122233', 'totalMinor' => 1234],
			['lineNo' => 2, 'description' => 'Cooperado: B, CPF: 111.222.333-44, Valor: R$ 56,78', 'totalMinor' => 5678],
			// Legacy `break`: only the first line naming a member counts for that member on this bill.
			['lineNo' => 3, 'description' => 'Dependente de A, CPF: 00011122233', 'totalMinor' => 999],
			// A tax id of nobody in the module, and a line naming nobody: not deducted from anyone.
			['lineNo' => 4, 'description' => 'Cooperado: X, CPF: 99988877766', 'totalMinor' => 100],
			['lineNo' => 5, 'description' => 'Taxa administrativa', 'totalMinor' => 50],
		];
		// Legacy testUpdateLiquidDiscountsIgnoresCategoriesOutsideParentHierarchy: the same bill outside the role.
		$outside = $bill;
		$outside['id'] = 72;
		$outside['categoryId'] = self::OTHER_EXPENSE;
		$nobody = self::bill(73, self::DISCOUNT_CHILD, '2026-04-11', 300, 'issued', self::NOT_A_MEMBER);
		$selected = self::select([$bill, $outside, $nobody]);
		self::assertSame([], $selected['blockers']);
		// A discount bill naming no member deducts nothing, visibly.
		self::assertSame([['code' => 'deduction_not_a_member', 'reference' => 'liquid-discount:document:73']],
			$selected['warnings']);
		self::assertSame([1 => ['liquidDiscountCents' => 1234, 'advancesCents' => []],
			2 => ['liquidDiscountCents' => 5678, 'advancesCents' => []]], $selected['members']);
		self::assertSame(['liquid-discount:document:71:1' => null, 'liquid-discount:document:71:2' => null,
			'liquid-discount:document:73' => 'not_a_member'], self::reasons($selected));
		$line = $selected['lines'][1];
		self::assertSame([2, self::NOT_A_MEMBER, 71, 2], [$line['memberId'], $line['contactId'], $line['documentId'],
			$line['detail']['lineNo']]);
	}

	public function testASupplierBillNamesTheMembersInItsNotesAsTheLegacy(): void {
		// Legacy updateLiquidDiscounts: the notes rows `Cooperado: …, CPF: <digits>, Valor: R$ <amount>`,
		// the amount of the row (not of any line), the first row per member and bill.
		$bill = self::bill(91, self::DISCOUNT_CHILD, '2026-04-10', 999999, 'issued', self::NOT_A_MEMBER);
		$bill['notes'] = "Plano de saúde 04/2026\n"
			. "Cooperado: A, CPF: 00011122233, Valor: R$ 1.592,65\n"
			. "cooperado: B, CPF: 11122233344; Valor: 10,5\n"
			. "Cooperado: A, CPF: 00011122233, Valor: R$ 7,00\n"
			. "Cooperado: X, CPF: 99988877766, Valor: R$ abc\n"
			. "\tObservação livre";
		// Lines naming a member are not read once the notes name one.
		$bill['lines'] = [['lineNo' => 1, 'description' => 'Cooperado: A, CPF: 00011122233', 'totalMinor' => 1]];
		$selected = self::select([$bill]);
		self::assertSame([], $selected['blockers']);
		self::assertSame([], $selected['warnings']);
		self::assertSame([1 => ['liquidDiscountCents' => 159265, 'advancesCents' => []],
			2 => ['liquidDiscountCents' => 1050, 'advancesCents' => []]], $selected['members']);
		self::assertSame(['liquid-discount:document:91:note:2' => null, 'liquid-discount:document:91:note:3' => null],
			self::reasons($selected));
		$line = $selected['lines'][0];
		self::assertSame([1, self::NOT_A_MEMBER, 91, 2], [$line['memberId'], $line['contactId'], $line['documentId'],
			$line['detail']['noteRow']]);
	}

	public function testANoteRowOfAMemberWithAnUnreadableAmountBlocks(): void {
		foreach (['R$ abc', '0,00', '1.5,00', '', '12,345'] as $value) {
			$bill = self::bill(92, self::DISCOUNT_CHILD, '2026-04-10', 500, 'issued', self::NOT_A_MEMBER);
			$bill['notes'] = "Cooperado: A, CPF: 00011122233, Valor: $value\nCooperado: B, CPF: 11122233344, Valor: R$ 5,00";
			$bill['lines'] = [['lineNo' => 1, 'description' => 'Cooperado: A, CPF: 00011122233', 'totalMinor' => 500]];
			$selected = self::select([$bill]);
			self::assertSame([['code' => 'deduction_note_invalid', 'reference' => 'liquid-discount:document:92:note:1']],
				$selected['blockers'], $value);
			// The valid row still counts; the lines are not read as a fallback for a bill with an invalid row.
			self::assertSame([2 => ['liquidDiscountCents' => 500, 'advancesCents' => []]], $selected['members'], $value);
		}
	}

	public function testNotesNamingNoMemberFallBackToTheLinesAndTheContact(): void {
		$lines = self::bill(93, self::DISCOUNT_CHILD, '2026-04-10', 700, 'issued', self::NOT_A_MEMBER);
		$lines['notes'] = "Cooperado: X, CPF: 99988877766, Valor: R$ 7,00\nsem cooperado";
		$lines['lines'] = [['lineNo' => 1, 'description' => 'Cooperado: B, CPF: 11122233344', 'totalMinor' => 700]];
		// A member's own bill is wholly theirs, whatever its notes say.
		$own = self::bill(94, self::DISCOUNT_CHILD, '2026-04-11', 300, 'issued', self::CONTACT_A);
		$own['notes'] = 'Cooperado: B, CPF: 11122233344, Valor: R$ 1,00';
		$selected = self::select([$lines, $own]);
		self::assertSame([], $selected['blockers']);
		self::assertSame([], $selected['warnings']);
		self::assertSame([1 => ['liquidDiscountCents' => 300, 'advancesCents' => []],
			2 => ['liquidDiscountCents' => 700, 'advancesCents' => []]], $selected['members']);
		self::assertSame(['liquid-discount:document:93:1' => null, 'liquid-discount:document:94' => null],
			self::reasons($selected));
	}

	public function testTheCompetenceAndTheTreatmentOfTheModuleApply(): void {
		$documents = [
			// Due in March, competence April by its custom field: counted in April.
			self::bill(21, self::ADVANCE, '2026-03-30', 1000, 'paid', self::CONTACT_A),
			// Due in April, moved to May by an explicit override: not April's.
			self::bill(22, self::ADVANCE, '2026-04-02', 2000, 'paid', self::CONTACT_A),
			self::bill(23, self::DISCOUNT_ROOT, '2026-04-03', 3000, 'issued', self::CONTACT_A),
		];
		$overrides = [
			'document:21' => ['competence' => '2026-04', 'discountPercent' => null, 'treatment' => null,
				'customerContactId' => null, 'sources' => ['competence' => 'custom_field']],
			'document:22' => ['competence' => '2026-05', 'discountPercent' => null, 'treatment' => null, 'customerContactId' => null],
			'document:23' => ['competence' => null, 'discountPercent' => null, 'treatment' => 'ignore', 'customerContactId' => null],
		];
		$selected = self::select($documents, [], $overrides);
		self::assertSame(['advance:document:21' => null, 'liquid-discount:document:23' => 'ignored'], self::reasons($selected));
		self::assertSame([1 => ['liquidDiscountCents' => 0, 'advancesCents' => [1000]]], $selected['members']);
		self::assertSame([['entity' => 'document:21', 'field' => 'competence', 'source' => 'custom_field', 'value' => '2026-04']],
			$selected['lines'][0]['adjustments']);
	}

	public function testStandaloneJournalsNeedTheMemberAsTheirCustomer(): void {
		$events = [
			InputFixtures::event('journal:31', '2026-04-08', 'out', 4000, null, self::ADVANCE),
			InputFixtures::event('journal:32', '2026-04-09', 'out', 500, null, self::DISCOUNT_CHILD),
			// A member returning money is not a deduction.
			InputFixtures::event('journal:33', '2026-04-10', 'in', 300, null, self::ADVANCE),
			InputFixtures::event('journal:34', '2026-04-11', 'out', 200, null, self::ADVANCE, true),
			// A document payment counts through its document, never again as a journal.
			InputFixtures::event('alloc:35', '2026-04-12', 'out', 100, 35, self::ADVANCE),
			// Booked in March: another month.
			InputFixtures::event('journal:36', '2026-03-31', 'out', 100, null, self::ADVANCE),
		];
		$blocked = self::select([], $events);
		self::assertSame([['code' => 'deduction_without_member', 'reference' => 'advance:event:journal:31'],
			['code' => 'deduction_without_member', 'reference' => 'liquid-discount:event:journal:32']], $blocked['blockers']);
		self::assertSame([], $blocked['members']);

		$named = static fn (int $contact, string $source = 'override'): array => ['competence' => null, 'discountPercent' => null,
			'treatment' => null, 'customerContactId' => $contact, 'sources' => ['customerContactId' => $source]];
		$overrides = ['event:journal:31' => $named(self::CONTACT_B), 'event:journal:32' => $named(self::NOT_A_MEMBER, 'custom_field')];
		$selected = self::select([], $events, $overrides);
		self::assertSame([], $selected['blockers']);
		self::assertSame([['code' => 'deduction_not_a_member', 'reference' => 'liquid-discount:event:journal:32']],
			$selected['warnings']);
		self::assertSame([2 => ['liquidDiscountCents' => 0, 'advancesCents' => [4000]]], $selected['members']);
		self::assertSame(['advance:event:journal:31' => null, 'liquid-discount:event:journal:32' => 'not_a_member',
			'advance:event:journal:33' => 'refund', 'advance:event:journal:34' => 'reversed'], self::reasons($selected));
		$line = $selected['lines'][0];
		self::assertSame([['journal:31'], 31, '2026-04-08', 2], [$line['eventKeys'], $line['journalId'], $line['bookedOn'],
			$line['memberId']]);

		// A customer tax id that names no contact blocks with the custom field's own issue.
		$issue = ['code' => 'customer_cnpj_unknown', 'reference' => 'journal:31|customer_cnpj'];
		$unknown = self::select([], [$events[0]], ['event:journal:31' => ['competence' => null, 'discountPercent' => null,
			'treatment' => null, 'customerContactId' => null, 'customerIssue' => $issue]]);
		self::assertSame([$issue], $unknown['blockers']);
	}

	public function testAdvancesToAnotherContactAreNotDeductedButWarned(): void {
		// Legacy: the advance query filters on the members' tax ids; any other bill is not read.
		$selected = self::select([
			self::bill(41, self::ADVANCE, '2026-04-05', 100, 'paid', self::NOT_A_MEMBER),
			self::bill(42, self::ADVANCE, '2026-04-06', 100, 'paid', null),
			self::bill(43, self::ADVANCE, '2026-04-07', 100, 'issued', self::NOT_A_MEMBER),
		]);
		self::assertSame([], $selected['blockers']);
		self::assertSame([], $selected['members']);
		self::assertSame(['advance:document:41' => 'not_a_member', 'advance:document:42' => 'not_a_member',
			'advance:document:43' => 'unpaid'], self::reasons($selected));
		self::assertSame(['deduction_not_a_member:advance:document:41', 'deduction_not_a_member:advance:document:42'],
			array_map(static fn (array $w): string => $w['code'] . ':' . $w['reference'], $selected['warnings']));
	}

	public function testAMemberWithoutProductionIsNotDeductedAndWarned(): void {
		// Legacy: only the members settled in the month are deducted (the advance stays to be settled by hand).
		$selected = self::select([self::bill(51, self::ADVANCE, '2026-04-05', 100, 'paid', self::CONTACT_IDLE)]);
		self::assertSame([], $selected['blockers']);
		self::assertSame([], $selected['members']);
		self::assertSame(['advance:document:51' => 'member_without_production'], self::reasons($selected));
		self::assertSame(3, $selected['lines'][0]['memberId']);
		self::assertSame([['code' => 'deduction_member_without_production', 'reference' => 'advance:document:51']],
			$selected['warnings']);
	}

	public function testAPaidAtFaceBillAndItsUnlinkedJournalAreDeductedByTheModelsTreatment(): void {
		// Imported advance 'paid' without payment rows (counted at face) and its bank movement imported as a
		// standalone journal naming the same member: deducted twice unless the model's overrides say
		// otherwise (the LibreCode model blocks the pair as possible_duplicate_cash until resolved).
		$bill = InputFixtures::document(81, 'bill', self::ADVANCE, '2026-04-10', 5000, 0, 'paid', 0, 0, self::CONTACT_A);
		$journal = InputFixtures::event('journal:82', '2026-04-11', 'out', 5000, null, self::ADVANCE);
		$override = static fn (?string $treatment, ?int $contact = null): array => ['competence' => null,
			'discountPercent' => null, 'treatment' => $treatment, 'customerContactId' => $contact];
		$named = ['event:journal:82' => $override(null, self::CONTACT_A)];

		self::assertSame([1 => ['liquidDiscountCents' => 0, 'advancesCents' => [5000, 5000]]],
			self::select([$bill], [$journal], $named)['members']);
		// 'ignore' on either side: deducted once.
		foreach ([['event:journal:82' => $override('ignore', self::CONTACT_A)],
			$named + ['document:81' => $override('ignore')]] as $ignored) {
			self::assertSame([1 => ['liquidDiscountCents' => 0, 'advancesCents' => [5000]]],
				self::select([$bill], [$journal], $ignored)['members']);
		}
		// 'distinct': both are distinct money and both are deducted.
		$distinct = ['event:journal:82' => $override('distinct', self::CONTACT_A)];
		self::assertSame([1 => ['liquidDiscountCents' => 0, 'advancesCents' => [5000, 5000]]],
			self::select([$bill], [$journal], $distinct)['members']);
	}

	public function testNothingIsReadWithoutTheRoles(): void {
		self::assertSame(['lines' => [], 'blockers' => [], 'warnings' => [], 'members' => []],
			self::select([self::bill(61, self::ADVANCE, '2026-04-05', 100, 'paid', self::CONTACT_A)], [],
				[], ['liquidDiscount' => [], 'memberAdvance' => []]));
	}
}
