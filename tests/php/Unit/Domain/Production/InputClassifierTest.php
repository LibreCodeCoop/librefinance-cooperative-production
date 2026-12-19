<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Production;

use OCA\LibreFinanceCooperativeProduction\Domain\Production\InputClassifier;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\LegacyFields;
use PHPUnit\Framework\TestCase;

/**
 * Classification of synthetic core cash events and documents of one revenue
 * month (legacy Movimentacao::loadMovimentacao rules).
 */
final class InputClassifierTest extends TestCase {
	public const MONTH = '2026-04';
	public const INCOME_ROOT = 10;
	public const SERVICES = 11;
	public const OTHER_INCOME = 12;
	public const CAPITAL = 13;
	public const SURPLUS = 14;
	public const COSTS = 20;
	public const INTERNAL = 21;
	public const UNCLASSIFIED_EXPENSE = 22;
	public const CUSTOMER = 300;

	/** @return array<int, array{kind: string, parentId: ?int}> */
	public static function categories(): array {
		return [
			self::INCOME_ROOT => ['kind' => 'income', 'parentId' => null],
			self::SERVICES => ['kind' => 'income', 'parentId' => self::INCOME_ROOT],
			self::OTHER_INCOME => ['kind' => 'income', 'parentId' => null],
			self::CAPITAL => ['kind' => 'income', 'parentId' => null],
			self::SURPLUS => ['kind' => 'income', 'parentId' => null],
			self::COSTS => ['kind' => 'expense', 'parentId' => null],
			self::INTERNAL => ['kind' => 'expense', 'parentId' => null],
			self::UNCLASSIFIED_EXPENSE => ['kind' => 'expense', 'parentId' => null],
		];
	}

	/** @return array{production: list<int>, customerCost: list<int>, internalExpense: list<int>, surplus: list<int>, capital: list<int>} */
	public static function roots(): array {
		return ['production' => [self::INCOME_ROOT], 'customerCost' => [self::COSTS], 'internalExpense' => [self::INTERNAL],
			'surplus' => [self::SURPLUS], 'capital' => [self::CAPITAL]];
	}

	/** @return array<string, mixed> */
	public static function event(string $key, string $day, string $direction, int $minor, ?int $document = null,
		?int $category = null, bool $reversed = false): array {
		return ['eventKey' => $key, 'source' => $document === null ? 'journal' : 'allocation', 'bookedOn' => $day,
			'direction' => $direction, 'amountMinor' => $minor, 'currency' => 'BRL', 'documentId' => $document,
			'journalId' => (int)substr($key, strpos($key, ':') + 1), 'bankAccountId' => 1, 'categoryId' => $category,
			'reversed' => $reversed, 'reversalOfJournalId' => null];
	}

	/** @return array<string, mixed> */
	public static function document(int $id, string $kind, int $category, string $due, int $subtotal, int $withheld,
		string $status = 'issued', int $paid = 0, int $historical = 0, ?int $contact = self::CUSTOMER): array {
		return ['id' => $id, 'kind' => $kind, 'number' => 'SYN-' . $id, 'status' => $status,
			'archived' => $status === 'archived', 'historical' => false, 'sourceStatus' => null, 'contactId' => $contact,
			'categoryId' => $category, 'currency' => 'BRL', 'issueOn' => $due, 'dueOn' => $due,
			'subtotalMinor' => $subtotal, 'taxMinor' => 0, 'withheldMinor' => $withheld,
			'totalMinor' => $subtotal - $withheld, 'paidMinor' => $paid, 'evidencePaidMinor' => 0,
			'historicalPaymentsMinor' => $historical, 'lines' => []];
	}

	/**
	 * @param list<array<string, mixed>> $events
	 * @param array<int, array<string, mixed>> $documents
	 * @param list<array<string, mixed>> $due
	 * @param array<string, array<string, mixed>> $overrides
	 * @param array<string, int> $appropriated
	 * @return array<string, mixed>
	 */
	private static function classify(array $events, array $documents = [], array $due = [], array $overrides = [],
		array $appropriated = []): array {
		$full = [];
		foreach ($overrides as $key => $o) {
			$full[$key] = $o + ['competence' => null, 'discountPercent' => null, 'treatment' => null, 'customerContactId' => null];
		}
		return (new InputClassifier())->classify(self::MONTH, $events, $documents, $due, self::categories(), self::roots(),
			$full, $appropriated);
	}

	/** @param array<string, mixed> $result @return array<string, string> key → kind or excluded:reason */
	private static function kinds(array $result): array {
		$out = [];
		foreach ($result['lines'] as $line) {
			$out[$line['key']] = $line['kind'] === 'excluded' ? 'excluded:' . $line['reason'] : $line['kind'];
		}
		ksort($out);
		return $out;
	}

	/** @param array<string, string> $a @return array<string, string> */
	private static function sorted(array $a): array {
		ksort($a);
		return $a;
	}

	private static function assertDecimal(string $expected, string $actual): void {
		self::assertSame(0, bccomp($expected, $actual, 20), $actual);
	}

	public function testDocumentPaymentsOfTheMonthAreGroupedAndProrated(): void {
		// Invoice 1: subtotal 1000.00, 100.00 withheld, total 900.00, paid 450.00 + 270.00 in April
		// and 180.00 in May (not this month).
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-04-30', 100000, 10000, 'partially_paid', 90000);
		$result = self::classify([
			self::event('alloc:1', '2026-04-05', 'in', 45000, 1),
			self::event('alloc:2', '2026-04-20', 'in', 27000, 1),
			self::event('alloc:3', '2026-05-02', 'in', 18000, 1),
		], [1 => $doc]);
		self::assertSame([], $result['blockers']);
		self::assertSame([['key' => 'document:1', 'customer' => (string)self::CUSTOMER, 'amount' => '720.00',
			'gross' => '800.00000000000000000000', 'general' => false, 'taxTotal' => '80.00000000000000000000']],
			$result['receipts']);
		self::assertSame(['alloc:1', 'alloc:2'], $result['lines'][0]['eventKeys']);
		self::assertSame('document:1', $result['lines'][0]['identity']);
	}

	public function testOverrideMovesAnEventToAnotherCompetence(): void {
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-04-30', 10000, 0, 'paid', 10000);
		$result = self::classify([
			self::event('alloc:1', '2026-04-05', 'in', 6000, 1),
			self::event('alloc:2', '2026-03-28', 'in', 4000, 1),
		], [1 => $doc], [], ['event:alloc:1' => ['competence' => '2026-05'], 'event:alloc:2' => ['competence' => self::MONTH]]);
		self::assertSame('40.00', $result['receipts'][0]['amount']);
		self::assertSame(['alloc:2'], $result['lines'][0]['eventKeys']);
	}

	public function testStandaloneJournals(): void {
		$result = self::classify([
			self::event('journal:1', '2026-04-01', 'in', 50000, null, self::OTHER_INCOME),
			self::event('journal:2', '2026-04-02', 'in', 30000, null, self::SERVICES),
			self::event('journal:3', '2026-04-03', 'in', 20000, null, self::SERVICES),
			self::event('journal:4', '2026-04-04', 'in', 99900, null, self::CAPITAL),
			self::event('journal:5', '2026-04-05', 'out', 12000, null, self::INTERNAL),
			self::event('journal:6', '2026-04-06', 'out', 7000, null, self::COSTS),
			self::event('journal:7', '2026-04-07', 'out', 1000, null, self::UNCLASSIFIED_EXPENSE),
			self::event('journal:8', '2026-04-08', 'in', 1000, null, null),
			self::event('journal:9', '2026-04-09', 'in', 5000, null, self::OTHER_INCOME, true),
			self::event('journal:10', '2026-04-10', 'in', 500, null, self::INTERNAL),
		], [], [], [
			'event:journal:3' => ['customerContactId' => self::CUSTOMER, 'discountPercent' => '10'],
			'event:journal:6' => ['customerContactId' => self::CUSTOMER],
		]);
		self::assertSame(self::sorted([
			'journal:1' => 'general_income',
			'journal:2' => 'general_income',
			'journal:3' => 'receipt',
			'journal:4' => 'excluded:capital',
			'journal:5' => 'internal_expense',
			'journal:6' => 'customer_cost',
			'journal:7' => 'excluded:not_classified',
			'journal:8' => 'excluded:uncategorized',
			'journal:9' => 'excluded:reversed',
			'journal:10' => 'internal_expense',
		]), self::kinds($result));
		// 120.00 paid, 5.00 refunded on an expense category.
		self::assertDecimal('115', $result['internalExpenses']);
		self::assertSame([(string)self::CUSTOMER], array_map('strval', array_keys($result['customerCosts'])));
		self::assertDecimal('70', $result['customerCosts'][(string)self::CUSTOMER]);
		$receipt = array_values(array_filter($result['receipts'], static fn (array $r): bool => $r['key'] === 'journal:3'))[0];
		self::assertSame(['key' => 'journal:3', 'customer' => (string)self::CUSTOMER, 'amount' => '200.00',
			'gross' => '200.00', 'fixedDiscountPercent' => '10', 'general' => false, 'taxTotal' => '0'], $receipt);
	}

	public function testCustomerCostWithoutCustomerBlocks(): void {
		$result = self::classify([self::event('journal:6', '2026-04-06', 'out', 7000, null, self::COSTS)]);
		self::assertSame([['code' => 'customer_cost_without_customer', 'reference' => 'journal:6']], $result['blockers']);
	}

	public function testCustomFieldAdjustmentsCountWithTheirSourceInTheLines(): void {
		// Invoice 1 due in March counts in April by its custom field competence, with its fixed discount;
		// the April journal 6 (a customer cost) moves to May by its custom field; journal 7 names its customer.
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-03-20', 50000, 0, 'paid');
		$result = self::classify([
			self::event('journal:6', '2026-04-06', 'out', 7000, null, self::COSTS),
			self::event('journal:7', '2026-04-07', 'out', 3000, null, self::COSTS),
		], [], [$doc], [
			'document:1' => ['competence' => self::MONTH, 'discountPercent' => '10',
				'sources' => ['competence' => 'custom_field', 'discountPercent' => 'custom_field']],
			'event:journal:6' => ['competence' => '2026-05', 'sources' => ['competence' => 'custom_field']],
			'event:journal:7' => ['customerContactId' => self::CUSTOMER, 'sources' => ['customerContactId' => 'custom_field']],
		]);
		self::assertSame([], $result['blockers']);
		self::assertSame(['document-paid:1' => 'receipt', 'journal:7' => 'customer_cost'], self::kinds($result));
		self::assertSame('10', $result['receipts'][0]['fixedDiscountPercent']);
		$lines = array_column($result['lines'], null, 'key');
		self::assertSame([
			['entity' => 'document:1', 'field' => 'competence', 'source' => 'custom_field', 'value' => self::MONTH],
			['entity' => 'document:1', 'field' => 'discountPercent', 'source' => 'custom_field', 'value' => '10'],
		], $lines['document-paid:1']['adjustments']);
		self::assertSame([['entity' => 'event:journal:7', 'field' => 'customerContactId', 'source' => 'custom_field',
			'value' => self::CUSTOMER]], $lines['journal:7']['adjustments']);
		// Without an override the line keeps its shape.
		$plain = self::classify([self::event('journal:8', '2026-04-08', 'out', 100, null, self::INTERNAL)]);
		self::assertArrayNotHasKey('adjustments', $plain['lines'][0]);
	}

	public function testPaidInvoiceWithCustomFieldCompetenceCountsInThatMonth(): void {
		// Invoice 1 due in March, paid in June; its custom field competence is April: the payment
		// inherits it (legacy: a document's payments count by the document's values).
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-03-20', 50000, 0, 'paid', 50000);
		$payment = self::event('alloc:1', '2026-06-02', 'in', 50000, 1);
		$document = ['entity' => 'invoice:1'] + LegacyFields::defaults('invoice:1', ['transaction_of_month' => self::MONTH,
			'discount_percentage' => '10']);
		$overrides = LegacyFields::merge([], ['document:1' => $document], [], ['event:alloc:1' => $document]);
		$result = self::classify([$payment], [1 => $doc], [$doc], $overrides);
		self::assertSame([], $result['blockers']);
		self::assertSame(['document:1' => 'receipt'], self::kinds($result));
		self::assertSame('10', $result['receipts'][0]['fixedDiscountPercent']);
		self::assertSame([
			['entity' => 'document:1', 'field' => 'competence', 'source' => 'custom_field', 'value' => self::MONTH],
			['entity' => 'document:1', 'field' => 'discountPercent', 'source' => 'custom_field', 'value' => '10'],
			['entity' => 'event:alloc:1', 'field' => 'competence', 'source' => 'document_custom_field', 'value' => self::MONTH],
			['entity' => 'event:alloc:1', 'field' => 'discountPercent', 'source' => 'document_custom_field', 'value' => '10'],
		], $result['lines'][0]['adjustments']);
		// Without any document competence the June payment is not April money.
		self::assertSame([], self::kinds(self::classify([$payment], [1 => $doc], [$doc], [])));
		// Without the value inherited by the event, the document's own competence still carries its payment.
		self::assertSame(['document:1' => 'receipt'], self::kinds(self::classify([$payment], [1 => $doc], [$doc],
			LegacyFields::merge([], ['document:1' => $document], []))));
		// The payment journal's own competence wins over the document's.
		$journal = ['entity' => 'journal:1'] + LegacyFields::defaults('journal:1', ['transaction_of_month' => '2026-06']);
		self::assertSame([], self::kinds(self::classify([$payment], [1 => $doc], [$doc],
			LegacyFields::merge([], ['document:1' => $document, 'event:alloc:1' => $journal], [], ['event:alloc:1' => $document]))));
		// An explicit override of the payment wins over both.
		$explicit = ['event:alloc:1' => ['competence' => self::MONTH, 'discountPercent' => null, 'treatment' => null,
			'customerContactId' => null]];
		$result = self::classify([$payment], [1 => $doc], [$doc],
			LegacyFields::merge($explicit, ['document:1' => $document, 'event:alloc:1' => $journal], [], ['event:alloc:1' => $document]));
		self::assertSame(['document:1' => 'receipt'], self::kinds($result));
		// An invalid document field inherited by its payment blocks once.
		$bad = ['entity' => 'invoice:1'] + LegacyFields::defaults('invoice:1', ['transaction_of_month' => '2026-13']);
		$result = self::classify([self::event('alloc:1', '2026-04-02', 'in', 50000, 1)], [1 => $doc], [$doc],
			LegacyFields::merge([], ['document:1' => $bad], [], ['event:alloc:1' => $bad]));
		self::assertSame([['code' => 'invalid_custom_field_value', 'reference' => 'invoice:1|transaction_of_month']],
			$result['blockers']);
	}

	public function testDocumentCompetenceMovesItsPayments(): void {
		// Invoice 1 due in March, paid in June: the document's explicit competence April moves its payment
		// (legacy: editing a document's month moved its payments).
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-03-20', 50000, 0, 'paid', 50000);
		$payment = self::event('alloc:1', '2026-06-02', 'in', 50000, 1);
		$document = ['document:1' => ['competence' => self::MONTH]];
		$result = self::classify([$payment], [1 => $doc], [$doc], $document);
		self::assertSame([], $result['blockers']);
		self::assertSame(['document:1' => 'receipt'], self::kinds($result));
		self::assertSame(['alloc:1'], $result['lines'][0]['eventKeys']);
		self::assertSame('500.00', $result['receipts'][0]['amount']);
		// Not June's money any more.
		$full = ['document:1' => ['competence' => self::MONTH, 'discountPercent' => null, 'treatment' => null,
			'customerContactId' => null]];
		self::assertSame([], (new InputClassifier())->classify('2026-06', [$payment], [1 => $doc], [$doc],
			self::categories(), self::roots(), $full, [])['lines']);
		// The payment's own competence (explicit or its journal's custom field) wins over the document's.
		self::assertSame([], self::kinds(self::classify([$payment], [1 => $doc], [$doc],
			$document + ['event:alloc:1' => ['competence' => '2026-06']])));
		// A bill's payment follows its document too.
		$bill = self::document(2, 'bill', self::INTERNAL, '2026-03-20', 7000, 0, 'paid', 7000, 0, 900);
		$result = self::classify([self::event('alloc:2', '2026-05-30', 'out', 7000, 2)], [2 => $bill], [$bill],
			['document:2' => ['competence' => self::MONTH]]);
		self::assertSame(['document:2' => 'internal_expense'], self::kinds($result));
		self::assertDecimal('70', $result['internalExpenses']);
	}

	public function testDocumentPaymentTakesItsDocumentsDiscountAndCustomer(): void {
		// Invoice 1 has the custom field discount 10; its payment's journal names another discount and
		// customer, which a document's money never uses: the memory lists only what applies.
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-04-20', 50000, 0, 'paid', 50000);
		$document = ['entity' => 'invoice:1'] + LegacyFields::defaults('invoice:1', ['discount_percentage' => '10']);
		$journal = ['entity' => 'journal:1'] + LegacyFields::defaults('journal:1', ['discount_percentage' => '5',
			'customer_cnpj' => '11.222.333/0001-81']);
		$overrides = LegacyFields::merge([], ['document:1' => $document, 'event:alloc:1' => $journal],
			['11222333000181' => [301]], ['event:alloc:1' => $document]);
		self::assertSame([301, '5'], [$overrides['event:alloc:1']['customerContactId'],
			$overrides['event:alloc:1']['discountPercent']]);
		$result = self::classify([self::event('alloc:1', '2026-04-02', 'in', 50000, 1)], [1 => $doc], [$doc], $overrides);
		self::assertSame([], $result['blockers']);
		self::assertSame(['key' => 'document:1', 'customer' => (string)self::CUSTOMER, 'amount' => '500.00',
			'gross' => '500.00000000000000000000', 'fixedDiscountPercent' => '10', 'general' => false,
			'taxTotal' => '0.00000000000000000000'], $result['receipts'][0]);
		self::assertSame([['entity' => 'document:1', 'field' => 'discountPercent', 'source' => 'custom_field',
			'value' => '10']], $result['lines'][0]['adjustments']);
		// An explicit discount on the payment is not applied either; its explicit competence is.
		$explicit = ['event:alloc:1' => ['competence' => self::MONTH, 'discountPercent' => '7', 'treatment' => null,
			'customerContactId' => 301]];
		$result = self::classify([self::event('alloc:1', '2026-05-02', 'in', 50000, 1)], [1 => $doc], [$doc],
			LegacyFields::merge($explicit, ['document:1' => $document], [], ['event:alloc:1' => $document]));
		self::assertSame(['10', (string)self::CUSTOMER], [$result['receipts'][0]['fixedDiscountPercent'],
			$result['receipts'][0]['customer']]);
		self::assertSame([
			['entity' => 'document:1', 'field' => 'discountPercent', 'source' => 'custom_field', 'value' => '10'],
			['entity' => 'event:alloc:1', 'field' => 'competence', 'source' => 'override', 'value' => self::MONTH],
		], $result['lines'][0]['adjustments']);
	}

	public function testUnreadableAdjustmentsBlockOnlyWhereTheyMatter(): void {
		$unknown = ['code' => 'customer_cnpj_unknown', 'reference' => 'journal:6|customer_cnpj'];
		$overrides = [
			// A customer cost whose customer tax id is unknown: that blocker, not the generic one.
			'event:journal:6' => ['customerIssue' => $unknown],
			// An internal expense does not need a customer: no blocker.
			'event:journal:7' => ['customerIssue' => ['code' => 'customer_cnpj_unknown', 'reference' => 'journal:7|customer_cnpj']],
			// An unknown treatment blocks the month the entry is read for, not other months.
			'event:journal:8' => ['issues' => [['code' => 'unknown_production_treatment', 'reference' => 'journal:8']]],
			'event:journal:9' => ['issues' => [['code' => 'unknown_production_treatment', 'reference' => 'journal:9']]],
			// A production income journal naming an unknown customer never becomes general income.
			'event:journal:10' => ['customerIssue' => ['code' => 'customer_sector_unresolved', 'reference' => 'journal:10|sector']],
			// An invoice naming an unknown customer never falls back to the document contact.
			'document:1' => ['customerIssue' => ['code' => 'customer_cnpj_ambiguous', 'reference' => 'invoice:1|customer_cnpj']],
		];
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-04-20', 1000, 0, 'paid');
		$result = self::classify([
			self::event('journal:6', '2026-04-06', 'out', 7000, null, self::COSTS),
			self::event('journal:7', '2026-04-07', 'out', 3000, null, self::INTERNAL),
			self::event('journal:8', '2026-04-08', 'out', 100, null, self::INTERNAL),
			self::event('journal:9', '2026-05-08', 'out', 100, null, self::INTERNAL),
			self::event('journal:10', '2026-04-10', 'in', 500, null, self::SERVICES),
		], [], [$doc], $overrides);
		self::assertEqualsCanonicalizing([
			$unknown,
			['code' => 'customer_sector_unresolved', 'reference' => 'journal:10|sector'],
			['code' => 'customer_cnpj_ambiguous', 'reference' => 'invoice:1|customer_cnpj'],
			['code' => 'unknown_production_treatment', 'reference' => 'journal:8'],
		], $result['blockers']);
	}

	public function testDocumentsByTheirOwnCompetence(): void {
		$due = [
			// Imported paid invoice without any payment row: counted at face value.
			self::document(2, 'invoice', self::SERVICES, '2026-04-10', 50000, 0, 'paid'),
			// Unpaid invoice: not counted unless include_pending (an excluded line shows it).
			self::document(3, 'invoice', self::SERVICES, '2026-04-11', 30000, 0),
			self::document(4, 'invoice', self::SERVICES, '2026-04-12', 20000, 0, 'partially_paid', 5000),
			// Unpaid internal bill: counted (legacy counts bills without payments by competence).
			self::document(5, 'bill', self::INTERNAL, '2026-04-13', 8000, 0, 'issued', 0, 0, 900),
			// Surplus invoice: face value.
			self::document(6, 'invoice', self::SURPLUS, '2026-04-14', 4000, 0),
			// Due in May: not this month.
			self::document(7, 'invoice', self::SERVICES, '2026-05-01', 1000, 0, 'paid'),
		];
		$result = self::classify([self::event('alloc:9', '2026-04-20', 'in', 5000, 4)], [4 => $due[2]], $due,
			['document:4' => ['treatment' => 'include_pending']]);
		self::assertSame(self::sorted([
			'document:4' => 'receipt',
			'document-due:5' => 'internal_expense',
			'surplus:6' => 'surplus',
			'document-paid:2' => 'receipt',
			'document-pending:4' => 'receipt',
			'document-unpaid:3' => 'excluded:unpaid',
		]), self::kinds($result));
		self::assertDecimal('40', $result['surplus']);
		self::assertDecimal('80', $result['internalExpenses']);
		$amounts = array_column($result['receipts'], 'amount', 'key');
		self::assertSame(['document:4' => '50.00', 'document-paid:2' => '500.00', 'document-pending:4' => '150.00'], $amounts);
	}

	public function testIgnoreAndArchived(): void {
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-04-30', 10000, 0, 'paid', 10000);
		$archived = self::document(2, 'invoice', self::SERVICES, '2026-04-30', 10000, 0, 'archived', 10000);
		$result = self::classify([
			self::event('alloc:1', '2026-04-05', 'in', 10000, 1),
			self::event('alloc:2', '2026-04-06', 'in', 10000, 2),
			self::event('journal:3', '2026-04-07', 'in', 10000, null, self::OTHER_INCOME),
		], [1 => $doc, 2 => $archived], [], ['document:1' => ['treatment' => 'ignore'], 'event:journal:3' => ['treatment' => 'ignore']]);
		self::assertSame(self::sorted(['alloc:1' => 'excluded:ignored', 'alloc:2' => 'excluded:archived',
			'journal:3' => 'excluded:ignored']), self::kinds($result));
		self::assertSame([], $result['receipts']);
	}

	public function testAppropriationNeverDistributesTwice(): void {
		// Invoice 1 (total 1000.00) was appropriated 600.00 as pending in an approved earlier run.
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-03-31', 100000, 0, 'paid', 100000);
		$result = self::classify([self::event('alloc:1', '2026-04-05', 'in', 100000, 1)], [1 => $doc], [], [],
			['document:1' => 60000]);
		self::assertSame('400.00', $result['receipts'][0]['amount']);
		$done = self::classify([self::event('alloc:1', '2026-04-05', 'in', 100000, 1)], [1 => $doc], [], [],
			['document:1' => 100000]);
		self::assertSame([], $done['receipts']);
		self::assertSame(['document:1' => 'excluded:already_appropriated'], self::kinds($done));
		// Other runs distributed more than the face (imported appropriations, a reduced total): nothing
		// more is distributed and the month is not blocked forever; a warning names the identity.
		$over = self::classify([self::event('alloc:1', '2026-04-05', 'in', 100000, 1)], [1 => $doc], [], [],
			['document:1' => 100001]);
		self::assertSame([], $over['blockers']);
		self::assertSame([], $over['receipts']);
		self::assertSame(['document:1' => 'excluded:already_appropriated'], self::kinds($over));
		self::assertSame([['code' => 'over_appropriated_prior', 'reference' => 'document:1']], $over['warnings']);
		self::assertSame([], $done['warnings']);
	}

	public function testOverrideOfAnEntryOutsideTheWindowBlocks(): void {
		$result = self::classify([], [], [], ['event:journal:77' => ['competence' => self::MONTH],
			'document:5' => ['competence' => '2026-06']]);
		self::assertSame([['code' => 'override_outside_window', 'reference' => 'event:journal:77']], $result['blockers']);
	}

	public function testUnknownDocumentBlocks(): void {
		$result = self::classify([self::event('alloc:1', '2026-04-05', 'in', 100, 42)]);
		self::assertSame([['code' => 'document_not_found', 'reference' => '42']], $result['blockers']);
	}

	/** @return array<string, mixed> an imported source payment whose cash journal was never posted */
	private static function historical(string $key, string $day, string $direction, int $minor, int $document): array {
		return ['journalId' => null, 'source' => 'historical_payment'] + self::event($key, $day, $direction, $minor, $document);
	}

	public function testHistoricalPaymentWithoutJournalPairsWithTheClosestUnlinkedJournal(): void {
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-04-30', 10000, 0, 'paid', 0, 10000);
		$events = [
			self::historical('hist:5', '2026-04-10', 'in', 10000, 1),
			// Same amount and direction: journal:8 is closer (1 day) than journal:7 (2 days).
			self::event('journal:7', '2026-04-12', 'in', 10000, null, self::OTHER_INCOME),
			self::event('journal:8', '2026-04-11', 'in', 10000, null, self::OTHER_INCOME),
			// Other amount, other direction, too far: never paired.
			self::event('journal:9', '2026-04-10', 'in', 9999, null, self::OTHER_INCOME),
			self::event('journal:10', '2026-04-10', 'out', 10000, null, self::INTERNAL),
			self::event('journal:11', '2026-04-14', 'in', 10000, null, self::OTHER_INCOME),
		];
		$result = self::classify($events, [1 => $doc]);
		self::assertSame([['code' => 'possible_duplicate_cash', 'reference' => 'hist:5|journal:8']], $result['blockers']);
		// Deterministic: the same pairing whatever the order of the events.
		self::assertSame($result['blockers'], self::classify(array_reverse($events), [1 => $doc])['blockers']);

		// The manager ignores the bank side: resolved, and journal:7 is not paired instead.
		$resolved = self::classify($events, [1 => $doc], [], ['event:journal:8' => ['treatment' => 'ignore']]);
		self::assertSame([], $resolved['blockers']);
		self::assertSame('excluded:ignored', self::kinds($resolved)['journal:8']);
		// Or the document side.
		$resolved = self::classify($events, [1 => $doc], [], ['event:hist:5' => ['treatment' => 'ignore']]);
		self::assertSame([], $resolved['blockers']);
		self::assertSame('excluded:ignored', self::kinds($resolved)['hist:5']);
	}

	public function testDistinctAcknowledgesThePairingWithoutChangingTheCounting(): void {
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-04-30', 10000, 0, 'paid', 0, 10000);
		$events = [
			self::historical('hist:5', '2026-04-10', 'in', 10000, 1),
			self::event('journal:7', '2026-04-12', 'in', 10000, null, self::OTHER_INCOME),
			self::event('journal:8', '2026-04-11', 'in', 10000, null, self::OTHER_INCOME),
		];
		$blocked = self::classify($events, [1 => $doc]);
		self::assertSame([['code' => 'possible_duplicate_cash', 'reference' => 'hist:5|journal:8']], $blocked['blockers']);
		self::assertSame([], $blocked['warnings']);
		foreach (['event:journal:8', 'event:hist:5', 'document:1'] as $side) {
			$distinct = self::classify($events, [1 => $doc], [], [$side => ['treatment' => 'distinct']]);
			// Only the pairing is suppressed (journal:7 is not paired instead); every line counts as before.
			self::assertSame([], $distinct['blockers'], $side);
			self::assertSame([['code' => 'duplicate_cash_acknowledged', 'reference' => 'hist:5|journal:8']],
				$distinct['warnings'], $side);
			self::assertSame($blocked['lines'], $distinct['lines'], $side);
			self::assertSame($blocked['receipts'], $distinct['receipts'], $side);
		}
		// Imported paid document without payment rows, acknowledged on the document side.
		$paid = self::document(2, 'invoice', self::SERVICES, '2026-04-10', 50000, 0, 'paid');
		$journal = self::event('journal:9', '2026-04-13', 'in', 50000, null, self::OTHER_INCOME);
		$distinct = self::classify([$journal], [], [$paid], ['document:2' => ['treatment' => 'distinct']]);
		self::assertSame([], $distinct['blockers']);
		self::assertSame([['code' => 'duplicate_cash_acknowledged', 'reference' => 'document:2|journal:9']], $distinct['warnings']);
		self::assertSame(['document-paid:2' => 'receipt', 'journal:9' => 'general_income'], self::kinds($distinct));
	}

	public function testOnlyJournalsThatWouldCountArePaired(): void {
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-04-30', 10000, 0, 'paid', 0, 10000);
		$bill = self::document(2, 'bill', self::INTERNAL, '2026-04-30', 7000, 0, 'paid', 0, 7000, 900);
		$events = [
			self::historical('hist:5', '2026-04-10', 'in', 10000, 1),
			self::historical('hist:6', '2026-04-10', 'out', 7000, 2),
			// Same amount and direction, but none of them would count: never paired.
			self::event('journal:7', '2026-04-10', 'in', 10000, null, self::CAPITAL),
			self::event('journal:8', '2026-04-10', 'in', 10000, null, null),
			self::event('journal:9', '2026-04-10', 'out', 7000, null, self::UNCLASSIFIED_EXPENSE),
			self::event('journal:10', '2026-04-10', 'out', 7000, null, self::OTHER_INCOME),
			['categoryId' => 99] + self::event('journal:11', '2026-04-10', 'in', 10000),
		];
		$result = self::classify($events, [1 => $doc, 2 => $bill]);
		self::assertSame([['code' => 'category_not_found', 'reference' => '99']], $result['blockers']);
		self::assertSame([], $result['warnings']);
		// An expense-role journal is still paired with the bill payment.
		$events[] = self::event('journal:12', '2026-04-11', 'out', 7000, null, self::INTERNAL);
		self::assertSame([['code' => 'possible_duplicate_cash', 'reference' => 'hist:6|journal:12'],
			['code' => 'category_not_found', 'reference' => '99']], self::classify($events, [1 => $doc, 2 => $bill])['blockers']);
	}

	public function testPairAcrossTheMonthBoundaryBlocksTheMonthItTouches(): void {
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-03-31', 10000, 0, 'paid', 0, 10000);
		// The payment counts in March, its unlinked bank journal in April.
		$result = self::classify([
			self::historical('hist:5', '2026-03-30', 'in', 10000, 1),
			self::event('journal:7', '2026-04-01', 'in', 10000, null, self::OTHER_INCOME),
		], [1 => $doc]);
		self::assertSame([['code' => 'possible_duplicate_cash', 'reference' => 'hist:5|journal:7']], $result['blockers']);
		// A posted cash journal (journalId set) is not the overlap.
		$posted = self::classify([
			self::event('hist:5', '2026-04-02', 'in', 10000, 1),
			self::event('journal:7', '2026-04-01', 'in', 10000, null, self::OTHER_INCOME),
		], [1 => $doc]);
		self::assertSame([], $posted['blockers']);
	}

	public function testPaidWithoutPaymentRowsPairsWithAnUnlinkedJournal(): void {
		// Imported invoice 'paid' with paidMinor 0 and no payment rows: counted at face in its due month.
		$doc = self::document(2, 'invoice', self::SERVICES, '2026-04-10', 50000, 0, 'paid');
		$journal = self::event('journal:9', '2026-04-13', 'in', 50000, null, self::OTHER_INCOME);
		$result = self::classify([$journal], [], [$doc]);
		self::assertSame([['code' => 'possible_duplicate_cash', 'reference' => 'document:2|journal:9']], $result['blockers']);
		$resolved = self::classify([$journal], [], [$doc], ['document:2' => ['treatment' => 'ignore']]);
		self::assertSame([], $resolved['blockers']);
		self::assertSame(['document-due:2' => 'excluded:ignored', 'journal:9' => 'general_income'], self::kinds($resolved));
	}

	public function testDraftsCancelledAndUnpaidAreExcludedLines(): void {
		$due = [
			self::document(3, 'invoice', self::SERVICES, '2026-04-11', 30000, 0, 'draft'),
			self::document(4, 'invoice', self::SERVICES, '2026-04-12', 20000, 0, 'cancelled'),
			self::document(5, 'bill', self::INTERNAL, '2026-04-13', 8000, 0, 'draft'),
			self::document(6, 'invoice', self::SERVICES, '2026-04-14', 20000, 0, 'partially_paid', 5000),
			// Not classified by any role: not part of the memory.
			self::document(7, 'invoice', self::OTHER_INCOME, '2026-04-15', 1000, 0, 'draft'),
		];
		$result = self::classify([], [], $due);
		self::assertSame([], $result['blockers']);
		self::assertSame(self::sorted([
			'document-due:3' => 'excluded:draft',
			'document-due:4' => 'excluded:cancelled',
			'document-due:5' => 'excluded:draft',
			'document-unpaid:6' => 'excluded:unpaid',
		]), self::kinds($result));
		self::assertSame(15000, array_column($result['lines'], 'amountCents', 'key')['document-unpaid:6']);
		self::assertSame([], $result['receipts']);
	}

	public function testDraftWithIncludePendingCountsLikeAnIssuedUnpaidInvoice(): void {
		$pending = ['treatment' => 'include_pending'];
		// Same face value rules: a draft and an issued invoice with the same values give the same receipt.
		$draft = self::classify([], [], [self::document(3, 'invoice', self::SERVICES, '2026-04-11', 30000, 3000, 'draft')],
			['document:3' => $pending]);
		$issued = self::classify([], [], [self::document(3, 'invoice', self::SERVICES, '2026-04-11', 30000, 3000)],
			['document:3' => $pending]);
		self::assertSame([], $draft['blockers']);
		self::assertSame(['document-pending:3' => 'receipt'], self::kinds($draft));
		self::assertSame($issued['receipts'], $draft['receipts']);
		self::assertSame($issued['lines'], $draft['lines']);
		self::assertSame(['document-pending:3' => '270.00'], array_column($draft['receipts'], 'amount', 'key'));

		$due = [
			// Same competence rules: due in May, counted only when its competence is moved to April.
			self::document(4, 'invoice', self::SERVICES, '2026-05-11', 10000, 0, 'draft'),
			self::document(5, 'invoice', self::SERVICES, '2026-05-12', 20000, 0, 'draft'),
			// Without the treatment, cancelled, a bill or a surplus invoice: never counted.
			self::document(6, 'invoice', self::SERVICES, '2026-04-13', 7000, 0, 'draft'),
			self::document(7, 'invoice', self::SERVICES, '2026-04-14', 8000, 0, 'cancelled'),
			self::document(8, 'bill', self::INTERNAL, '2026-04-15', 9000, 0, 'draft'),
			self::document(9, 'invoice', self::SURPLUS, '2026-04-16', 6000, 0, 'draft'),
			// Capital or not classified by any role: not part of the memory.
			self::document(10, 'invoice', self::CAPITAL, '2026-04-17', 5000, 0, 'draft'),
			self::document(11, 'invoice', self::OTHER_INCOME, '2026-04-18', 4000, 0, 'draft'),
		];
		$result = self::classify([], [], $due, [
			'document:4' => $pending,
			'document:5' => $pending + ['competence' => self::MONTH],
			'document:7' => $pending, 'document:8' => $pending, 'document:9' => $pending,
			'document:10' => $pending, 'document:11' => $pending,
		]);
		self::assertSame([], $result['blockers']);
		self::assertSame(self::sorted([
			'document-pending:5' => 'receipt',
			'document-due:6' => 'excluded:draft',
			'document-due:7' => 'excluded:cancelled',
			'document-due:8' => 'excluded:draft',
			'document-due:9' => 'excluded:draft',
		]), self::kinds($result));
		self::assertSame(['document-pending:5' => '200.00'], array_column($result['receipts'], 'amount', 'key'));
		// An ignored draft stays a draft (never counted).
		$ignored = self::classify([], [], [self::document(12, 'invoice', self::SERVICES, '2026-04-11', 1000, 0, 'draft')],
			['document:12' => ['treatment' => 'ignore']]);
		self::assertSame(['document-due:12' => 'excluded:draft'], self::kinds($ignored));
	}

	public function testIncludePendingRemainderExcludesPaymentsOfOtherMonths(): void {
		// Total 1000.00: 300.00 paid in March, 200.00 in April, 500.00 still open.
		$doc = self::document(1, 'invoice', self::SERVICES, '2026-04-20', 100000, 0, 'partially_paid', 50000);
		$result = self::classify([
			self::event('alloc:1', '2026-03-15', 'in', 30000, 1),
			self::event('alloc:2', '2026-04-15', 'in', 20000, 1),
		], [1 => $doc], [$doc], ['document:1' => ['treatment' => 'include_pending']]);
		self::assertSame(['document:1' => '200.00', 'document-pending:1' => '500.00'],
			array_column($result['receipts'], 'amount', 'key'));
		// The face value travels with the line for the appropriation check at approval.
		self::assertSame([100000, 100000], array_column($result['lines'], 'faceCents'));
	}
}
