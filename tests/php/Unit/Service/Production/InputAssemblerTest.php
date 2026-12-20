<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\Production;

use DateTime;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Service\CustomerMappingService;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\Kimai\KimaiClient;
use OCA\LibreFinanceCooperativeProduction\Service\KimaiSettingsService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\InputAssembler;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\RevenueDistributionModel;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\ValuedEntriesModel;
use OCA\LibreFinanceCooperativeProduction\Service\Production\OverrideService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProductionEntryService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCA\LibreFinanceCooperativeProduction\Service\SectorContactService;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Production\InputClassifierTest as C;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClientService;
use OCP\Security\ICredentialsManager;

/**
 * Assembly of one worked competence from a fake LibreFinance read API:
 * revenue filter, foreign-currency and precision blockers, tax-year warning.
 * Synthetic workspace, members and money only.
 */
final class InputAssemblerTest extends DatabaseTestCase {
	private const SPACE = 7;
	private const H = 3600;
	private const NO_INCOME_CUSTOMER = 301;

	/** @var list<array<string, mixed>> */
	private array $events = [];
	/** @var list<array<string, mixed>> documents of the core */
	private array $documents = [];
	/** @var array<string, mixed> page fields of cashEvents */
	private array $page = [];
	/** @var array<string, array<int, array<string, mixed>>> core custom field values by entity kind and id */
	private array $customFields = [];
	/** @var list<array<string, mixed>> contacts known by tax id */
	private array $taxContacts = [];
	/** @var list<array{string, list<int>}> customFieldValues reads (kind, ids) */
	private array $customFieldReads = [];
	private ?OverrideService $overrideService = null;

	protected function setUp(): void {
		$this->tables = [
			'lfcp_settings' => [['space_id' => self::SPACE, 'reference_percent' => '25', 'cap_multiplier' => '2',
				'hours_per_day' => 8, 'frra_divisor' => 12, 'allowance_percent' => '20',
				'internal_contact_ids' => '[]', 'production_category_ids' => json_encode([C::INCOME_ROOT]),
				'payment_day' => null, 'customer_cost_category_ids' => '[]', 'internal_expense_category_ids' => '[]',
				'surplus_category_ids' => '[]', 'capital_category_ids' => '[]',
				'updated_by' => 'synthetic-manager', 'updated_at' => 1767225600]],
			'lfcp_members' => [['id' => 1, 'space_id' => self::SPACE, 'contact_id' => 500, 'tax_id' => '12345678909',
				'created_by' => 'synthetic-manager', 'created_at' => 1767225600]],
			'lfcp_member_versions' => [['id' => 1, 'space_id' => self::SPACE, 'member_id' => 1, 'effective_from' => '2026-01',
				'dependents' => 0, 'weight' => '1', 'contracted_hours' => 160, 'active_from' => '2026-01',
				'active_through' => null, 'capital_deduction_minor' => 0, 'created_by' => 'synthetic-manager',
				'created_at' => 1767225600]],
			'lfcp_overrides' => [],
		];
		foreach (['2026-03', '2026-11'] as $i => $competence) {
			$this->tables['lfcp_work_hours'][] = ['id' => 2 * $i + 1, 'space_id' => self::SPACE, 'competence' => $competence,
				'member_id' => 1, 'contact_id' => C::CUSTOMER, 'seconds' => 100 * self::H, 'entry_count' => 1,
				'source' => 'csv', 'batch_id' => 1];
			$this->tables['lfcp_work_hours'][] = ['id' => 2 * $i + 2, 'space_id' => self::SPACE, 'competence' => $competence,
				'member_id' => 1, 'contact_id' => self::NO_INCOME_CUSTOMER, 'seconds' => 10 * self::H, 'entry_count' => 1,
				'source' => 'csv', 'batch_id' => 1];
		}
		// Customer income in April and in December, through standalone journals named to the customer.
		$this->events = [
			C::event('journal:1', '2026-04-10', 'in', 1000000, null, C::SERVICES),
			C::event('journal:2', '2026-12-10', 'in', 1000000, null, C::SERVICES),
		];
		foreach ([1, 2] as $journal) {
			$this->override('journal:' . $journal, null, null, C::CUSTOMER);
		}
		$this->page = ['currency' => 'BRL', 'currencyPrecision' => 2, 'skippedForeignCurrency' => 0,
			'skippedForeignCurrencyKeys' => []];
	}

	private function override(string $key, ?string $competence, ?string $treatment, ?int $customer = null,
		string $kind = 'event'): void {
		$this->tables['lfcp_overrides'][] = ['id' => count($this->tables['lfcp_overrides']) + 1, 'space_id' => self::SPACE,
			'entity_kind' => $kind, 'entity_key' => $key, 'competence' => $competence, 'discount_percent' => null,
			'treatment' => $treatment, 'customer_contact_id' => $customer, 'updated_by' => 'synthetic-manager',
			'updated_at' => 1767225600];
	}

	/** @return array<string, mixed> */
	private function assemble(string $competence): array {
		$db = $this->db();
		$finance = $this->createStub(FinanceApi::class);
		$finance->method('categoryTree')->willReturnCallback(static function (): array {
			$categories = [];
			foreach (C::categories() as $id => $c) {
				$categories[] = ['id' => $id, 'kind' => $c['kind'], 'parentId' => $c['parentId']];
			}
			return ['categories' => $categories, 'nextAfterId' => null];
		});
		$finance->method('cashEvents')->willReturnCallback(fn (int $space, string $module, string $from, string $through): array =>
			$this->page + ['from' => $from, 'through' => $through, 'currencyMetadataVersion' => 1, 'nextCursor' => null,
				'events' => array_values(array_filter($this->events,
					static fn (array $e): bool => $e['bookedOn'] >= $from && $e['bookedOn'] <= $through))]);
		$finance->method('documents')->willReturnCallback(fn (int $space, string $module, array $ids = [], ?string $kind = null,
			?string $dueFrom = null, ?string $dueThrough = null): array => ['currency' => 'BRL', 'currencyPrecision' => 2,
				'currencyMetadataVersion' => 1, 'nextAfterId' => null, 'documents' => array_values(array_filter($this->documents,
					static fn (array $d): bool => $ids !== [] ? in_array($d['id'], $ids, true)
						: $d['dueOn'] >= (string)$dueFrom && $d['dueOn'] <= (string)$dueThrough))]);
		$finance->method('customFieldValues')->willReturnCallback(function (int $space, string $module, string $kind,
			array $ids, array $keys): array {
			$this->customFieldReads[] = [$kind, $ids];
			return array_intersect_key($this->customFields[$kind] ?? [], array_flip($ids));
		});
		$finance->method('contactsByTaxIds')->willReturnCallback(fn (int $space, string $module, array $taxIds): array =>
			['contacts' => array_values(array_filter($this->taxContacts,
				static fn (array $c): bool => in_array($c['normalizedTaxId'], $taxIds, true)))]);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		$time->method('getDateTime')->willReturn(new DateTime('2026-04-15'));
		$members = new MemberService($db, $finance, $time);
		$settings = new SettingsService($db, $finance, $time);
		$runs = new RunRepository($db);
		$hours = new HoursService($db, $finance, $time, $members, new CustomerMappingService($db, $finance, $time),
			new KimaiSettingsService($db, $this->createStub(ICredentialsManager::class), $time),
			new KimaiClient($this->createStub(IClientService::class)), $settings, $runs);
		$this->overrideService = new OverrideService($db, $finance, $time, $runs);
		return (new InputAssembler($finance, $settings, $members, $hours, $runs,
			ProviderRegistryTest::registry(new RevenueDistributionModel($finance, $settings, $this->overrideService, $members,
				$hours, $runs, new SectorContactService($db, $finance, $time, new RunRepository($db))),
				new ValuedEntriesModel(new ProductionEntryService($db, $finance, $time, $settings, $runs)))))
			->assemble(self::SPACE, $competence);
	}

	/** @param array<string, mixed> $assembled @return list<string> */
	private static function codes(array $assembled, string $what = 'blockers'): array {
		return array_map(static fn (array $b): string => $b['code'] . ':' . $b['reference'], $assembled[$what]);
	}

	public function testRevenueFilterCountsOnlyCustomersWithIncome(): void {
		$assembled = $this->assemble('2026-03');
		self::assertSame([], $assembled['blockers']);
		self::assertSame('2026-04', $assembled['revenueCompetence']);
		self::assertSame([['member' => 1, 'customer' => C::CUSTOMER]], array_map(static fn (array $w): array =>
			['member' => (int)$w['member'], 'customer' => (int)$w['customer']], $assembled['provided']->payload->work));
		$work = array_values(array_filter($assembled['lines'], static fn (array $l): bool => str_starts_with($l['key'], 'work:')));
		self::assertSame(['work:300:1' => null, 'work:301:1' => 'no_countable_income'],
			array_column($work, 'reason', 'key'));
		self::assertSame([], $assembled['warnings']);
	}

	public function testForeignCurrencyBlocksUnlessAnOverrideMovesItOut(): void {
		$this->page['skippedForeignCurrency'] = 3;
		$this->page['skippedForeignCurrencyKeys'] = ['hist:7', 'hist:8', 'hist:9'];
		self::assertSame(['foreign_currency_event:hist:7', 'foreign_currency_event:hist:8', 'foreign_currency_event:hist:9'],
			self::codes($this->assemble('2026-03')));
		$this->override('hist:7', null, 'ignore');
		$this->override('hist:8', '2026-06', null);
		// Moved into the revenue month itself: still blocks.
		$this->override('hist:9', '2026-04', null);
		$assembled = $this->assemble('2026-03');
		self::assertContains('foreign_currency_event:hist:9', self::codes($assembled));
		self::assertNotContains('foreign_currency_event:hist:7', self::codes($assembled));
		self::assertNotContains('foreign_currency_event:hist:8', self::codes($assembled));
		self::assertSame(['foreign_currency_event_overridden:hist:7', 'foreign_currency_event_overridden:hist:8'],
			self::codes($assembled, 'warnings'));
		self::assertNull($assembled['provided']->payload);
	}

	public function testMoreSkippedRowsThanKeysBlock(): void {
		$this->page['skippedForeignCurrency'] = 2;
		$this->page['skippedForeignCurrencyKeys'] = ['hist:7'];
		$this->override('hist:7', null, 'ignore');
		self::assertSame(['foreign_currency_event:unlisted'], self::codes($this->assemble('2026-03')));
	}

	public function testUnknownOrOtherCurrencyPrecisionBlocks(): void {
		foreach ([null, 0, 3] as $precision) {
			$this->page['currencyPrecision'] = $precision;
			$assembled = $this->assemble('2026-03');
			self::assertSame(['unsupported_currency_precision:BRL'], self::codes($assembled), var_export($precision, true));
			self::assertNull($assembled['provided']->payload);
		}
	}

	public function testTaxYearBoundaryWarning(): void {
		// Worked November 2026: the payment (two months later) is in 2027.
		$assembled = $this->assemble('2026-11');
		self::assertSame([], $assembled['blockers']);
		self::assertSame(['tax_year_boundary:2027-01'], self::codes($assembled, 'warnings'));
	}

	public function testCustomFieldsAreDefaultOverridesBelowTheExplicitOnes(): void {
		// Journal 3, booked in May, counts in April by its custom field competence, as a receipt of the
		// customer named by its tax id. Journal 1 has an explicit customer: its unknown tax id never blocks.
		$this->events[] = C::event('journal:3', '2026-05-05', 'in', 500000, null, C::SERVICES);
		$this->customFields['journal'] = [
			3 => ['transaction_of_month' => '2026-04', 'customer_cnpj' => '11.222.333/0001-81'],
			1 => ['customer_cnpj' => '99.888.777/0001-66'],
		];
		$this->taxContacts = [['id' => C::CUSTOMER, 'name' => 'Synthetic', 'kind' => 'customer',
			'taxId' => '11.222.333/0001-81', 'normalizedTaxId' => '11222333000181', 'active' => true]];
		$assembled = $this->assemble('2026-03');
		self::assertSame([], $assembled['blockers']);
		$lines = array_column($assembled['lines'], null, 'key');
		self::assertSame('receipt', $lines['journal:3']['kind']);
		self::assertSame(C::CUSTOMER, $lines['journal:3']['contactId']);
		self::assertSame([
			['entity' => 'event:journal:3', 'field' => 'competence', 'source' => 'custom_field', 'value' => '2026-04'],
			['entity' => 'event:journal:3', 'field' => 'customerContactId', 'source' => 'custom_field', 'value' => C::CUSTOMER],
		], $lines['journal:3']['adjustments']);
		self::assertSame([['entity' => 'event:journal:1', 'field' => 'customerContactId', 'source' => 'override',
			'value' => C::CUSTOMER]], $lines['journal:1']['adjustments']);
		self::assertContains(['journal', [1, 3]], $this->customFieldReads);
		// The approval digest covers the explicit overrides only (compared again at approval).
		$explicit = $this->overrideService->forClassifier(self::SPACE);
		self::assertSame(['event:journal:1', 'event:journal:2'], array_keys($explicit));
		self::assertArrayNotHasKey('sources', $explicit['event:journal:1']);
		self::assertSame(RevenueDistributionModel::digestOf($explicit), $assembled['approvalDigest']);

		// A custom field changed later changes the hash; an unknown customer blocks.
		$hash = $assembled['hash'];
		$this->customFields['journal'][3]['customer_cnpj'] = '99.888.777/0001-66';
		$changed = $this->assemble('2026-03');
		self::assertNotSame($hash, $changed['hash']);
		self::assertSame(['customer_cnpj_unknown:journal:3|customer_cnpj'], self::codes($changed));
		self::assertNull($changed['provided']->payload);
	}

	public function testSectorCustomerResolvesThroughTheSectorContacts(): void {
		// Journal 3 names the legacy customer <tax id>|<sector>: blocked until the sector is mapped.
		$this->events[] = C::event('journal:3', '2026-04-05', 'in', 500000, null, C::SERVICES);
		$this->customFields['journal'] = [3 => ['customer_cnpj' => '11.222.333/0001-81', 'sector' => 'North Office']];
		$this->taxContacts = [['id' => self::NO_INCOME_CUSTOMER, 'name' => 'Synthetic', 'kind' => 'customer',
			'taxId' => '11.222.333/0001-81', 'normalizedTaxId' => '11222333000181', 'active' => true]];
		$blocked = $this->assemble('2026-03');
		self::assertSame(['customer_sector_unresolved:journal:3|sector'], self::codes($blocked));
		self::assertNull($blocked['provided']->payload);

		$this->tables['lfcp_sector_contacts'] = [['id' => 1, 'space_id' => self::SPACE, 'tax_id' => '11222333000181',
			'sector' => 'north office', 'contact_id' => C::CUSTOMER, 'updated_by' => 'synthetic-manager',
			'updated_at' => 1767225600], ['id' => 2, 'space_id' => self::SPACE + 1, 'tax_id' => '11222333000181',
			'sector' => 'north office', 'contact_id' => 999, 'updated_by' => 'synthetic-manager', 'updated_at' => 1767225600]];
		$mapped = $this->assemble('2026-03');
		self::assertSame([], $mapped['blockers']);
		$line = array_column($mapped['lines'], null, 'key')['journal:3'];
		self::assertSame(['receipt', C::CUSTOMER], [$line['kind'], $line['contactId']]);
		self::assertSame([['entity' => 'event:journal:3', 'field' => 'customerContactId', 'source' => 'sector_mapping',
			'value' => C::CUSTOMER]], $line['adjustments']);

		// Another contact for the mapping changes the hash (approval: inputs_changed).
		$this->tables['lfcp_sector_contacts'][0]['contact_id'] = self::NO_INCOME_CUSTOMER;
		$remapped = $this->assemble('2026-03');
		self::assertNotSame($mapped['hash'], $remapped['hash']);
		self::assertSame(self::NO_INCOME_CUSTOMER, array_column($remapped['lines'], null, 'key')['journal:3']['contactId']);
		// An explicit customer wins over the mapping.
		$this->override('journal:3', null, null, C::CUSTOMER);
		$line = array_column($this->assemble('2026-03')['lines'], null, 'key')['journal:3'];
		self::assertSame(C::CUSTOMER, $line['contactId']);
		self::assertSame('override', $line['adjustments'][0]['source']);
	}

	public function testTheSectorContactsAreInTheHashOnlyWhenAnEntryNamesOne(): void {
		$hash = $this->assemble('2026-03')['hash'];
		$this->tables['lfcp_sector_contacts'] = [['id' => 1, 'space_id' => self::SPACE, 'tax_id' => '11222333000181',
			'sector' => 'north', 'contact_id' => C::CUSTOMER, 'updated_by' => 'synthetic-manager', 'updated_at' => 1767225600]];
		self::assertSame($hash, $this->assemble('2026-03')['hash']);
		// Named by an entry whose explicit customer wins: the result is the same, the hash still follows the mapping.
		$this->customFields['journal'] = [1 => ['customer_cnpj' => '11222333000181', 'sector' => 'north']];
		$named = $this->assemble('2026-03');
		self::assertSame([], $named['blockers']);
		$this->tables['lfcp_sector_contacts'][0]['contact_id'] = self::NO_INCOME_CUSTOMER;
		self::assertNotSame($named['hash'], $this->assemble('2026-03')['hash']);
	}

	public function testPaidInvoiceCountsInItsCustomFieldCompetence(): void {
		// Invoice 5, due in March and paid in June, has the custom field competence April: its payment
		// inherits it and counts in April's revenue (worked March), with the document's fixed discount.
		$this->documents[] = C::document(5, 'invoice', C::SERVICES, '2026-03-20', 400000, 0, 'paid', 400000);
		$this->events[] = C::event('alloc:5', '2026-06-02', 'in', 400000, 5);
		$this->customFields['invoice'] = [5 => ['transaction_of_month' => '2026-04', 'discount_percentage' => '10']];
		$assembled = $this->assemble('2026-03');
		self::assertSame([], $assembled['blockers']);
		$lines = array_column($assembled['lines'], null, 'key');
		self::assertSame('receipt', $lines['document:5']['kind']);
		self::assertSame(400000, $lines['document:5']['amountCents']);
		self::assertSame('10', $lines['document:5']['fixedDiscountPercent']);
		self::assertContains(['entity' => 'event:alloc:5', 'field' => 'competence', 'source' => 'document_custom_field',
			'value' => '2026-04'], $lines['document:5']['adjustments']);
		self::assertContains(['invoice', [5]], $this->customFieldReads);
		self::assertContains(['journal', [1, 5]], $this->customFieldReads);
		// Not June's money (worked May).
		self::assertArrayNotHasKey('document:5', array_column($this->assemble('2026-05')['lines'], null, 'key'));

		// The payment journal's own custom field wins over the document's: June.
		$this->customFields['journal'] = [5 => ['transaction_of_month' => '2026-06']];
		self::assertArrayNotHasKey('document:5', array_column($this->assemble('2026-03')['lines'], null, 'key'));
		self::assertSame('receipt', array_column($this->assemble('2026-05')['lines'], null, 'key')['document:5']['kind']);
		// An explicit override of the payment wins over both: April again.
		$this->override('alloc:5', '2026-04', null);
		self::assertSame('receipt', array_column($this->assemble('2026-03')['lines'], null, 'key')['document:5']['kind']);
	}

	public function testDocumentOverrideMovesItsPaymentsAboveTheDocumentCustomField(): void {
		// Invoice 7, due in March with the custom field competence May, is paid in June: its payment
		// counts in May (worked April).
		$this->documents[] = C::document(7, 'invoice', C::SERVICES, '2026-03-20', 400000, 0, 'paid', 400000);
		$this->events[] = C::event('alloc:7', '2026-06-02', 'in', 400000, 7);
		$this->customFields['invoice'] = [7 => ['transaction_of_month' => '2026-05']];
		self::assertSame('receipt', array_column($this->assemble('2026-04')['lines'], null, 'key')['document:7']['kind']);
		// An explicit document competence April supersedes the custom field for the document and its payment.
		$this->override('7', '2026-04', null, null, 'document');
		$april = $this->assemble('2026-03');
		self::assertSame([], $april['blockers']);
		$line = array_column($april['lines'], null, 'key')['document:7'];
		self::assertSame(['receipt', 400000, ['alloc:7']], [$line['kind'], $line['amountCents'], $line['eventKeys']]);
		self::assertSame([['entity' => 'document:7', 'field' => 'competence', 'source' => 'override', 'value' => '2026-04']],
			$line['adjustments']);
		self::assertArrayNotHasKey('document:7', array_column($this->assemble('2026-04')['lines'], null, 'key'));
		// The payment journal's own custom field still wins over the document's override: June.
		$this->customFields['journal'] = [7 => ['transaction_of_month' => '2026-06']];
		self::assertArrayNotHasKey('document:7', array_column($this->assemble('2026-03')['lines'], null, 'key'));
		self::assertSame('receipt', array_column($this->assemble('2026-05')['lines'], null, 'key')['document:7']['kind']);
	}

	public function testDocumentCompetenceFarFromAPaymentBlocksTheRunsThatReadThePayment(): void {
		// Invoice 8, due in January, has the explicit competence February; its payment is booked in June,
		// four months later: the runs of February never read it, so the runs that do read it block.
		$this->documents[] = C::document(8, 'invoice', C::SERVICES, '2026-01-20', 300000, 0, 'paid', 300000);
		$this->events[] = C::event('alloc:8', '2026-06-10', 'in', 300000, 8);
		$this->override('8', '2026-02', null, null, 'document');
		$april = $this->assemble('2026-03');
		self::assertSame(['competence_out_of_window:event:alloc:8'], self::codes($april));
		self::assertNull($april['provided']->payload);
		// Worked January (revenue February, reads November to May) does not read the payment: no blocker,
		// and the payment is not silently counted either.
		$february = $this->assemble('2026-01');
		self::assertSame([], self::codes($february));
		self::assertArrayNotHasKey('document:8', array_column($february['lines'], null, 'key'));
		// A competence of the payment itself, within the window, settles it.
		$this->override('alloc:8', '2026-05', null);
		self::assertSame([], self::codes($this->assemble('2026-03')));
		self::assertSame('receipt', array_column($this->assemble('2026-04')['lines'], null, 'key')['document:8']['kind']);
	}

	public function testCustomFieldCompetenceOutOfTheWindowBlocksEveryRunThatReadsTheEntry(): void {
		// Invoice 6 due in January with the custom field competence June (5 months later); its payment
		// booked in January inherits it. The runs that read them block, whichever month they calculate.
		$this->documents[] = C::document(6, 'invoice', C::SERVICES, '2026-01-20', 300000, 0, 'paid', 300000);
		$this->events[] = C::event('alloc:6', '2026-01-25', 'in', 300000, 6);
		$this->customFields['invoice'] = [6 => ['transaction_of_month' => '2026-06']];
		// The document's money counts only through its payment: the payment blocks, the document does not.
		$expected = ['competence_out_of_window:event:alloc:6'];
		foreach (['2026-03', '2025-12'] as $worked) {
			$assembled = $this->assemble($worked);
			self::assertSame($expected, self::codes($assembled), $worked);
			self::assertNull($assembled['provided']->payload);
		}
		// Worked May (revenue June, reads March to September) does not read them: no blocker, and the
		// payment is not silently counted either.
		$may = $this->assemble('2026-05');
		self::assertSame([], self::codes($may));
		self::assertArrayNotHasKey('document:6', array_column($may['lines'], null, 'key'));
		// An explicit competence on the document settles both (its payment no longer inherits the field).
		$this->override('6', '2026-01', null, null, 'document');
		self::assertSame([], self::codes($this->assemble('2026-03')));
	}

	public function testADocumentCompetenceOutOfTheWindowBlocksOnlyWhereItCountsMoney(): void {
		$this->tables['lfcp_settings'][0]['surplus_category_ids'] = json_encode([C::SURPLUS]);
		// All due in January with the custom field competence June (5 months later), none with a payment
		// competence of its own far from its booking month (each payment's journal says January).
		$this->documents = [
			// Paid at face value without any payment row: counted by its competence.
			C::document(9, 'invoice', C::SERVICES, '2026-01-20', 100000, 0, 'paid'),
			// Partially paid, include_pending: its unpaid remainder is counted by its competence.
			C::document(10, 'invoice', C::SERVICES, '2026-01-21', 300000, 0, 'partially_paid', 100000),
			// Partially paid without include_pending: only its payment counts.
			C::document(11, 'invoice', C::SERVICES, '2026-01-22', 300000, 0, 'partially_paid', 100000),
			// Surplus invoice with a payment: counted at face value by its competence.
			C::document(12, 'invoice', C::SURPLUS, '2026-01-23', 50000, 0, 'paid', 50000),
			// Unpaid internal bill: counted by its competence.
			C::document(13, 'bill', C::INTERNAL, '2026-01-24', 8000, 0, 'issued', 0, 0, 900),
		];
		foreach ([10, 11, 12] as $id) {
			$this->events[] = C::event('alloc:' . $id, '2026-01-26', 'in', $id === 12 ? 50000 : 100000, $id);
			$this->customFields['journal'][$id] = ['transaction_of_month' => '2026-01'];
		}
		foreach ([9, 10, 11, 12] as $id) {
			$this->customFields['invoice'][$id] = ['transaction_of_month' => '2026-06'];
		}
		$this->customFields['bill'][13] = ['transaction_of_month' => '2026-06'];
		$this->override('10', null, 'include_pending', null, 'document');
		self::assertSame(['competence_out_of_window:document:10', 'competence_out_of_window:document:12',
			'competence_out_of_window:document:13', 'competence_out_of_window:document:9'],
			self::codes($this->assemble('2026-03')));
	}

	public function testADocumentPaidOutsideTheWindowDoesNotBlockByItsCompetence(): void {
		// Due in January with the custom field competence July, paid by a payment booked in July: runs
		// around January read the document but not its payment; its money counts only through the payment.
		$this->documents[] = C::document(14, 'invoice', C::SERVICES, '2026-01-20', 100000, 0, 'paid', 100000);
		$this->events[] = C::event('alloc:14', '2026-07-08', 'in', 100000, 14);
		$this->customFields['invoice'] = [14 => ['transaction_of_month' => '2026-07']];
		foreach (['2025-12', '2026-01', '2026-02', '2026-07'] as $worked) {
			self::assertSame([], self::codes($this->assemble($worked)), $worked);
		}
	}

	public function testMemberDeductionRolesAreInTheHashOnlyWhenConfigured(): void {
		$hash = $this->assemble('2026-03')['hash'];
		// A bill of a supplier naming the member in a line: a liquid discount once the role is configured.
		$bill = C::document(20, 'bill', C::UNCLASSIFIED_EXPENSE, '2026-04-10', 2500, 0, 'issued', 0, 0, 999);
		$bill['lines'] = [['lineNo' => 1, 'description' => 'Cooperado: Synthetic, CPF: 123.456.789-09', 'quantity' => 1,
			'unitPriceMinor' => 2500, 'baseMinor' => 2500, 'taxMinor' => 0, 'withheldMinor' => 0, 'totalMinor' => 2500,
			'taxRuleId' => null]];
		$this->documents[] = $bill;
		$this->tables['lfcp_settings'][0]['liquid_discount_category_ids'] = '[]';
		$this->tables['lfcp_settings'][0]['member_advance_category_ids'] = '[]';
		$none = $this->assemble('2026-03');
		self::assertSame([], $none['deductions']);
		// The bill is an unclassified expense either way; without the roles the run keeps its earlier hash.
		$this->documents = [];
		self::assertSame($hash, $this->assemble('2026-03')['hash']);
		$this->documents[] = $bill;

		$this->tables['lfcp_settings'][0]['liquid_discount_category_ids'] = json_encode([C::UNCLASSIFIED_EXPENSE]);
		$with = $this->assemble('2026-03');
		self::assertSame([], $with['blockers']);
		self::assertSame([1 => ['liquidDiscountCents' => 2500, 'advancesCents' => []]], $with['deductions']);
		$line = array_column($with['lines'], null, 'key')['liquid-discount:document:20:1'];
		self::assertSame(['liquid_discount', 1, 999, 2500], [$line['kind'], $line['memberId'], $line['contactId'],
			$line['amountCents']]);
		self::assertNotSame($none['hash'], $with['hash']);
		// Another month's run does not read it.
		self::assertSame([], $this->assemble('2026-11')['deductions']);
	}

	public function testInputHashFollowsTheInputs(): void {
		$hash = $this->assemble('2026-03')['hash'];
		self::assertSame($hash, $this->assemble('2026-03')['hash']);
		$this->events[] = C::event('journal:3', '2026-04-11', 'in', 100, null, C::OTHER_INCOME);
		self::assertNotSame($hash, $this->assemble('2026-03')['hash']);
		self::assertNotNull(InputAssembler::impostosReference());
	}
}
