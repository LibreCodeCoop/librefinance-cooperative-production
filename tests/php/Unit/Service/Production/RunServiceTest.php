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
use OCA\LibreFinanceCooperativeProduction\Service\CustomerMappingService;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\Kimai\KimaiClient;
use OCA\LibreFinanceCooperativeProduction\Service\KimaiSettingsService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\HistoricalClosingService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\InputAssembler;
use OCA\LibreFinanceCooperativeProduction\Service\Production\OverrideService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunService;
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
		$finance->method('categoryTree')->willReturnCallback(static function (): array {
			$categories = [];
			foreach (C::categories() as $id => $c) {
				$categories[] = ['id' => $id, 'code' => 'C' . $id, 'name' => 'Synthetic ' . $id, 'kind' => $c['kind'],
					'parentId' => $c['parentId'], 'active' => true];
			}
			return ['categories' => $categories, 'nextAfterId' => null];
		});
		$finance->method('cashEvents')->willReturnCallback(fn (int $space, string $module, string $from, string $through): array => [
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
		$assembler = new InputAssembler($finance, $settings, new OverrideService($db, $finance, $time), $members,
			$this->hours, $this->repository);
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
		self::assertSame($cpf['productionCents'] - $cpf['netCents'], $cpf['discountsCents']);
		self::assertSame([2026, 3], [$cpf['taxYear'], $cpf['taxMonth']]);
		$cnpj = $members[2];
		self::assertSame([0, 0, $cnpj['productionCents']], [$cnpj['inssCents'], $cnpj['irpfCents'], $cnpj['netCents']]);
		// Surplus goes to the members with hours on the internal customer only.
		self::assertSame(0, $cnpj['surplusCents']);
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

	private function expectDomain(string $code, callable $call): void {
		try {
			$call();
			self::fail('expected ' . $code);
		} catch (DomainException $e) {
			self::assertSame($code, $e->getMessage());
		}
	}
}
