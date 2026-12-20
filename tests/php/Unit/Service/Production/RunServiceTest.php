<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\Production;

use DateTime;
use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\AnnualFrra;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\MemberSettlement;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\SettlementInput;
use OCA\LibreFinanceCooperativeProduction\Service\CustomerMappingService;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\Kimai\KimaiClient;
use OCA\LibreFinanceCooperativeProduction\Service\KimaiSettingsService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\HistoricalClosingService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\InputAssembler;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\RevenueDistributionModel;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\ValuedEntriesModel;
use OCA\LibreFinanceCooperativeProduction\Service\Production\OverrideService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProductionEntryService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunService;
use OCA\LibreFinanceCooperativeProduction\Service\SectorContactService;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Production\InputClassifierTest as C;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClientService;
use OCP\Security\ICredentialsManager;

/**
 * Runs against an in-memory database and a fake LibreFinance read API:
 * assembly (classification, revenue filter, member terms), idempotent
 * calculation, approval with input re-check, supersession, blocking and the
 * hours freeze. Synthetic workspace, members and money only.
 */
final class RunServiceTest extends DatabaseTestCase {
	private const SPACE = 7;
	private const WORKED = '2026-03';
	private const H = 3600;
	private const INTERNAL_CONTACT = 90;
	private const NO_INCOME_CUSTOMER = 301;
	private const CPF = '12345678909';
	private const CNPJ = '11222333000181';

	/** @var list<array<string, mixed>> */
	private array $events = [];
	/** @var list<array<string, mixed>> */
	private array $documents = [];
	private int $cashEventCalls = 0;
	/** @var array<int, array{kind: string, parentId: ?int}> categories besides InputClassifierTest::categories() */
	private array $extraCategories = [];
	/** @var array<string, array<int, array<string, mixed>>> core custom field values by entity kind and id */
	private array $customFields = [];
	private HoursService $hours;
	private RunRepository $repository;

	protected function setUp(): void {
		$version = static fn (int $id, int $member, string $weight, int $dependents, int $capital): array => [
			'id' => $id, 'space_id' => self::SPACE, 'member_id' => $member, 'effective_from' => '2026-01',
			'dependents' => $dependents, 'weight' => $weight, 'contracted_hours' => 160, 'active_from' => '2026-01',
			'active_through' => null, 'capital_deduction_minor' => $capital, 'created_by' => 'synthetic-manager',
			'created_at' => 1767225600];
		$hours = static fn (int $id, int $member, int $contact, int $seconds): array => ['id' => $id,
			'space_id' => self::SPACE, 'competence' => self::WORKED, 'member_id' => $member, 'contact_id' => $contact,
			'seconds' => $seconds, 'entry_count' => 1, 'source' => 'csv', 'batch_id' => 1];
		$this->tables = [
			'lfcp_settings' => [['space_id' => self::SPACE, 'reference_percent' => '25', 'cap_multiplier' => '2',
				'hours_per_day' => 8, 'frra_divisor' => 12, 'allowance_percent' => '20',
				'internal_contact_ids' => json_encode([self::INTERNAL_CONTACT]),
				'production_category_ids' => json_encode([C::INCOME_ROOT]), 'payment_day' => null,
				'customer_cost_category_ids' => json_encode([C::COSTS]),
				'internal_expense_category_ids' => json_encode([C::INTERNAL]),
				'surplus_category_ids' => json_encode([C::SURPLUS]),
				'capital_category_ids' => json_encode([C::CAPITAL]),
				'updated_by' => 'synthetic-manager', 'updated_at' => 1767225600]],
			'lfcp_members' => [
				['id' => 1, 'space_id' => self::SPACE, 'contact_id' => 500, 'tax_id' => self::CPF,
					'created_by' => 'synthetic-manager', 'created_at' => 1767225600],
				['id' => 2, 'space_id' => self::SPACE, 'contact_id' => 501, 'tax_id' => self::CNPJ,
					'created_by' => 'synthetic-manager', 'created_at' => 1767225600],
			],
			'lfcp_member_versions' => [$version(1, 1, '1', 1, 5000), $version(2, 2, '1.5', 0, 0)],
			'lfcp_work_hours' => [
				$hours(1, 1, C::CUSTOMER, 100 * self::H),
				$hours(2, 2, C::CUSTOMER, 50 * self::H),
				$hours(3, 1, self::INTERNAL_CONTACT, 20 * self::H),
				$hours(4, 2, self::NO_INCOME_CUSTOMER, 10 * self::H),
			],
		];
		// Revenue month April: invoice 1 (20000.00) paid, internal expenses 3000.00, customer costs 500.00.
		$this->documents = [C::document(1, 'invoice', C::SERVICES, '2026-04-30', 2000000, 0, 'paid', 2000000)];
		$this->events = [
			C::event('alloc:1', '2026-04-10', 'in', 2000000, 1),
			C::event('journal:2', '2026-04-11', 'out', 300000, null, C::INTERNAL),
			C::event('journal:3', '2026-04-12', 'out', 50000, null, C::COSTS),
		];
		$this->tables['lfcp_overrides'] = [['id' => 1, 'space_id' => self::SPACE, 'entity_kind' => 'event',
			'entity_key' => 'journal:3', 'competence' => null, 'discount_percent' => null, 'treatment' => null,
			'customer_contact_id' => C::CUSTOMER, 'updated_by' => 'synthetic-manager', 'updated_at' => 1767225600]];
	}

	private function finance(): FinanceApi {
		$finance = $this->createStub(FinanceApi::class);
		$finance->method('categoryTree')->willReturnCallback(function (): array {
			$categories = [];
			foreach (C::categories() + $this->extraCategories as $id => $c) {
				$categories[] = ['id' => $id, 'code' => 'C' . $id, 'name' => 'Synthetic ' . $id, 'kind' => $c['kind'],
					'parentId' => $c['parentId'], 'active' => true];
			}
			return ['categories' => $categories, 'nextAfterId' => null];
		});
		$finance->method('cashEvents')->willReturnCallback(fn (int $space, string $module, string $from, string $through): array => [
			'calls' => ++$this->cashEventCalls,
			'from' => $from, 'through' => $through, 'currency' => 'BRL', 'currencyPrecision' => 2,
			'currencyMetadataVersion' => 1, 'skippedForeignCurrency' => 0, 'skippedForeignCurrencyKeys' => [],
			'nextCursor' => null,
			'events' => array_values(array_filter($this->events,
				static fn (array $e): bool => $e['bookedOn'] >= $from && $e['bookedOn'] <= $through)),
		]);
		$finance->method('documents')->willReturnCallback(fn (int $space, string $module, array $ids = [], ?string $kind = null,
			?string $dueFrom = null, ?string $dueThrough = null): array => [
				'currency' => 'BRL', 'currencyPrecision' => 2, 'currencyMetadataVersion' => 1, 'nextAfterId' => null,
				'documents' => array_values(array_filter($this->documents, static fn (array $d): bool => $ids !== []
					? in_array($d['id'], $ids, true) : ($d['dueOn'] >= $dueFrom && $d['dueOn'] <= $dueThrough))),
			]);
		$finance->method('customFieldValues')->willReturnCallback(fn (int $space, string $module, string $kind,
			array $ids): array => array_intersect_key($this->customFields[$kind] ?? [], array_flip($ids)));
		$finance->method('contactsByTaxIds')->willReturn(['contacts' => []]);
		return $finance;
	}

	private function service(): RunService {
		$db = $this->db();
		$finance = $this->finance();
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		$time->method('getDateTime')->willReturn(new DateTime('2026-04-15'));
		$members = new MemberService($db, $finance, $time);
		$settings = new SettingsService($db, $finance, $time);
		$this->repository = new RunRepository($db);
		$this->hours = new HoursService($db, $finance, $time, $members, new CustomerMappingService($db, $finance, $time),
			new KimaiSettingsService($db, $this->createStub(ICredentialsManager::class), $time),
			new KimaiClient($this->createStub(IClientService::class)), $settings, $this->repository);
		$overrides = new OverrideService($db, $finance, $time, $this->repository);
		$assembler = new InputAssembler($finance, $settings, $members, $this->hours, $this->repository,
			ProviderRegistryTest::registry(new RevenueDistributionModel($finance, $settings, $overrides, $members, $this->hours,
				$this->repository, new SectorContactService($db, $finance, $time, new RunRepository($db))),
				new ValuedEntriesModel(new ProductionEntryService($db, $finance, $time, $settings, $this->repository))));
		return new RunService($db, $time, $assembler, $this->repository);
	}

	/** @param array<string, mixed> $detail @return array<int, array<string, mixed>> */
	private static function members(array $detail): array {
		return array_column($detail['members'], null, 'memberId');
	}

	/** @param array<string, mixed> $detail @return array<string, string> */
	private static function indicators(array $detail): array {
		return array_column($detail['indicators'], 'value', 'key');
	}

	public function testCalculatesMemoryAndMemberStatements(): void {
		$result = $this->service()->calculate(self::SPACE, self::WORKED, 'synthetic-manager');
		self::assertTrue($result['created']);
		$run = $result['run'];
		self::assertSame('calculated', $run['run']['status'], json_encode($run['run']['blockers']));
		self::assertSame('2026-04', $run['run']['revenueCompetence']);
		$ind = self::indicators($run);
		self::assertSame('2000000', $ind['total_receipts']);
		self::assertSame('50000', $ind['customer_costs']);
		self::assertSame('300000', $ind['internal_expenses']);
		// A = 19500.00, safety = 4875.00 between D = 3000.00 and 2D = 6000.00.
		self::assertSame('487500', $ind['administrative_fee']);
		self::assertSame('sum(lines[customer_cost].amount)',
			array_column($run['indicators'], 'formula', 'key')['customer_costs']);

		// Legacy revenue filter: hours on a customer without income in the month are not counted.
		$excluded = array_values(array_filter($run['lines'], static fn (array $l): bool => $l['kind'] === 'excluded'));
		self::assertSame(['work:301:2'], array_column($excluded, 'key'));
		self::assertSame('no_countable_income', $excluded[0]['detail']['reason']);
		$receipt = array_values(array_filter($run['lines'], static fn (array $l): bool => $l['kind'] === 'receipt'))[0];
		self::assertSame(['alloc:1'], $receipt['detail']['eventKeys']);
		self::assertSame(1, $receipt['documentId']);
		self::assertSame(1462500, $receipt['detail']['baseCents']);

		$members = self::members($run);
		self::assertSame([1, 2], array_keys($members));
		self::assertSame((int)$ind['distributed_total'], $members[1]['productionCents'] + $members[2]['productionCents']);
		self::assertSame(120 * self::H, $members[1]['seconds']);
		self::assertSame(50 * self::H, $members[2]['seconds']);
		$cpf = $members[1];
		self::assertSame($cpf['productionCents'] - $cpf['allowanceCents'] - $cpf['frraCents'], $cpf['grossCents']);
		self::assertSame($cpf['grossCents'] - $cpf['inssCents'] - $cpf['irpfCents'] + $cpf['allowanceCents'] - 5000,
			$cpf['netCents']);
		self::assertGreaterThan(0, $cpf['inssCents']);
		self::assertSame(5000, $cpf['otherDiscountsCents']);
		// The capital deduction of the terms is the capital part of the other discounts.
		self::assertSame(5000, $cpf['capitalCents']);
		self::assertSame(0, $members[2]['capitalCents']);
		self::assertSame('5000', $ind['capital_total']);
		self::assertSame('sum(members.capital)', array_column($run['indicators'], 'formula', 'key')['capital_total']);
		self::assertSame($cpf['productionCents'] - $cpf['netCents'], $cpf['discountsCents']);
		self::assertSame([2026, 3], [$cpf['taxYear'], $cpf['taxMonth']]);
		// Not the FRRA settlement month (May is not December): nothing released.
		self::assertNull($cpf['annualFrraCents']);
		self::assertArrayNotHasKey('frra_release_total', $ind);
		$cnpj = $members[2];
		self::assertSame([0, 0, $cnpj['productionCents']], [$cnpj['inssCents'], $cnpj['irpfCents'], $cnpj['netCents']]);
		// Surplus goes to the members with hours on the internal customer only.
		self::assertSame(0, $cnpj['surplusCents']);
	}

	public function testMemberDeductionsReduceOnlyTheNetAndCloseWithTheApprovedRun(): void {
		$baseline = self::members($this->service()->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']);
		$this->extraCategories = [60 => ['kind' => 'expense', 'parentId' => null], 61 => ['kind' => 'expense', 'parentId' => null]];
		$this->tables['lfcp_settings'][0]['liquid_discount_category_ids'] = json_encode([60]);
		$this->tables['lfcp_settings'][0]['member_advance_category_ids'] = json_encode([61]);
		// Revenue month April: a liquid discount of member 1 (issued bill), advances paid to members 1 and 2,
		// and an advance bill still unpaid (not deducted, legacy status paid only).
		$this->documents[] = C::document(10, 'bill', 60, '2026-04-08', 12000, 0, 'issued', 0, 0, 500);
		$this->documents[] = C::document(11, 'bill', 61, '2026-04-09', 30000, 0, 'paid', 30000, 0, 500);
		$this->documents[] = C::document(12, 'bill', 61, '2026-04-10', 7000, 0, 'paid', 7000, 0, 501);
		$this->documents[] = C::document(13, 'bill', 61, '2026-04-11', 900, 0, 'issued', 0, 0, 500);
		$this->events[] = C::event('alloc:11', '2026-04-09', 'out', 30000, 11);
		$service = $this->service();
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('calculated', $run['run']['status'], json_encode($run['run']['blockers']));
		$members = self::members($run);
		$cpf = $members[1];
		// The deductions never change the base, the gross nor the withholding (legacy Values::calculaLiquido).
		foreach (['productionCents', 'grossCents', 'taxableCents', 'inssCents', 'irpfBaseCents', 'irpfCents', 'allowanceCents'] as $key) {
			self::assertSame($baseline[1][$key], $cpf[$key], $key);
		}
		self::assertSame([12000, 30000, 5000 + 42000, 5000], [$cpf['liquidDiscountCents'], $cpf['advancesCents'],
			$cpf['otherDiscountsCents'], $cpf['capitalCents']]);
		self::assertSame($baseline[1]['netCents'] - 42000, $cpf['netCents']);
		self::assertSame($cpf['productionCents'] - $cpf['netCents'], $cpf['discountsCents']);
		self::assertSame([0, 7000, $baseline[2]['netCents'] - 7000], [$members[2]['liquidDiscountCents'],
			$members[2]['advancesCents'], $members[2]['netCents']]);
		$ind = self::indicators($run);
		self::assertSame(['12000', '37000'], [$ind['liquid_discount_total'], $ind['advances_total']]);
		$lines = array_column($run['lines'], null, 'key');
		self::assertSame(['liquid_discount', 1, 12000], [$lines['liquid-discount:document:10']['kind'],
			$lines['liquid-discount:document:10']['memberId'], $lines['liquid-discount:document:10']['amountCents']]);
		self::assertSame(['member_advance', 2, 7000], [$lines['advance:document:12']['kind'],
			$lines['advance:document:12']['memberId'], $lines['advance:document:12']['amountCents']]);
		self::assertSame(['excluded', 'unpaid'], [$lines['advance:document:13']['kind'],
			$lines['advance:document:13']['detail']['reason']]);
		// The advance's payment is not money of the production.
		self::assertSame(['excluded', 'not_classified'], [$lines['document:11']['kind'], $lines['document:11']['detail']['reason']]);

		$statement = $service->statement(self::SPACE, $run['run']['id'], 1);
		self::assertSame(['liquid-discount:document:10', 'advance:document:11', 'advance:document:13'],
			array_column($statement['deductions'], 'key'));
		self::assertSame([], array_values(array_filter(array_column($statement['work'], 'key'),
			static fn (string $k): bool => !str_starts_with($k, 'work:'))));
		self::assertSame(12000, $statement['member']['liquidDiscountCents']);

		// Read by the approved run: its overrides are closed like any other entry read.
		$service->approve(self::SPACE, $run['run']['id'], false, 'synthetic-approver');
		foreach (['10', '11'] as $document) {
			$this->expectDomain('competence_closed', fn () => $this->overrideService()->save(self::SPACE, 'document', $document,
				null, null, 'ignore', null, 'x'));
		}
		// A document changed after the approval makes a new run; the approved one keeps its deductions.
		$this->documents[4]['status'] = 'paid';
		$next = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager');
		self::assertTrue($next['created']);
		self::assertSame(30900, self::members($next['run'])[1]['advancesCents']);
		self::assertSame(30000, self::members($service->get(self::SPACE, $run['run']['id']))[1]['advancesCents']);
	}

	public function testSameInputsReturnTheSameRun(): void {
		$service = $this->service();
		$first = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager');
		$again = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager');
		self::assertFalse($again['created']);
		self::assertSame($first['run']['run']['id'], $again['run']['run']['id']);
		self::assertSame($first['run']['run']['inputHash'], $again['run']['run']['inputHash']);
		self::assertCount(1, $this->tables['lfcp_runs']);
	}

	public function testApprovalFreezesAndSupersessionIsExplicit(): void {
		$service = $this->service();
		$first = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		self::assertFalse($this->hours->isCompetenceClosed(self::SPACE, self::WORKED));
		$approved = $service->approve(self::SPACE, $first, false, 'synthetic-approver');
		self::assertSame(['approved', 'synthetic-approver'], [$approved['run']['status'], $approved['run']['approvedBy']]);
		self::assertTrue($this->hours->isCompetenceClosed(self::SPACE, self::WORKED));
		$this->expectDomain('run_already_approved', fn () => $service->approve(self::SPACE, $first, true, 'x'));
		// Same inputs after approval: the approved run itself.
		self::assertSame($first, $service->calculate(self::SPACE, self::WORKED, 'x')['run']['run']['id']);

		$this->events[] = C::event('journal:4', '2026-04-15', 'in', 100000, null, C::OTHER_INCOME);
		$second = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager');
		self::assertTrue($second['created']);
		$secondId = $second['run']['run']['id'];
		self::assertSame('approved', $service->get(self::SPACE, $first)['run']['status']);
		$this->expectDomain('competence_already_approved', fn () => $service->approve(self::SPACE, $secondId, false, 'x'));
		$service->approve(self::SPACE, $secondId, true, 'synthetic-approver');
		$old = $service->get(self::SPACE, $first)['run'];
		self::assertSame(['superseded', $secondId], [$old['status'], $old['supersededBy']]);
		self::assertSame('approved', $service->get(self::SPACE, $secondId)['run']['status']);
	}

	public function testApprovalRefusesChangedInputs(): void {
		$service = $this->service();
		$id = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		$this->events[] = C::event('journal:4', '2026-04-15', 'in', 100000, null, C::OTHER_INCOME);
		$this->expectDomain('inputs_changed', fn () => $service->approve(self::SPACE, $id, false, 'x'));
		// A new calculation supersedes the unapproved one.
		$newer = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		$old = $service->get(self::SPACE, $id)['run'];
		self::assertSame(['superseded', $newer], [$old['status'], $old['supersededBy']]);
		$this->expectDomain('run_superseded', fn () => $service->approve(self::SPACE, $id, false, 'x'));
	}

	public function testCustomFieldsShowTheirSourceAndAChangeIsInputsChanged(): void {
		// Invoice 2, paid in the source and due in March, counts in April by its core custom field competence.
		$this->documents[] = C::document(2, 'invoice', C::SERVICES, '2026-03-20', 100000, 0, 'paid');
		$this->customFields['invoice'] = [2 => ['transaction_of_month' => '2026-04']];
		$service = $this->service();
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('calculated', $run['run']['status'], json_encode($run['run']['blockers']));
		self::assertSame('2100000', self::indicators($run)['total_receipts']);
		$lines = array_column($run['lines'], null, 'key');
		self::assertSame([['entity' => 'document:2', 'field' => 'competence', 'source' => 'custom_field',
			'value' => '2026-04']], $lines['document-paid:2']['detail']['adjustments']);
		self::assertSame('override', $lines['journal:3']['detail']['adjustments'][0]['source']);
		$id = $run['run']['id'];
		$service->approve(self::SPACE, $id, false, 'synthetic-approver');
		$stored = array_values(array_filter($this->tables['lfcp_run_lines'], static fn (array $l): bool => (int)$l['run_id'] === $id));

		// Changed after approval: a new calculation is a new run; the approved one never changes.
		$this->customFields['invoice'][2]['transaction_of_month'] = '2026-05';
		$next = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager');
		self::assertTrue($next['created']);
		self::assertNotSame($run['run']['inputHash'], $next['run']['run']['inputHash']);
		self::assertSame('2000000', self::indicators($next['run'])['total_receipts']);
		self::assertSame('approved', $service->get(self::SPACE, $id)['run']['status']);
		self::assertSame($stored, array_values(array_filter($this->tables['lfcp_run_lines'],
			static fn (array $l): bool => (int)$l['run_id'] === $id)));
		// Changed between calculation and approval: inputs_changed.
		$this->customFields['invoice'][2]['transaction_of_month'] = '2026-04';
		$this->expectDomain('inputs_changed', fn () => $service->approve(self::SPACE, $next['run']['run']['id'], true, 'x'));
	}

	public function testKernelRefusalBlocksWithoutResults(): void {
		$this->events[2] = C::event('journal:3', '2026-04-12', 'out', 2500000, null, C::COSTS);
		$service = $this->service();
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('blocked', $run['run']['status']);
		self::assertContains($run['run']['blockers'][0]['code'], ['customer_costs_above_receipts', 'administrative_base_unavailable']);
		self::assertSame([], $run['members']);
		self::assertSame([], $run['indicators']);
		self::assertNotSame([], $run['lines']);
		$this->expectDomain('run_blocked', fn () => $service->approve(self::SPACE, $run['run']['id'], false, 'x'));
	}

	public function testInputBlockersAreReasonCodes(): void {
		$this->tables['lfcp_overrides'] = [];
		$run = $this->service()->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('blocked', $run['run']['status']);
		self::assertSame([['code' => 'customer_cost_without_customer', 'reference' => 'journal:3', 'message' => null]],
			$run['run']['blockers']);
	}

	public function testApprovedImportedClosingClosesTheCompetence(): void {
		$service = $this->service();
		$draft = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		$db = $this->db();
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		$time->method('getDateTime')->willReturn(new DateTime('2026-04-15'));
		$import = new HistoricalClosingService($db, $time, new MemberService($db, $this->finance(), $time), $this->repository);
		$import->import(self::SPACE, 'coop-na-mao', [['competence' => self::WORKED,
			'members' => [['memberId' => 1, 'hours' => '10', 'production' => '100', 'net' => '90']]]], null, null, null, 'x');
		self::assertTrue($this->hours->isCompetenceClosed(self::SPACE, self::WORKED));
		self::assertSame('superseded', $service->get(self::SPACE, $draft)['run']['status']);
	}

	private function importer(): HistoricalClosingService {
		$db = $this->db();
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		$time->method('getDateTime')->willReturn(new DateTime('2026-04-15'));
		return new HistoricalClosingService($db, $time, new MemberService($db, $this->finance(), $time), $this->repository);
	}

	/** Run $then once, right after the guard row of $competence is locked (another writer committed first). */
	private function whenLocked(string $competence, callable $then): void {
		$done = false;
		$this->onWrite = static function (array $write) use ($competence, $then, &$done): ?int {
			if (!$done && $write['op'] === 'update' && $write['table'] === 'lfcp_closings'
				&& ($write['where']['competence'] ?? null) === $competence && !isset($write['where']['version'])) {
				$done = true;
				$then();
			}
			return null;
		};
	}

	/** @param array<string, mixed> $values */
	private function concurrentRun(int $id, string $competence, string $status, array $values = []): void {
		$this->tables['lfcp_runs'][] = $values + ['id' => $id, 'space_id' => self::SPACE, 'competence' => $competence,
			'revenue_competence' => InputAssembler::shift($competence, 1), 'source' => 'calculated', 'status' => $status,
			'input_hash' => str_repeat('0', 64), 'kernel_version' => 'x', 'import_source' => null, 'external_key' => null,
			'blockers' => null, 'warnings' => null, 'created_by' => 'other', 'created_at' => 1, 'approved_by' => null,
			'approved_at' => null, 'superseded_by' => null, 'superseded_at' => null];
	}

	public function testConcurrentApprovalOfTheCompetenceIsSeenInsideTheTransaction(): void {
		$service = $this->service();
		$id = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		// Another approval of the competence commits between our checks and our lock.
		$this->whenLocked(self::WORKED, function (): void {
			$this->concurrentRun(900, self::WORKED, 'approved', ['source' => 'imported']);
			foreach ($this->tables['lfcp_closings'] as $i => $row) {
				if ($row['competence'] === self::WORKED) {
					$this->tables['lfcp_closings'][$i]['approved_run_id'] = 900;
				}
			}
		});
		$this->expectDomain('competence_already_approved', fn () => $service->approve(self::SPACE, $id, false, 'x'));
		self::assertSame('calculated', $service->get(self::SPACE, $id)['run']['status']);
		self::assertSame(1, $this->transactions['rollBack']);
	}

	public function testGuardRowChangedMeanwhileIsConcurrentChange(): void {
		$service = $this->service();
		$id = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		$this->onWrite = static fn (array $write): ?int => $write['table'] === 'lfcp_closings'
			&& isset($write['where']['version']) ? 0 : null;
		$this->expectDomain('concurrent_change', fn () => $service->approve(self::SPACE, $id, false, 'x'));
		self::assertSame('calculated', $service->get(self::SPACE, $id)['run']['status']);
		self::assertFalse($this->hours->isCompetenceClosed(self::SPACE, self::WORKED));
	}

	public function testConcurrentAppropriationCannotExceedTheFaceValue(): void {
		$service = $this->service();
		$id = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		// Meanwhile another competence's approved run distributed 0.01 of invoice 1 (face 20000.00, all used here).
		$this->whenLocked(RunRepository::SPACE_LOCK, function (): void {
			$this->concurrentRun(900, '2026-02', 'approved');
			$this->tables['lfcp_run_lines'][] = ['id' => 901, 'run_id' => 900, 'space_id' => self::SPACE, 'line_no' => 1,
				'kind' => 'receipt', 'line_key' => 'document:1', 'identity' => 'document:1', 'document_id' => 1,
				'journal_id' => null, 'category_id' => null, 'contact_id' => null, 'member_id' => null,
				'amount_cents' => 1, 'detail' => null];
		});
		$this->expectDomain('over_appropriated', fn () => $service->approve(self::SPACE, $id, false, 'x'));
		self::assertSame('calculated', $service->get(self::SPACE, $id)['run']['status']);
	}

	public function testConcurrentCalculationOfTheSameInputsReturnsItsRun(): void {
		$service = $this->service();
		$first = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run'];
		$this->events[] = C::event('journal:4', '2026-04-15', 'in', 100000, null, C::OTHER_INCOME);
		$hash = null;
		$this->onWrite = function (array $write) use (&$hash): ?int {
			if ($write['op'] === 'insert' && $write['table'] === 'lfcp_runs') {
				$hash = $write['values']['input_hash'];
			}
			return null;
		};
		$second = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run'];
		self::assertNotSame($first['inputHash'], $second['inputHash']);
		// The same new inputs again, while a concurrent calculation committed them first.
		$this->tables['lfcp_runs'] = array_values(array_filter($this->tables['lfcp_runs'],
			static fn (array $r): bool => $r['id'] !== $second['id']));
		$this->whenLocked(self::WORKED, function () use ($hash): void {
			$this->concurrentRun(900, self::WORKED, 'calculated', ['input_hash' => $hash]);
		});
		$again = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager');
		self::assertFalse($again['created']);
		self::assertSame(900, $again['run']['run']['id']);
	}

	public function testOverridesOfAnApprovedRunAreRefused(): void {
		$service = $this->service();
		$id = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		$service->approve(self::SPACE, $id, false, 'synthetic-approver');
		$db = $this->db();
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		$overrides = new OverrideService($db, $this->finance(), $time, $this->repository);
		// journal:3 and document 1 were read by the approved run; April is its revenue month.
		foreach ([['event', 'journal:3', null], ['event', 'alloc:1', null], ['document', '1', null],
			['event', 'journal:55', '2026-04']] as [$kind, $key, $competence]) {
			$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, $kind, $key, $competence,
				'5', null, null, 'x'));
		}
		// An entry no approved run read, moved to an open month, is fine.
		self::assertSame('2026-06', $overrides->save(self::SPACE, 'event', 'journal:55', '2026-06', null, null, null, 'x')['competence']);
	}

	private function overrideService(): OverrideService {
		$db = $this->db();
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		return new OverrideService($db, $this->finance(), $time, $this->repository);
	}

	/** @param array<string, mixed> $values */
	private function overrideRow(int $id, string $kind, string $key, array $values): void {
		$this->tables['lfcp_overrides'][] = $values + ['id' => $id, 'space_id' => self::SPACE, 'entity_kind' => $kind,
			'entity_key' => $key, 'competence' => null, 'discount_percent' => null, 'treatment' => null,
			'customer_contact_id' => null, 'updated_by' => 'synthetic-manager', 'updated_at' => 1767225600];
	}

	public function testDeletingAnOverrideOfAnApprovedRunIsRefused(): void {
		$service = $this->service();
		$id = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		$service->approve(self::SPACE, $id, false, 'synthetic-approver');
		$overrides = $this->overrideService();
		// Override 1 (customer of journal:3) was read by the approved run: removing it would change it.
		$this->expectDomain('competence_closed', fn () => $overrides->delete(self::SPACE, 1));
		self::assertSame([1], array_column($this->tables['lfcp_overrides'], 'id'));
		// An override no approved run read, outside the approved month, can be removed.
		$open = $overrides->save(self::SPACE, 'event', 'journal:55', '2026-06', null, null, null, 'x');
		$overrides->delete(self::SPACE, $open['id']);
		self::assertSame([1], array_column($this->tables['lfcp_overrides'], 'id'));
		$this->expectDomain('override_not_found', fn () => $overrides->delete(self::SPACE, $open['id']));
		// Saves and deletes hold the workspace lock in a transaction.
		self::assertSame($this->transactions['begin'], $this->transactions['commit'] + $this->transactions['rollBack']);
		self::assertNotSame([], array_filter($this->writesTo('lfcp_closings'),
			static fn (array $w): bool => ($w['where']['competence'] ?? null) === RunRepository::SPACE_LOCK));
	}

	public function testDistinctIsAllowedOnEntriesOfAnApprovedRun(): void {
		$service = $this->service();
		$id = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		$service->approve(self::SPACE, $id, false, 'synthetic-approver');
		$overrides = $this->overrideService();
		// alloc:1 and document 1 were read by the approved run; 'distinct' changes no counting.
		$event = $overrides->save(self::SPACE, 'event', 'alloc:1', null, null, 'distinct', null, 'x');
		$document = $overrides->save(self::SPACE, 'document', '1', null, null, 'distinct', null, 'x');
		self::assertSame(['distinct', 'distinct'], [$event['treatment'], $document['treatment']]);
		// Replacing it with anything that counts is refused; removing it is fine.
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'event', 'alloc:1', null, null,
			'ignore', null, 'x'));
		// Replacing a counting override (journal:3's customer) by 'distinct' would drop the customer: refused.
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'event', 'journal:3', null, null,
			'distinct', null, 'x'));
		$overrides->delete(self::SPACE, $event['id']);
		$overrides->delete(self::SPACE, $document['id']);
		self::assertSame([1], array_column($this->tables['lfcp_overrides'], 'id'));
	}

	public function testCompetenceOfAnApprovedMonthCannotMove(): void {
		// Document 2 is a draft due in April (an excluded line, not read); journal:56 is booked in April but
		// was moved to June before the approval; journal:57 has an override into April that was not read.
		$this->documents[] = C::document(2, 'invoice', C::SERVICES, '2026-04-20', 10000, 0, 'draft');
		$this->events[] = C::event('journal:56', '2026-04-21', 'in', 10000, null, C::OTHER_INCOME);
		$this->overrideRow(2, 'event', 'journal:56', ['competence' => '2026-06']);
		$service = $this->service();
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('calculated', $run['run']['status'], json_encode($run['run']['blockers']));
		$service->approve(self::SPACE, $run['run']['id'], false, 'synthetic-approver');
		$this->overrideRow(3, 'event', 'journal:57', ['competence' => '2026-04']);
		$overrides = $this->overrideService();
		// A draft is not read, but its effective (due) month is the approved revenue month: a field that
		// would make it count there (include_pending, a discount) is refused although its competence stays.
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'document', '2', null, null,
			'include_pending', null, 'x'));
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'document', '2', null, '7',
			null, null, 'x'));
		self::assertSame([1, 2, 3], array_column($this->tables['lfcp_overrides'], 'id'));
		// Its natural month is the approved revenue month: no competence may take it out.
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'document', '2', '2026-06', null,
			null, null, 'x'));
		// journal:56 would return to April (its booking month) when cleared or moved again.
		$this->expectDomain('competence_closed', fn () => $overrides->delete(self::SPACE, 2));
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'event', 'journal:56', null, '5',
			null, null, 'x'));
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'event', 'journal:56', '2026-07',
			null, null, null, 'x'));
		// Unchanged competence: other fields may change.
		self::assertSame('5', $overrides->save(self::SPACE, 'event', 'journal:56', '2026-06', '5', null, null, 'x')['discountPercent']);
		// journal:57's old effective month is the approved one.
		$this->expectDomain('competence_closed', fn () => $overrides->delete(self::SPACE, 3));
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'event', 'journal:57', '2026-06',
			null, null, null, 'x'));
	}

	public function testDocumentOverridesOfAnOpenMonthStayAllowed(): void {
		// Document 3 is an unpaid invoice due in June, a month no approved run reads.
		$this->documents[] = C::document(3, 'invoice', C::SERVICES, '2026-06-20', 10000, 0, 'issued');
		$service = $this->service();
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		$service->approve(self::SPACE, $run['run']['id'], false, 'synthetic-approver');
		$overrides = $this->overrideService();
		self::assertSame('include_pending', $overrides->save(self::SPACE, 'document', '3', null, null, 'include_pending',
			null, 'x')['treatment']);
		// Moving it into the approved revenue month is refused; between open months it is fine.
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'document', '3', '2026-04', null,
			null, null, 'x'));
		self::assertSame('2026-07', $overrides->save(self::SPACE, 'document', '3', '2026-07', null, null, null, 'x')['competence']);
	}

	public function testDocumentCompetenceMovesItsPaymentsWithoutReopeningAnApprovedMonth(): void {
		// Invoice 4 is due in February with the custom field competence March; its payment, booked in
		// the approved revenue month April, counts in March. Invoice 5 is due in February with the custom
		// field competence April; its payment, booked in May, counts in April.
		$this->documents[] = C::document(4, 'invoice', C::SERVICES, '2026-02-20', 100000, 0, 'paid', 100000);
		$this->documents[] = C::document(5, 'invoice', C::SERVICES, '2026-02-21', 200000, 0, 'paid', 200000);
		$this->events[] = C::event('alloc:4', '2026-04-06', 'in', 100000, 4);
		$this->events[] = C::event('alloc:5', '2026-05-06', 'in', 200000, 5);
		$this->customFields['invoice'] = [4 => ['transaction_of_month' => '2026-03'],
			5 => ['transaction_of_month' => '2026-04']];
		$service = $this->service();
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('calculated', $run['run']['status'], json_encode($run['run']['blockers']));
		self::assertSame('2200000', self::indicators($run)['total_receipts']);
		$lines = array_column($run['lines'], null, 'key');
		self::assertSame('receipt', $lines['document:5']['kind']);
		self::assertArrayNotHasKey('document:4', $lines);
		$service->approve(self::SPACE, $run['run']['id'], false, 'synthetic-approver');
		$overrides = $this->overrideService();
		// Invoice 5's payment is a line of the approved run: its document's competence cannot move.
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'document', '5', '2026-02',
			null, null, null, 'x'));
		// Invoice 4's explicit competence February moves its payment to February with the document; the
		// payment never falls back to its booking month, the approved April.
		self::assertSame('2026-02', $overrides->save(self::SPACE, 'document', '4', '2026-02', null, null, null,
			'x')['competence']);
		$again = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager');
		self::assertFalse($again['created']);
		self::assertSame($run['run']['id'], $again['run']['run']['id']);
		self::assertSame('approved', $again['run']['run']['status']);
	}

	public function testEventMonthScanIsBoundedAndReadsOnce(): void {
		$service = $this->service();
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		$service->approve(self::SPACE, $run['run']['id'], false, 'synthetic-approver');
		// A late entry booked in the approved revenue month April, already moved to May (before this slice's rules).
		$this->events[] = C::event('journal:60', '2026-04-25', 'in', 10000, null, C::OTHER_INCOME);
		$this->overrideRow(5, 'event', 'journal:60', ['competence' => '2026-05']);
		$overrides = $this->overrideService();
		$this->cashEventCalls = 0;
		// May -> June scans February..September (only April is approved) in one read and finds its booking month.
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'event', 'journal:60', '2026-06',
			null, null, null, 'x'));
		self::assertSame(1, $this->cashEventCalls);
		// An event moved far from any approved month is not read at all.
		$this->cashEventCalls = 0;
		self::assertSame('2026-10', $overrides->save(self::SPACE, 'event', 'journal:61', '2026-10', null, null, null, 'x')['competence']);
		self::assertSame(0, $this->cashEventCalls);
	}

	public function testClearingADocumentCompetenceCannotMoveItsPaymentIntoAnApprovedMonth(): void {
		// Invoice 6 is due in February without a custom field; its payment is booked in April. The
		// document's explicit competence March makes the payment count in March, not in April.
		$this->documents[] = C::document(6, 'invoice', C::SERVICES, '2026-02-20', 100000, 0, 'paid', 100000);
		$this->events[] = C::event('alloc:6', '2026-04-08', 'in', 100000, 6);
		$this->overrideRow(6, 'document', '6', ['competence' => '2026-03']);
		$service = $this->service();
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('calculated', $run['run']['status'], json_encode($run['run']['blockers']));
		self::assertSame('2000000', self::indicators($run)['total_receipts']);
		self::assertArrayNotHasKey('document:6', array_column($run['lines'], null, 'key'));
		$service->approve(self::SPACE, $run['run']['id'], false, 'synthetic-approver');
		$overrides = $this->overrideService();
		// Without the document's competence the payment would count in its booking month, the approved
		// April, which never had a line for it: deleting or clearing the competence is refused.
		$this->expectDomain('competence_closed', fn () => $overrides->delete(self::SPACE, 6));
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'document', '6', null, '5',
			null, null, 'x'));
		self::assertSame([1, 6], array_column($this->tables['lfcp_overrides'], 'id'));
		self::assertSame('2026-03', $this->tables['lfcp_overrides'][1]['competence']);
		// Moving it between open months keeps the payment out of April.
		self::assertSame('2026-02', $overrides->save(self::SPACE, 'document', '6', '2026-02', null, null, null,
			'x')['competence']);
		$this->expectDomain('competence_closed', fn () => $overrides->delete(self::SPACE, 6));
		// A document custom field competence of an open month takes the payment there: clearing is fine.
		$this->customFields['invoice'] = [6 => ['transaction_of_month' => '2026-03']];
		$overrides->delete(self::SPACE, 6);
		self::assertSame([1], array_column($this->tables['lfcp_overrides'], 'id'));
	}

	public function testClearingAnEventCompetenceCannotMoveItIntoAnApprovedMonth(): void {
		$service = $this->service();
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		$service->approve(self::SPACE, $run['run']['id'], false, 'synthetic-approver');
		// Late entries: invoice 7 (due March, custom field competence April) paid by alloc:7 booked in May
		// and moved to May; journal:62 booked in May with the journal custom field competence April and
		// moved to May; invoice 8 (due June) paid by alloc:8 booked in June and moved to July.
		$this->documents[] = C::document(7, 'invoice', C::SERVICES, '2026-03-20', 100000, 0, 'paid', 100000);
		$this->documents[] = C::document(8, 'invoice', C::SERVICES, '2026-06-20', 100000, 0, 'paid', 100000);
		$this->events[] = C::event('alloc:7', '2026-05-12', 'in', 100000, 7);
		$this->events[] = C::event('journal:62', '2026-05-10', 'in', 10000, null, C::OTHER_INCOME);
		$this->events[] = C::event('alloc:8', '2026-06-10', 'in', 100000, 8);
		$this->customFields['invoice'] = [7 => ['transaction_of_month' => '2026-04']];
		$this->customFields['journal'] = [62 => ['transaction_of_month' => '2026-04']];
		$this->overrideRow(7, 'event', 'alloc:7', ['competence' => '2026-05']);
		$this->overrideRow(8, 'event', 'journal:62', ['competence' => '2026-05']);
		$this->overrideRow(9, 'event', 'alloc:8', ['competence' => '2026-07']);
		$overrides = $this->overrideService();
		// Cleared, alloc:7 counts in its document's competence, the approved April.
		$this->expectDomain('competence_closed', fn () => $overrides->delete(self::SPACE, 7));
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'event', 'alloc:7', null, '5',
			null, null, 'x'));
		// Cleared, journal:62 counts in its journal's custom field competence, the approved April.
		$this->expectDomain('competence_closed', fn () => $overrides->delete(self::SPACE, 8));
		self::assertSame([1, 7, 8, 9], array_column($this->tables['lfcp_overrides'], 'id'));
		// Cleared, alloc:8 counts in its booking month June, an open month; the scan is one read.
		$this->cashEventCalls = 0;
		$overrides->delete(self::SPACE, 9);
		self::assertSame(1, $this->cashEventCalls);
		self::assertSame([1, 7, 8], array_column($this->tables['lfcp_overrides'], 'id'));
	}

	public function testClearingAFarEventCompetenceCannotMoveItIntoItsApprovedBookingMonth(): void {
		// journal:63 is booked in April but moved to October before the approval: the approved April
		// run never had a line for it. October is far from April (outside three months).
		$this->events[] = C::event('journal:63', '2026-04-22', 'in', 10000, null, C::OTHER_INCOME);
		$this->overrideRow(10, 'event', 'journal:63', ['competence' => '2026-10']);
		$service = $this->service();
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('calculated', $run['run']['status'], json_encode($run['run']['blockers']));
		self::assertArrayNotHasKey('journal:63', array_column($run['lines'], null, 'key'));
		$service->approve(self::SPACE, $run['run']['id'], false, 'synthetic-approver');
		$overrides = $this->overrideService();
		// Cleared, it would count in its booking month, the approved April.
		$this->expectDomain('competence_closed', fn () => $overrides->delete(self::SPACE, 10));
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'event', 'journal:63', null, '5',
			null, null, 'x'));
		// Moving it between open months stays allowed.
		self::assertSame('2026-11', $overrides->save(self::SPACE, 'event', 'journal:63', '2026-11', null, null, null,
			'x')['competence']);
		self::assertSame([1, 10], array_column($this->tables['lfcp_overrides'], 'id'));
	}

	public function testMovingADocumentCompetenceFarThenClearingItCannotMoveItsPaymentIntoAnApprovedMonth(): void {
		// Invoice 9 is due in September without a custom field; its payment is booked in April. The
		// document's explicit competence March makes the payment count in March, not in April.
		$this->documents[] = C::document(9, 'invoice', C::SERVICES, '2026-09-20', 100000, 0, 'paid', 100000);
		$this->events[] = C::event('alloc:9', '2026-04-09', 'in', 100000, 9);
		$this->overrideRow(11, 'document', '9', ['competence' => '2026-03']);
		$service = $this->service();
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('calculated', $run['run']['status'], json_encode($run['run']['blockers']));
		self::assertArrayNotHasKey('document:9', array_column($run['lines'], null, 'key'));
		$service->approve(self::SPACE, $run['run']['id'], false, 'synthetic-approver');
		$overrides = $this->overrideService();
		// Moving it to September (an open month, far from April) keeps the payment out of April.
		self::assertSame('2026-09', $overrides->save(self::SPACE, 'document', '9', '2026-09', null, null, null,
			'x')['competence']);
		// Cleared, the payment would count in its booking month, the approved April.
		$this->expectDomain('competence_closed', fn () => $overrides->delete(self::SPACE, 11));
		$this->expectDomain('competence_closed', fn () => $overrides->save(self::SPACE, 'document', '9', null, '5',
			null, null, 'x'));
		self::assertSame([1, 11], array_column($this->tables['lfcp_overrides'], 'id'));
		self::assertSame('2026-09', $this->tables['lfcp_overrides'][1]['competence']);
	}

	public function testOverrideSavedBeforeTheApprovalLockIsInputsChanged(): void {
		$service = $this->service();
		$id = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		// An override is committed between the assembly and the approval's workspace lock.
		$this->whenLocked(RunRepository::SPACE_LOCK, function (): void {
			$this->overrideRow(9, 'event', 'journal:2', ['discount_percent' => '5']);
		});
		$this->expectDomain('inputs_changed', fn () => $service->approve(self::SPACE, $id, false, 'x'));
		self::assertSame('calculated', $service->get(self::SPACE, $id)['run']['status']);
	}

	public function testGuardRowCreatedConcurrentlyIsNotAConflict(): void {
		$service = $this->service();
		$id = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		$this->tables['lfcp_closings'] = [];
		// Another writer creates the guard rows right before our insert-if-missing.
		$this->onWrite = function (array $write): ?int {
			if ($write['op'] === 'insertIgnore') {
				$this->tables['lfcp_closings'][] = ['space_id' => self::SPACE, 'competence' => $write['values']['competence'],
					'approved_run_id' => null, 'version' => 3];
			}
			return null;
		};
		self::assertSame('approved', $service->approve(self::SPACE, $id, false, 'x')['run']['status']);
		self::assertCount(2, $this->tables['lfcp_closings']);
	}

	public function testDeadlockAndLockWaitTimeoutAreConcurrentChange(): void {
		foreach ([\OCP\DB\Exception::REASON_DEADLOCK, \OCP\DB\Exception::REASON_LOCK_WAIT_TIMEOUT] as $reason) {
			$this->setUp();
			$service = $this->service();
			$id = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
			$this->onWrite = static function (array $write) use ($reason): ?int {
				if ($write['table'] === 'lfcp_closings' && $write['op'] === 'update') {
					throw new class('synthetic lock failure', $reason) extends \OCP\DB\Exception {
						public function __construct(string $message, private int $reason) {
							parent::__construct($message);
						}

						public function getReason(): ?int {
							return $this->reason;
						}
					};
				}
				return null;
			};
			$this->expectDomain('concurrent_change', fn () => $service->approve(self::SPACE, $id, false, 'x'));
			self::assertSame('calculated', $service->get(self::SPACE, $id)['run']['status']);
			$this->onWrite = null;
		}
	}

	public function testReplayOfASupersededImportReportsItsStatus(): void {
		$service = $this->service();
		$import = $this->importer();
		$closings = [['competence' => self::WORKED,
			'members' => [['memberId' => 1, 'hours' => '10', 'production' => '100', 'net' => '90']]]];
		$imported = $import->import(self::SPACE, 'coop-na-mao', $closings, null, null, null, 'x')['result']['closings'][0];
		self::assertSame([false, 'approved'], [$imported['replayed'], $imported['status']]);
		$id = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		$service->approve(self::SPACE, $id, true, 'synthetic-approver');
		$replay = $import->import(self::SPACE, 'coop-na-mao', $closings, null, null, null, 'x');
		self::assertFalse($replay['created']);
		self::assertSame([[$imported['runId'], true, 'superseded']], array_map(static fn (array $c): array =>
			[$c['runId'], $c['replayed'], $c['status']], $replay['result']['closings']));
	}

	public function testImportedAppropriationIsNeverDistributedAgain(): void {
		$service = $this->service();
		$import = $this->importer();
		// February closed elsewhere and already distributed 15000.00 of invoice 1 (face 20000.00).
		$import->import(self::SPACE, 'coop-na-mao', [['competence' => '2026-02',
			'members' => [['memberId' => 1, 'hours' => '10', 'production' => '100', 'net' => '90']],
			'appropriations' => [['documentId' => 1, 'cents' => 1500000]]]], null, null, null, 'x');
		self::assertSame(['document:1' => 1500000], $this->repository->appropriated(self::SPACE, self::WORKED));
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('500000', self::indicators($run)['total_receipts']);
	}

	public function testAppropriationAboveTheFaceExcludesWithAWarning(): void {
		$service = $this->service();
		// February's imported closing distributed more than invoice 1's face (20000.00), and a standalone journal.
		$this->importer()->import(self::SPACE, 'coop-na-mao', [['competence' => '2026-02',
			'members' => [['memberId' => 1, 'hours' => '10', 'production' => '100', 'net' => '90']],
			'appropriations' => [['documentId' => 1, 'cents' => 2000001], ['eventKey' => 'journal:77', 'cents' => 100]]]],
			null, null, null, 'x');
		// The month's other money: a customer receipt journal of 20000.00.
		$this->events[] = C::event('journal:4', '2026-04-15', 'in', 2000000, null, C::SERVICES);
		$this->overrideRow(2, 'event', 'journal:4', ['customer_contact_id' => C::CUSTOMER]);
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('calculated', $run['run']['status'], json_encode($run['run']['blockers']));
		self::assertSame([['code' => 'over_appropriated_prior', 'reference' => 'document:1']], $run['run']['warnings']);
		self::assertSame('2000000', self::indicators($run)['total_receipts']);
		$line = array_values(array_filter($run['lines'], static fn (array $l): bool => $l['key'] === 'document:1'))[0];
		self::assertSame(['excluded', 'already_appropriated'], [$line['kind'], $line['detail']['reason']]);
		// The imported appropriation line of journal:77 is read by an approved run.
		$this->expectDomain('competence_closed', fn () => $this->overrideService()->save(self::SPACE, 'event', 'journal:77',
			null, '5', null, null, 'x'));
	}

	/** Publication settings whose FRRA is paid in $month (May: the worked March settles the year). */
	private function frraPaidIn(int $month): void {
		$this->tables['lfcp_settings'][0] += ['pub_inss_contact_id' => 900, 'pub_irpf_contact_id' => 901,
			'pub_production_category_id' => 11, 'pub_frra_category_id' => 33, 'pub_tax_category_id' => 38,
			'pub_payment_business_days' => 5, 'pub_country' => 'BR', 'pub_prefixes' => '["PDC_","FRRA_","INSS_","IRRF_"]',
			'pub_updated_by' => 'synthetic-manager', 'pub_updated_at' => 1767225600];
		$this->tables['lfcp_settings'][0]['pub_frra_payment_month'] = $month;
	}

	/** An approved calculated run of an earlier month whose statements kept these FRRA reserves. */
	private function approvedRun(int $id, string $competence, array $frra): void {
		$this->tables['lfcp_runs'][] = ['id' => $id, 'space_id' => self::SPACE, 'competence' => $competence,
			'revenue_competence' => AnnualFrra::shift($competence, 1),
			'source' => 'calculated', 'status' => 'approved', 'input_hash' => str_repeat('0', 64), 'created_by' => 'x',
			'created_at' => 1767225600];
		foreach ($frra as $memberId => [$taxId, $cents]) {
			$this->tables['lfcp_run_members'][] = ['id' => $id * 100 + $memberId, 'run_id' => $id, 'space_id' => self::SPACE,
				'member_id' => $memberId, 'tax_id' => $taxId, 'production_cents' => $cents * 12, 'frra_cents' => $cents,
				'discounts_cents' => 0, 'net_cents' => $cents * 11];
		}
	}

	public function testTheFrraSettlementMonthReleasesTheYearsReserve(): void {
		$this->frraPaidIn(5);
		$service = $this->service();
		$this->approvedRun(900, '2025-11', [1 => [self::CPF, 7000], 3 => ['52998224725', 3000], 2 => [self::CNPJ, 0]]);
		$imported = $this->importer()->import(self::SPACE, 'coop-na-mao', [
			['competence' => '2025-12', 'members' => [
				['memberId' => 1, 'hours' => '10', 'production' => '1200', 'net' => '900', 'frra' => '100'],
				['memberId' => 2, 'hours' => '1', 'production' => '10', 'net' => '10']]],
			['competence' => '2026-01', 'members' => [
				['memberId' => 1, 'hours' => '10', 'production' => '1200', 'net' => '900', 'frra' => '50.50']]],
			// A closing imported without the FRRA column releases nothing.
			['competence' => '2026-02', 'members' => [
				['memberId' => 1, 'hours' => '10', 'production' => '1200', 'net' => '900']]],
		], null, null, null, 'x')['result']['closings'];
		$run = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('calculated', $run['run']['status'], json_encode($run['run']['blockers']));
		$warnings = array_map(static fn (array $w): string => $w['code'] . ':' . $w['reference'], $run['run']['warnings']);
		self::assertSame(['frra_source_missing:2025-04', 'frra_source_missing:2025-05', 'frra_source_missing:2025-06',
			'frra_source_missing:2025-07', 'frra_source_missing:2025-08', 'frra_source_missing:2025-09',
			'frra_source_missing:2025-10', 'frra_source_without_reserve:2026-02', 'frra_member_not_settled:3'], $warnings);
		$release = array_values(array_filter($run['lines'], static fn (array $l): bool => $l['kind'] === 'frra_release'));
		self::assertSame(['frra:900:1', 'frra:' . $imported[0]['runId'] . ':1', 'frra:' . $imported[1]['runId'] . ':1'],
			array_column($release, 'key'));
		self::assertSame([7000, 10000, 5050], array_column($release, 'amountCents'));
		self::assertSame([1, 1, 1], array_column($release, 'memberId'));
		self::assertSame(['2025-12', 'calculated'], [$release[0]['detail']['revenueCompetence'], $release[0]['detail']['source']]);
		self::assertSame('imported', $release[1]['detail']['source']);

		$members = self::members($run);
		$cpf = $members[1];
		self::assertSame(22050 + $cpf['frraCents'], $cpf['annualFrraCents']);
		// Legacy Values::applyAnnualFrra: taxed with the production by the tables of the payment month.
		$expected = (new MemberSettlement())->settle(new SettlementInput(taxId: self::CPF,
			baseCents: $cpf['productionCents'], workYear: 2026, workMonth: 3, dependents: 1,
			annualFrraPaymentCents: $cpf['annualFrraCents'], capitalDeductionCents: 5000, taxYear: 2026, taxMonth: 5));
		self::assertSame([$expected->frraCents, $expected->grossCents, $expected->taxableGrossCents, $expected->inssCents,
			$expected->irpfCents, $expected->netCents, 2026, 5], [$cpf['frraCents'], $cpf['grossCents'], $cpf['taxableCents'],
			$cpf['inssCents'], $cpf['irpfCents'], $cpf['netCents'], $cpf['taxYear'], $cpf['taxMonth']]);
		self::assertSame($cpf['grossCents'] + $cpf['annualFrraCents'], $cpf['taxableCents']);
		self::assertSame($cpf['grossCents'] + $cpf['annualFrraCents'] - $cpf['inssCents'] - $cpf['irpfCents']
			+ $cpf['allowanceCents'] - 5000, $cpf['netCents']);
		self::assertSame($cpf['productionCents'] + $cpf['annualFrraCents'] - $cpf['netCents'], $cpf['discountsCents']);
		// The distribution, allowance and own reserve are those of the month without the release.
		self::assertSame($cpf['productionCents'] - $cpf['allowanceCents'] - $cpf['frraCents'], $cpf['grossCents']);
		// A legal entity has no FRRA to release.
		self::assertNull($members[2]['annualFrraCents']);
		self::assertSame((string)$cpf['annualFrraCents'], self::indicators($run)['frra_release_total']);
		self::assertArrayHasKey('annual_frra', $run['memberFormulas']);

		$approved = $service->approve(self::SPACE, $run['run']['id'], false, 'synthetic-approver');
		self::assertSame('approved', $approved['run']['status']);
	}

	public function testTheFrraSettlementMonthKeepsTheMemberDeductionsOnTheNetOnly(): void {
		$this->frraPaidIn(5);
		$this->approvedRun(900, '2025-11', [1 => [self::CPF, 7000], 2 => [self::CNPJ, 0]]);
		$baseline = self::members($this->service()->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'])[1];
		self::assertSame(7000 + $baseline['frraCents'], $baseline['annualFrraCents']);
		$this->extraCategories = [60 => ['kind' => 'expense', 'parentId' => null], 61 => ['kind' => 'expense', 'parentId' => null]];
		$this->tables['lfcp_settings'][0]['liquid_discount_category_ids'] = json_encode([60]);
		$this->tables['lfcp_settings'][0]['member_advance_category_ids'] = json_encode([61]);
		$this->documents[] = C::document(10, 'bill', 60, '2026-04-08', 12000, 0, 'issued', 0, 0, 500);
		$this->documents[] = C::document(11, 'bill', 61, '2026-04-09', 30000, 0, 'paid', 30000, 0, 500);
		$this->events[] = C::event('alloc:11', '2026-04-09', 'out', 30000, 11);
		$run = $this->service()->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('calculated', $run['run']['status'], json_encode($run['run']['blockers']));
		$cpf = self::members($run)[1];
		// The release and its taxation (payment month tables) do not see the deductions.
		foreach (['productionCents', 'grossCents', 'annualFrraCents', 'taxableCents', 'inssCents', 'irpfCents',
			'allowanceCents', 'taxYear', 'taxMonth'] as $key) {
			self::assertSame($baseline[$key], $cpf[$key], $key);
		}
		self::assertSame([12000, 30000, 5000 + 42000], [$cpf['liquidDiscountCents'], $cpf['advancesCents'],
			$cpf['otherDiscountsCents']]);
		self::assertSame($baseline['netCents'] - 42000, $cpf['netCents']);
		self::assertSame($cpf['grossCents'] + $cpf['annualFrraCents'] - $cpf['inssCents'] - $cpf['irpfCents']
			+ $cpf['allowanceCents'] - $cpf['otherDiscountsCents'], $cpf['netCents']);
		self::assertSame($cpf['productionCents'] + $cpf['annualFrraCents'] - $cpf['netCents'], $cpf['discountsCents']);
	}

	public function testTheSettlementApprovalReadsTheYearAgain(): void {
		$this->frraPaidIn(5);
		$service = $this->service();
		$id = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		// A month of the FRRA year approved after the calculation changes the release.
		$this->importer()->import(self::SPACE, 'coop-na-mao', [['competence' => '2025-10',
			'members' => [['memberId' => 1, 'hours' => '10', 'production' => '1200', 'net' => '900', 'frra' => '100']]]],
			null, null, null, 'x');
		$this->expectDomain('inputs_changed', fn () => $service->approve(self::SPACE, $id, false, 'x'));
		// Another FRRA month: not a settlement any more, a new calculation.
		$this->frraPaidIn(12);
		$next = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager');
		self::assertTrue($next['created']);
		self::assertNull(self::members($next['run'])[1]['annualFrraCents']);
		self::assertSame([], array_filter($next['run']['lines'], static fn (array $l): bool => $l['kind'] === 'frra_release'));
	}

	public function testAReserveOfASettledYearIsRefused(): void {
		// FRRA paid in June: April settles the year March belongs to.
		$this->frraPaidIn(6);
		$service = $this->service();
		$id = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run']['run']['id'];
		$this->importer()->import(self::SPACE, 'coop-na-mao', [['competence' => '2026-04',
			'members' => [['memberId' => 1, 'hours' => '10', 'production' => '1200', 'net' => '900']]]], null, null, null, 'x');
		$this->expectDomain('frra_year_settled', fn () => $service->approve(self::SPACE, $id, false, 'x'));
		self::assertSame('calculated', $service->get(self::SPACE, $id)['run']['status']);
	}

	/**
	 * Input hashes and stored results pinned from the module before the
	 * revenue distribution model became a provider: runs calculated by
	 * earlier versions keep matching their inputs (no spurious
	 * inputs_changed) and the model stores the same memory, lines and
	 * statements. Covers overrides, the internal client and the revenue
	 * filter, custom fields with a sector contact, an include_pending draft,
	 * member deductions, the annual FRRA settlement month and both kinds of
	 * blocked run.
	 */
	public function testHashesAndResultsMatchTheRunsOfEarlierVersions(): void {
		$fingerprint = static fn (array $detail): array => [$detail['run']['inputHash'], $detail['run']['kernelVersion'],
			hash('sha256', json_encode([$detail['run']['status'], $detail['run']['blockers'], $detail['run']['warnings'],
				$detail['indicators'], $detail['lines'], $detail['members'], $detail['memberFormulas']], JSON_THROW_ON_ERROR))];
		$statuses = [];
		$runs = [];
		$calculate = function () use ($fingerprint, &$statuses, &$runs): array {
			$detail = $this->service()->calculate(self::SPACE, self::WORKED, 'x')['run'];
			$statuses[] = $detail['run']['status'];
			$runs[] = $detail;
			return $fingerprint($detail);
		};
		$pins = [];
		$pins['base'] = $calculate();

		// Custom fields: invoice 2 moved into April, income journal 5 named to a customer by tax id and sector.
		$this->documents[] = C::document(2, 'invoice', C::SERVICES, '2026-03-20', 100000, 0, 'paid');
		$this->customFields['invoice'] = [2 => ['transaction_of_month' => '2026-04']];
		$this->events[] = C::event('journal:5', '2026-04-14', 'in', 40000, null, C::SERVICES);
		$this->customFields['journal'] = [5 => ['customer_cnpj' => '11222333000181', 'sector' => 'north']];
		$this->tables['lfcp_sector_contacts'] = [['id' => 1, 'space_id' => self::SPACE, 'tax_id' => '11222333000181',
			'sector' => 'north', 'contact_id' => C::CUSTOMER, 'updated_by' => 'synthetic-manager', 'updated_at' => 1767225600]];
		// A draft invoice of April counted because it is marked include_pending.
		$this->documents[] = C::document(3, 'invoice', C::SERVICES, '2026-04-25', 60000, 0, 'draft');
		$this->tables['lfcp_overrides'][] = ['id' => 2, 'space_id' => self::SPACE, 'entity_kind' => 'document',
			'entity_key' => '3', 'competence' => null, 'discount_percent' => null, 'treatment' => 'include_pending',
			'customer_contact_id' => null, 'updated_by' => 'synthetic-manager', 'updated_at' => 1767225600];
		$pins['fields'] = $calculate();

		// Member deductions: a liquid discount and advances.
		$this->extraCategories = [60 => ['kind' => 'expense', 'parentId' => null], 61 => ['kind' => 'expense', 'parentId' => null]];
		$this->tables['lfcp_settings'][0]['liquid_discount_category_ids'] = json_encode([60]);
		$this->tables['lfcp_settings'][0]['member_advance_category_ids'] = json_encode([61]);
		$this->documents[] = C::document(10, 'bill', 60, '2026-04-08', 12000, 0, 'issued', 0, 0, 500);
		$this->documents[] = C::document(11, 'bill', 61, '2026-04-09', 30000, 0, 'paid', 30000, 0, 500);
		$this->documents[] = C::document(12, 'bill', 61, '2026-04-10', 7000, 0, 'paid', 7000, 0, 501);
		$this->events[] = C::event('alloc:11', '2026-04-09', 'out', 30000, 11);
		$pins['deductions'] = $calculate();

		// The annual FRRA settlement month (FRRA paid in May).
		$this->frraPaidIn(5);
		$this->approvedRun(900, '2025-11', [1 => [self::CPF, 7000], 2 => [self::CNPJ, 0]]);
		$pins['settlement'] = $calculate();

		// Blocked by an input (customer cost without customer) and by the kernel (costs above receipts).
		$this->setUp();
		$this->tables['lfcp_overrides'] = [];
		$pins['inputBlocked'] = $calculate();
		$this->setUp();
		$this->events[2] = C::event('journal:3', '2026-04-12', 'out', 2500000, null, C::COSTS);
		$pins['kernelBlocked'] = $calculate();
		self::assertSame(['calculated', 'calculated', 'calculated', 'calculated', 'blocked', 'blocked'], $statuses,
			json_encode(array_map(static fn (array $r): array => $r['run']['blockers'], $runs)));
		// The scenarios read what they set up.
		$fields = array_column($runs[1]['lines'], null, 'key');
		self::assertSame(['receipt', C::CUSTOMER, 'sector_mapping'], [$fields['journal:5']['kind'],
			$fields['journal:5']['contactId'], $fields['journal:5']['detail']['adjustments'][0]['source']]);
		self::assertSame(['receipt', 60000], [$fields['document-pending:3']['kind'], $fields['document-pending:3']['amountCents']]);
		self::assertSame('custom_field', $fields['document-paid:2']['detail']['adjustments'][0]['source']);
		self::assertNotSame('0', self::indicators($runs[2])['advances_total']);
		self::assertNotNull(self::members($runs[3])[1]['annualFrraCents']);
		self::assertSame(self::PINS, $pins);
	}

	private const PINS = [
		'base' => ['8c8d211ee93ccaaff984e1496d796fdacc682bc5780edafb3410bad2e8b63679', 'lfcp-kernel-1',
			'8ee7d04ee0a7290928f48737100dcfefcfcedb6673df30e3b36abe4386a82c58'],
		'fields' => ['d87cdb28bf6722396a9895bd315553f1d4fe186a239dd00287d015619443284c', 'lfcp-kernel-1',
			'2e1546d8c0cd59e10b699c5d753382b4bc4fb745e8dc9ae0bbab4a0f052b11e6'],
		'deductions' => ['d46303e0e2ad52c57ff00f29584d90ff0c1f11f080daba54efed48685c6ea72f', 'lfcp-kernel-1',
			'0d0db12c16b3fe8890cae84e4e77178eb4a9de1ff9f246935c5ffd54abc231a3'],
		'settlement' => ['63f3180d38d6f4a91730253293396014c30db22bb55fb92cb6b3e533c215954a', 'lfcp-kernel-1',
			'5d3033fb44ee86387545de9d7a6e3f66efb1abc77e04790ba97858a91af45bb3'],
		'inputBlocked' => ['eb8708adb724093e615c46cfce80219ee1ec880a7bc82b83aa0471afda913483', 'lfcp-kernel-1',
			'94b0d0869552ffa0bdfedf52df525c89f5437d56383a5431ca186b1f93cc4497'],
		'kernelBlocked' => ['ef61e621a284f1076977a9264d9509fd891be2e68af6f6db8774acecf889cf5b', 'lfcp-kernel-1',
			'39eecd54443fa805f84899519484bfec22d5d4dbd0e478f71b773b22dfb9015c'],
	];

	private function expectDomain(string $code, callable $call): void {
		try {
			$call();
			self::fail('expected ' . $code);
		} catch (DomainException $e) {
			self::assertSame($code, $e->getMessage());
		}
	}
}
