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
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\MemberSettlement;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\SettlementInput;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\SettlementPolicy;
use OCA\LibreFinanceCooperativeProduction\Service\CustomerMappingService;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\Kimai\KimaiClient;
use OCA\LibreFinanceCooperativeProduction\Service\KimaiSettingsService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\InputAssembler;
use OCA\LibreFinanceCooperativeProduction\Service\Production\OverrideService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProductionEntryService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunService;
use OCA\LibreFinanceCooperativeProduction\Service\SectorContactService;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Production\ValuedEntriesTest;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClientService;
use OCP\Security\ICredentialsManager;

/**
 * Runs of a workspace with the production model valued_entries: production =
 * sum of the valued entries, settled like a distributed base (INSS, IRPF,
 * FRRA, allowance, capital), no revenue read, hours as information only.
 * Synthetic workspace, members and money only.
 */
final class ValuedRunServiceTest extends DatabaseTestCase {
	private const SPACE = 7;
	private const WORKED = '2026-03';
	private const CPF = '12345678909';
	private const CNPJ = '11222333000181';

	/** @var list<int> */
	private array $contacts = [40, 41];
	private ProductionEntryService $entries;
	private RunRepository $repository;

	protected function setUp(): void {
		$version = static fn (int $id, int $member, int $dependents, int $capital, ?string $through = null): array => [
			'id' => $id, 'space_id' => self::SPACE, 'member_id' => $member, 'effective_from' => '2026-01',
			'dependents' => $dependents, 'weight' => '1', 'contracted_hours' => 160, 'active_from' => '2026-01',
			'active_through' => $through, 'capital_deduction_minor' => $capital, 'created_by' => 'synthetic-manager',
			'created_at' => 1767225600];
		$this->tables = [
			'lfcp_settings' => [['space_id' => self::SPACE, 'reference_percent' => '25', 'cap_multiplier' => '2',
				'hours_per_day' => 8, 'frra_divisor' => 12, 'allowance_percent' => '20', 'internal_contact_ids' => '[]',
				'production_category_ids' => '[]', 'payment_day' => null, 'production_model' => 'valued_entries',
				'updated_by' => 'synthetic-manager', 'updated_at' => 1767225600]],
			'lfcp_members' => [
				['id' => 1, 'space_id' => self::SPACE, 'contact_id' => 500, 'tax_id' => self::CPF,
					'created_by' => 'synthetic-manager', 'created_at' => 1767225600],
				['id' => 2, 'space_id' => self::SPACE, 'contact_id' => 501, 'tax_id' => self::CNPJ,
					'created_by' => 'synthetic-manager', 'created_at' => 1767225600],
			],
			'lfcp_member_versions' => [$version(1, 1, 1, 5000), $version(2, 2, 0, 0)],
			// Hours are information only in this model.
			'lfcp_work_hours' => [['id' => 1, 'space_id' => self::SPACE, 'competence' => self::WORKED, 'member_id' => 1,
				'contact_id' => 40, 'seconds' => 36000, 'entry_count' => 3, 'source' => 'kimai', 'batch_id' => 1]],
		];
	}

	private function service(): RunService {
		$db = $this->db();
		$finance = $this->createStub(FinanceApi::class);
		$finance->method('contactsByIds')->willReturnCallback(fn (int $space, string $module, array $ids): array =>
			['contacts' => array_map(static fn (int $id): array => ['id' => $id, 'name' => 'Synthetic', 'kind' => 'customer',
				'taxId' => null, 'active' => true], array_combine(array_intersect($ids, $this->contacts),
				array_intersect($ids, $this->contacts)))]);
		$finance->method('categoryTree')->willReturn(['categories' => [], 'nextAfterId' => null]);
		// The valued model never reads the revenue.
		$finance->method('cashEvents')->willThrowException(new \LogicException('revenue read in the valued model'));
		$finance->method('documents')->willThrowException(new \LogicException('revenue read in the valued model'));
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		$time->method('getDateTime')->willReturn(new DateTime('2026-04-15'));
		$members = new MemberService($db, $finance, $time);
		$settings = new SettingsService($db, $finance, $time);
		$this->repository = new RunRepository($db);
		$hours = new HoursService($db, $finance, $time, $members, new CustomerMappingService($db, $finance, $time),
			new KimaiSettingsService($db, $this->createStub(ICredentialsManager::class), $time),
			new KimaiClient($this->createStub(IClientService::class)), $settings, $this->repository);
		$overrides = new OverrideService($db, $finance, $time, $this->repository);
		$this->entries = new ProductionEntryService($db, $finance, $time, $settings, $this->repository);
		$assembler = new InputAssembler($finance, $settings, $overrides, $members, $hours, $this->repository, $this->entries,
			new SectorContactService($db, $finance, $time, new RunRepository($db)));
		return new RunService($db, $time, $assembler, $this->repository, $overrides);
	}

	private function post(array $entries, string $source = 'source-app', bool $replace = false): void {
		$this->entries->post(self::SPACE, self::WORKED, $source, $entries, $replace, 'synthetic-manager');
	}

	/** @return list<array<string, mixed>> */
	private static function batch(): array {
		return [
			ValuedEntriesTest::entry(['externalKey' => 's1', 'units' => '1', 'unitsKind' => 'shifts', 'amountCents' => 900000,
				'contractRef' => 'contract A']),
			ValuedEntriesTest::entry(['externalKey' => 's2', 'units' => '1', 'unitsKind' => 'shifts', 'amountCents' => 250050,
				'contractRef' => 'contract A']),
			ValuedEntriesTest::entry(['externalKey' => 's3', 'units' => '6', 'unitsKind' => 'hours', 'amountCents' => 90000,
				'contactId' => 41, 'contractRef' => null, 'evidenceRef' => null]),
			ValuedEntriesTest::entry(['externalKey' => 's4', 'memberId' => 2, 'units' => '2', 'unitsKind' => 'shifts',
				'amountCents' => 400000]),
		];
	}

	/** @param array<string, mixed> $detail @return array<string, string> */
	private static function indicators(array $detail): array {
		return array_column($detail['indicators'], 'value', 'key');
	}

	public function testProductionIsTheSumOfTheEntriesSettledAsUsual(): void {
		$service = $this->service();
		$this->post(self::batch());
		$this->post([ValuedEntriesTest::entry(['externalKey' => 'extra-1', 'amountCents' => 10000, 'units' => '1',
			'unitsKind' => 'units', 'contractRef' => null])], 'other-app');
		$result = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager');
		self::assertTrue($result['created']);
		$run = $result['run'];
		self::assertSame('calculated', $run['run']['status'], json_encode($run['run']['blockers']));
		self::assertSame('lfcp-valued-1', $run['run']['kernelVersion']);
		self::assertSame('2026-04', $run['run']['revenueCompetence']);

		$ind = self::indicators($run);
		self::assertSame('1650050', $ind['valued_production_total']);
		self::assertSame('5', $ind['valued_entry_count']);
		self::assertSame('2', $ind['valued_member_count']);
		self::assertSame('10000', $ind['valued_source_total:other-app']);
		self::assertSame('1640050', $ind['valued_source_total:source-app']);
		self::assertSame('36000', $ind['worked_seconds']);
		self::assertSame('1650050', $ind['distributed_total']);
		self::assertSame('5000', $ind['capital_total']);
		self::assertArrayNotHasKey('administrative_fee', $ind);
		self::assertArrayNotHasKey('total_receipts', $ind);
		$formulas = array_column($run['indicators'], 'formula', 'key');
		self::assertSame('sum(lines[valued_entry].amount)', $formulas['valued_production_total']);
		self::assertSame('sum(lines[valued_entry of the source].amount)', $formulas['valued_source_total:source-app']);
		self::assertSame('sum(lines[valued_entry of the member].amount)', $run['memberFormulas']['production']);

		$kinds = array_count_values(array_column($run['lines'], 'kind'));
		self::assertSame(['valued_entry' => 5, 'work_info' => 1], $kinds);
		$s3 = array_values(array_filter($run['lines'], static fn (array $l): bool => ($l['detail']['externalKey'] ?? null) === 's3'))[0];
		self::assertSame([41, 1, 90000], [$s3['contactId'], $s3['memberId'], $s3['amountCents']]);
		self::assertSame(['source' => 'source-app', 'externalKey' => 's3', 'units' => '6', 'unitsKind' => 'hours'], $s3['detail']);
		$info = array_values(array_filter($run['lines'], static fn (array $l): bool => $l['kind'] === 'work_info'))[0];
		self::assertSame([0, 36000, true], [$info['amountCents'], $info['detail']['seconds'], $info['detail']['informational']]);

		$members = array_column($run['members'], null, 'memberId');
		$cpf = $members[1];
		self::assertSame(1250050, $cpf['productionCents']);
		self::assertSame(36000, $cpf['seconds']);
		self::assertSame(2, $cpf['shifts']);
		self::assertSame(0, $cpf['surplusCents']);
		// Exactly the settlement a distributed base of the same amount gets.
		$expected = (new MemberSettlement())->settle(new SettlementInput(taxId: self::CPF, baseCents: 1250050, workYear: 2026,
			workMonth: 3, dependents: 1, capitalDeductionCents: 5000), new SettlementPolicy(12, '20'));
		self::assertSame([$expected->frraCents, $expected->allowanceCents, $expected->grossCents, $expected->inssCents,
			$expected->irpfCents, $expected->netCents],
			[$cpf['frraCents'], $cpf['allowanceCents'], $cpf['grossCents'], $cpf['inssCents'], $cpf['irpfCents'], $cpf['netCents']]);
		self::assertGreaterThan(0, $cpf['inssCents']);
		self::assertGreaterThan(0, $cpf['irpfCents']);
		self::assertSame(5000, $cpf['capitalCents']);
		self::assertSame($cpf['grossCents'] - $cpf['inssCents'] - $cpf['irpfCents'] + $cpf['allowanceCents'] - 5000, $cpf['netCents']);
		self::assertSame($cpf['productionCents'] - $cpf['netCents'], $cpf['discountsCents']);
		$cnpj = $members[2];
		self::assertSame([400000, 0, 0, 400000, 2], [$cnpj['productionCents'], $cnpj['inssCents'], $cnpj['irpfCents'],
			$cnpj['netCents'], $cnpj['shifts']]);

		// The member statement sums the entries per contact and contract (entries ordered by source and key).
		$statement = $service->statement(self::SPACE, $run['run']['id'], 1);
		self::assertSame([
			['contactId' => 40, 'contractRef' => null, 'unitsKind' => 'units', 'units' => '1', 'entryCount' => 1,
				'amountCents' => 10000],
			['contactId' => 40, 'contractRef' => 'contract A', 'unitsKind' => 'shifts', 'units' => '2', 'entryCount' => 2,
				'amountCents' => 1150050],
			['contactId' => 41, 'contractRef' => null, 'unitsKind' => 'hours', 'units' => '6', 'entryCount' => 1,
				'amountCents' => 90000],
		], $statement['valued']);
		self::assertCount(5, $statement['work']);
		self::assertSame('sum(lines[valued_entry of the member].amount)', $statement['formulas']['production']);
	}

	public function testHashFollowsTheEntriesAndTheApprovalRechecksThem(): void {
		$service = $this->service();
		$this->post(self::batch());
		$first = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertFalse($service->calculate(self::SPACE, self::WORKED, 'x')['created']);
		// An entry posted after the calculation changes the inputs.
		$this->post([ValuedEntriesTest::entry(['externalKey' => 's9', 'amountCents' => 1])]);
		$this->expectDomain('inputs_changed', fn () => $service->approve(self::SPACE, $first['run']['id'], false, 'x'));
		$second = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager');
		self::assertTrue($second['created']);
		self::assertNotSame($first['run']['inputHash'], $second['run']['run']['inputHash']);
		$approved = $service->approve(self::SPACE, $second['run']['run']['id'], false, 'synthetic-approver');
		self::assertSame('approved', $approved['run']['status']);
		// The approved competence refuses new entries.
		$this->expectDomain('competence_closed', fn () => $this->post([ValuedEntriesTest::entry(['externalKey' => 'late'])]));
	}

	public function testUnknownMembersContactsAndMissingTermsBlock(): void {
		$service = $this->service();
		$blocked = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame(['no_valued_entries:2026-03'], self::codes($blocked));

		$this->post(self::batch());
		// After the post: the contact disappears from LibreFinance and member 2's terms end before the month.
		$this->contacts = [40];
		$this->tables['lfcp_member_versions'][1]['active_through'] = '2026-02';
		$blocked = $service->calculate(self::SPACE, self::WORKED, 'synthetic-manager')['run'];
		self::assertSame('blocked', $blocked['run']['status']);
		self::assertSame(['member_inactive:2', 'entry_contact_not_found:41'], self::codes($blocked));
		self::assertSame([], $blocked['members']);
		self::assertSame([], $blocked['indicators']);

		$this->contacts = [40, 41];
		$this->tables['lfcp_member_versions'][1]['active_through'] = null;
		$this->tables['lfcp_members'] = array_slice($this->tables['lfcp_members'], 0, 1);
		self::assertSame(['entry_member_not_found:2'], self::codes($service->calculate(self::SPACE, self::WORKED, 'x')['run']));
	}

	public function testTheRevenueModelIgnoresTheEntries(): void {
		$service = $this->service();
		$this->post(self::batch());
		$this->tables['lfcp_settings'][0]['production_model'] = 'revenue_distribution';
		try {
			$service->calculate(self::SPACE, self::WORKED, 'synthetic-manager');
			self::fail('expected the revenue model to read the revenue');
		} catch (\LogicException $e) {
			self::assertSame('revenue read in the valued model', $e->getMessage());
		}
	}

	/**
	 * Input hashes and stored results pinned from the module before the
	 * valued model became a provider: runs calculated by earlier versions
	 * keep matching their inputs (no spurious inputs_changed) and the
	 * provider stores the same memory, lines and statements.
	 */
	public function testHashesAndResultsMatchTheRunsOfEarlierVersions(): void {
		$service = $this->service();
		$fingerprint = static fn (array $detail): array => [$detail['run']['inputHash'], $detail['run']['kernelVersion'],
			hash('sha256', json_encode([$detail['run']['status'], $detail['run']['blockers'], $detail['run']['warnings'],
				$detail['indicators'], $detail['lines'], $detail['members']], JSON_THROW_ON_ERROR))];
		$pins = [];
		$pins['blocked'] = $fingerprint($service->calculate(self::SPACE, self::WORKED, 'x')['run']);
		$this->post(self::batch());
		$pins['calculated'] = $fingerprint($service->calculate(self::SPACE, self::WORKED, 'x')['run']);
		// The FRRA settlement month (worked October, payment month December).
		$this->entries->post(self::SPACE, '2026-10', 'settlement-app', self::batch(), false, 'synthetic-manager');
		$pins['settlement'] = $fingerprint($service->calculate(self::SPACE, '2026-10', 'x')['run']);
		self::assertSame(self::PINS, $pins);
	}

	private const PINS = [
		'blocked' => ['70fcd1c3d25041abc66ae365be50309b5f82e483ac569b044bc0800da7169f99', 'lfcp-valued-1',
			'e3208cfa26cb342219ec19420a962c03a6f0fdce1fb1aa7efe6f85965b9a2716'],
		'calculated' => ['83621d1b44cbcb4243e769f699215c393afbe677f7ac8d3475f8565ca9da9e32', 'lfcp-valued-1',
			'945519361679870a0c0998d913d4a660851dd4604c103e15700f221b3ea5c73e'],
		'settlement' => ['37b1383cedb02b16bdad5e4758e66da1d8ae4fbba151a06959b36b562c41b0c7', 'lfcp-valued-1',
			'9bbd2abf7337d9cc732189fe174c432c22dca25429131311806d7ab974fc0072'],
	];

	/** @param array<string, mixed> $detail @return list<string> */
	private static function codes(array $detail): array {
		return array_map(static fn (array $b): string => $b['code'] . ':' . $b['reference'], $detail['run']['blockers']);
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
