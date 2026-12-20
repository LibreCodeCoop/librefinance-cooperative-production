<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ContractedHours;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\Duration;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\TimeTrackerRules;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\WorkHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\CustomerMappingService;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\ActiveMembers;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\CsvHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\HoursImportService;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\KimaiHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\Kimai\KimaiClient;
use OCA\LibreFinanceCooperativeProduction\Service\KimaiSettingsService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Hours\KimaiTimesheetMapperTest;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\Production\ProviderRegistryTest;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Security\ICredentialsManager;
use RuntimeException;

/**
 * HoursService against an in-memory database and a fake Kimai: contract
 * precedence, the internal fallback of the kernel rows, the contract bound and rollback on a
 * failed write. Synthetic members, customers and timesheets only.
 */
final class HoursServiceTest extends DatabaseTestCase {
	private const SPACE = 7;
	private const MONTH = '2026-03';
	private const H = 3600;
	private const EXTERNAL = 50;
	private const INTERNAL_A = 90;
	private const INTERNAL_B = 91;
	private const CONTRACTED = 'lfcp_contracted_hours';
	private const HOURS = 'lfcp_work_hours';

	/** @var list<array<string, mixed>> timesheets the fake Kimai returns */
	private array $timesheets = [];

	private HoursImportService $imports;

	/** @var list<array{row: int, memberId: int, contactId: int, seconds: int, contactColumn: string}> hours the synthetic source returns */
	private array $foreignHours = [];

	public const EXTERNAL_ID = self::EXTERNAL;

	protected function setUp(): void {
		$common = ['space_id' => self::SPACE, 'updated_by' => 'synthetic-manager', 'updated_at' => 1767225600];
		$this->tables = [
			'lfcp_settings' => [['space_id' => self::SPACE, 'reference_percent' => '25', 'cap_multiplier' => '2',
				'hours_per_day' => 8, 'frra_divisor' => 12, 'allowance_percent' => '20',
				'internal_contact_ids' => json_encode([self::INTERNAL_A, self::INTERNAL_B]), 'production_category_ids' => '[]',
				'payment_day' => null]],
			'lfcp_members' => [['id' => 1, 'space_id' => self::SPACE, 'contact_id' => 500, 'tax_id' => '12345678909',
				'created_by' => 'synthetic-manager', 'created_at' => 1767225600]],
			'lfcp_member_versions' => [['id' => 1, 'space_id' => self::SPACE, 'member_id' => 1, 'effective_from' => '2026-01',
				'dependents' => 0, 'weight' => '1.5', 'contracted_hours' => 160, 'active_from' => '2026-01',
				'active_through' => null, 'capital_deduction_minor' => 0, 'created_by' => 'synthetic-manager',
				'created_at' => 1767225600]],
			'lfcp_kimai' => [$common + ['base_url' => 'https://kimai.example.invalid', 'user_field' => 'id']],
			'lfcp_member_links' => [$common + ['source' => 'kimai', 'member_id' => 1, 'external_id' => '10']],
			'lfcp_customer_map' => [
				$common + ['id' => 1, 'source' => 'kimai', 'external_id' => '1000', 'external_name' => null, 'contact_id' => self::EXTERNAL],
				$common + ['id' => 2, 'source' => 'kimai', 'external_id' => '2000', 'external_name' => null, 'contact_id' => self::INTERNAL_A],
			],
		];
		// 2 h on budgeted project 100 (36 h) of external Kimai customer 1000, 1 h on internal customer 2000.
		$this->timesheets = [
			KimaiTimesheetMapperTest::sheet(1, 10, 100, 1000, 2 * self::H),
			KimaiTimesheetMapperTest::sheet(2, 10, 200, 2000, self::H),
		];
	}

	private function service(): HoursService {
		$db = $this->db();
		$finance = $this->createStub(FinanceApi::class);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1767225600);
		$credentials = $this->createStub(ICredentialsManager::class);
		$credentials->method('retrieve')->willReturn('synthetic-token');
		$http = $this->createStub(IClient::class);
		$http->method('get')->willReturnCallback(fn (string $url): IResponse => match (true) {
			str_ends_with($url, '/api/timesheets') => $this->response($this->timesheets, ['X-Total-Pages' => '1']),
			str_ends_with($url, '/api/projects/100') => $this->response(['id' => 100, 'timeBudget' => 36 * self::H,
				'start' => null, 'end' => null]),
			str_ends_with($url, '/api/customers/1000') => $this->response(['id' => 1000, 'timeBudget' => 0]),
			default => $this->response(['message' => 'not found'], [], 404),
		});
		$clients = $this->createStub(IClientService::class);
		$clients->method('newClient')->willReturn($http);
		$members = new ActiveMembers(new MemberService($db, $finance, $time));
		$mappings = new CustomerMappingService($db, $finance, $time);
		$settings = new SettingsService($db, $finance, $time);
		$hours = new HoursService($db, $finance, $time, $members, $settings, new RunRepository($db));
		$this->imports = new HoursImportService($hours, ProviderRegistryTest::withSources([
			new CsvHoursSource($members, $mappings),
			new class($this->foreignHours) implements WorkHoursSource {
				/** @param list<array{row: int, memberId: int, contactId: int, seconds: int, contactColumn: string}> $hours */
				public function __construct(private array &$hours) {
				}

				public function id(): string {
					return 'synth';
				}

				public function fetch(int $spaceId, string $competence, array $options): array {
					return ['hours' => $this->hours, 'skipped' => 1, 'contracts' => [HoursServiceTest::EXTERNAL_ID => 7200],
						'errors' => []];
				}
			},
			new KimaiHoursSource($members, $mappings, new KimaiSettingsService($db, $credentials, $time),
				new KimaiClient($clients), new TimeTrackerRules($settings)),
		]), $members);
		return $hours;
	}

	/** @param array<string, string> $headers */
	private function response(mixed $body, array $headers = [], int $status = 200): IResponse {
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn(json_encode($body, JSON_THROW_ON_ERROR));
		$response->method('getHeader')->willReturnCallback(static fn (string $key): string => $headers[$key] ?? '');
		return $response;
	}

	/** @return array<int, array{int|null, string|null}> contact ID → [contracted seconds, source] of the summary */
	private static function contracts(array $summary): array {
		$out = [];
		foreach ($summary['customers'] as $c) {
			$out[$c['contactId']] = [$c['contractedSeconds'], $c['contractSource']];
		}
		return $out;
	}

	/** @return array<int, int> contact ID → contracted seconds of the kernel rows */
	private static function kernelContracts(array $work): array {
		return array_column($work, 'contractedSeconds', 'customer');
	}

	public function testManualContractShadowsTheKimaiOneWhichComesBackWhenCleared(): void {
		$service = $this->service();
		$import = $this->imports->importKimai(self::SPACE, self::MONTH, true, 'synthetic-manager');
		self::assertSame(1, $import['contractedCustomers']);
		self::assertSame([36 * self::H, 'kimai'], self::contracts($service->summary(self::SPACE, self::MONTH))[self::EXTERNAL]);

		$summary = $service->saveContracted(self::SPACE, self::MONTH,
			[['contactId' => self::EXTERNAL, 'seconds' => 10 * self::H]], 'synthetic-manager');
		self::assertSame([10 * self::H, 'manual'], self::contracts($summary)[self::EXTERNAL]);
		self::assertSame(10 * self::H, self::kernelContracts($service->kernelWork(self::SPACE, self::MONTH))[self::EXTERNAL]);
		// The Kimai-derived row is kept underneath.
		self::assertEqualsCanonicalizing(['kimai', 'manual'], array_column($this->tables[self::CONTRACTED], 'source'));

		// A new Kimai import replaces the Kimai row; the manual one keeps precedence.
		$this->imports->importKimai(self::SPACE, self::MONTH, true, 'synthetic-manager');
		self::assertSame([10 * self::H, 'manual'], self::contracts($service->summary(self::SPACE, self::MONTH))[self::EXTERNAL]);
		self::assertCount(2, $this->tables[self::CONTRACTED]);

		// Clearing the manual contract brings the Kimai one back without a new import.
		$summary = $service->saveContracted(self::SPACE, self::MONTH, [], 'synthetic-manager');
		self::assertSame([36 * self::H, 'kimai'], self::contracts($summary)[self::EXTERNAL]);
		self::assertSame(36 * self::H, self::kernelContracts($service->kernelWork(self::SPACE, self::MONTH))[self::EXTERNAL]);
		self::assertSame(['kimai'], array_column($this->tables[self::CONTRACTED], 'source'));
	}

	public function testManualContractSavedBeforeTheImportIsKept(): void {
		$service = $this->service();
		$service->saveContracted(self::SPACE, self::MONTH, [['contactId' => self::EXTERNAL, 'seconds' => 5 * self::H]],
			'synthetic-manager');
		$this->imports->importKimai(self::SPACE, self::MONTH, true, 'synthetic-manager');
		self::assertSame([5 * self::H, 'manual'], self::contracts($service->summary(self::SPACE, self::MONTH))[self::EXTERNAL]);
		// Importing without contracts leaves every stored contract as it was.
		$before = $this->tables[self::CONTRACTED];
		$import = $this->imports->importKimai(self::SPACE, self::MONTH, false, 'synthetic-manager');
		self::assertNull($import['contractedCustomers']);
		self::assertSame($before, $this->tables[self::CONTRACTED]);
	}

	public function testKernelWorkContractsTheInternalWorkOnceWithoutStoredContract(): void {
		$row = static fn (int $contactId, int $seconds, string $source = 'csv'): array => ['space_id' => self::SPACE,
			'competence' => self::MONTH, 'member_id' => 1, 'contact_id' => $contactId, 'seconds' => $seconds,
			'entry_count' => 1, 'source' => $source, 'batch_id' => 1];
		$this->tables[self::HOURS] = [$row(self::EXTERNAL, 2 * self::H), $row(self::INTERNAL_A, 3 * self::H),
			$row(self::INTERNAL_B, self::H), $row(self::INTERNAL_A, self::H, 'kimai')];
		$service = $this->service();
		$work = $service->kernelWork(self::SPACE, self::MONTH);
		// Internal contacts without a stored contract carry their own hours: together they are
		// contracted the month's internal total (5 h) once, never once per internal contact.
		self::assertSame([(string)self::EXTERNAL => 0, (string)self::INTERNAL_A => 4 * self::H,
			(string)self::INTERNAL_B => self::H], self::kernelContracts($work));
		self::assertSame(['1.5'], array_values(array_unique(array_column($work, 'weight'))));
		self::assertSame(4 * self::H, array_column($work, 'seconds', 'customer')[(string)self::INTERNAL_A]);

		// A stored contract of an internal contact takes precedence over the fallback.
		$service->saveContracted(self::SPACE, self::MONTH, [['contactId' => self::INTERNAL_B, 'seconds' => 2 * self::H]],
			'synthetic-manager');
		self::assertSame([(string)self::EXTERNAL => 0, (string)self::INTERNAL_A => 4 * self::H,
			(string)self::INTERNAL_B => 2 * self::H], self::kernelContracts($service->kernelWork(self::SPACE, self::MONTH)));
	}

	/** A contract covers every member of the customer: it may exceed one member's month (744 h). */
	public function testContractAboveOneMonthOfOneMemberIsAccepted(): void {
		$service = $this->service();
		$summary = $service->saveContracted(self::SPACE, self::MONTH,
			[['contactId' => self::EXTERNAL, 'seconds' => 805 * self::H]], 'synthetic-manager');
		self::assertSame([805 * self::H, 'manual'], self::contracts($summary)[self::EXTERNAL]);
		$summary = $service->saveContracted(self::SPACE, self::MONTH,
			[['contactId' => self::EXTERNAL, 'seconds' => ContractedHours::MAX_SECONDS]], 'synthetic-manager');
		self::assertSame([100_000 * self::H, 'manual'], self::contracts($summary)[self::EXTERNAL]);
		foreach ([ContractedHours::MAX_SECONDS + 1, 0] as $seconds) {
			try {
				$service->saveContracted(self::SPACE, self::MONTH,
					[['contactId' => self::EXTERNAL, 'seconds' => $seconds]], 'synthetic-manager');
				self::fail('contract of ' . $seconds . ' s accepted');
			} catch (DomainException $e) {
				self::assertSame('invalid_contracted_seconds', $e->getMessage());
			}
		}
		self::assertSame([100_000 * self::H, 'manual'], self::contracts($service->summary(self::SPACE, self::MONTH))[self::EXTERNAL]);
	}

	public function testFailedWriteDuringImportRollsBackTheWholeCompetence(): void {
		$service = $this->service();
		$this->imports->importKimai(self::SPACE, self::MONTH, true, 'synthetic-manager');
		$before = $this->tables;
		$this->timesheets[] = KimaiTimesheetMapperTest::sheet(3, 10, 100, 1000, 4 * self::H);
		$this->onWrite = static function (array $write): ?int {
			if ($write['op'] === 'insert' && $write['table'] === self::CONTRACTED) {
				throw new RuntimeException('synthetic write failure');
			}
			return null;
		};
		try {
			$this->imports->importKimai(self::SPACE, self::MONTH, true, 'synthetic-manager');
			self::fail('expected the write failure');
		} catch (RuntimeException $e) {
			self::assertSame('synthetic write failure', $e->getMessage());
		}
		self::assertSame(['begin' => 2, 'commit' => 1, 'rollBack' => 1], $this->transactions);
		self::assertSame($before, $this->tables);
		self::assertSame(3 * self::H, $service->summary(self::SPACE, self::MONTH)['totalSeconds']);
	}

	public function testFailedWriteKeepsTheManualContracts(): void {
		$service = $this->service();
		$service->saveContracted(self::SPACE, self::MONTH, [['contactId' => self::EXTERNAL, 'seconds' => self::H]],
			'synthetic-manager');
		$before = $this->tables;
		$this->onWrite = static function (array $write): ?int {
			if ($write['op'] === 'insert' && $write['table'] === self::CONTRACTED && $write['values']['contact_id'] === self::INTERNAL_A) {
				throw new RuntimeException('synthetic write failure');
			}
			return null;
		};
		try {
			$service->saveContracted(self::SPACE, self::MONTH, [['contactId' => self::EXTERNAL, 'seconds' => 2 * self::H],
				['contactId' => self::INTERNAL_A, 'seconds' => self::H]], 'synthetic-manager');
			self::fail('expected the write failure');
		} catch (RuntimeException) {
		}
		self::assertSame(1, $this->transactions['rollBack']);
		self::assertSame($before, $this->tables);
	}

	public function testUniqueViolationIsAConcurrentChange(): void {
		$service = $this->service();
		$violation = $this->createStub(DbException::class);
		$violation->method('getReason')->willReturn(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$this->onWrite = static function (array $write) use ($violation): ?int {
			if ($write['op'] === 'insert' && $write['table'] === self::HOURS) {
				throw $violation;
			}
			return null;
		};
		try {
			$this->imports->importCsv(self::SPACE, self::MONTH,
				"member_id,customer_contact_id,date,seconds\n1," . self::EXTERNAL . ",2026-03-04,3600\n", 'synthetic-manager');
			self::fail('expected concurrent_change');
		} catch (DomainException $e) {
			self::assertSame('concurrent_change', $e->getMessage());
		}
		self::assertSame(['begin' => 1, 'commit' => 0, 'rollBack' => 1], $this->transactions);
		self::assertArrayNotHasKey(self::HOURS, array_filter($this->tables));
		self::assertArrayNotHasKey('lfcp_hour_batches', array_filter($this->tables));
	}

	/**
	 * Pins the results of the CSV and Kimai imports (returned import, stored
	 * rows, batches and summary), so moving the imports behind
	 * WorkHoursSource changes nothing.
	 */
	public function testCsvAndKimaiImportResultsArePinned(): void {
		$service = $this->service();
		$csv = "member_id,customer_contact_id,date,seconds\n1," . self::EXTERNAL . ",2026-03-02,3600\n1,"
			. self::EXTERNAL . ",2026-03-03,1800\n1," . self::INTERNAL_B . ",2026-03-04,7200\n";
		self::assertSame(['batchId' => 1, 'competence' => self::MONTH, 'source' => 'csv', 'rowCount' => 2, 'entryCount' => 3,
			'skippedCount' => 0, 'totalSeconds' => 12600, 'replacedRows' => 0, 'contractedCustomers' => null],
			$this->imports->importCsv(self::SPACE, self::MONTH, $csv, 'synthetic-manager'));
		self::assertSame(['batchId' => 4, 'competence' => self::MONTH, 'source' => 'kimai', 'rowCount' => 2, 'entryCount' => 2,
			'skippedCount' => 0, 'totalSeconds' => 3 * self::H, 'replacedRows' => 0, 'contractedCustomers' => 1],
			$this->imports->importKimai(self::SPACE, self::MONTH, true, 'synthetic-manager'));
		self::assertSame(['batchId' => 8, 'competence' => self::MONTH, 'source' => 'csv', 'rowCount' => 2, 'entryCount' => 3,
			'skippedCount' => 0, 'totalSeconds' => 12600, 'replacedRows' => 2, 'contractedCustomers' => null],
			$this->imports->importCsv(self::SPACE, self::MONTH, $csv, 'synthetic-manager'));
		self::assertSame([
			['space_id' => self::SPACE, 'competence' => self::MONTH, 'member_id' => 1, 'contact_id' => self::EXTERNAL,
				'seconds' => 2 * self::H, 'entry_count' => 1, 'source' => 'kimai', 'batch_id' => 4],
			['space_id' => self::SPACE, 'competence' => self::MONTH, 'member_id' => 1, 'contact_id' => self::INTERNAL_A,
				'seconds' => self::H, 'entry_count' => 1, 'source' => 'kimai', 'batch_id' => 4],
			['space_id' => self::SPACE, 'competence' => self::MONTH, 'member_id' => 1, 'contact_id' => self::EXTERNAL,
				'seconds' => 5400, 'entry_count' => 2, 'source' => 'csv', 'batch_id' => 8],
			['space_id' => self::SPACE, 'competence' => self::MONTH, 'member_id' => 1, 'contact_id' => self::INTERNAL_B,
				'seconds' => 7200, 'entry_count' => 1, 'source' => 'csv', 'batch_id' => 8],
		], array_map(static fn (array $r): array => array_diff_key($r, ['id' => true]), $this->tables[self::HOURS]));
		$summary = $service->summary(self::SPACE, self::MONTH);
		self::assertSame(23400, $summary['totalSeconds']);
		// Batch IDs left out: the in-memory database does not order the latest batch first.
		self::assertSame([['source' => 'csv', 'rowCount' => 2, 'entryCount' => 3, 'skippedCount' => 0,
			'totalSeconds' => 12600, 'createdBy' => 'synthetic-manager', 'createdAt' => 1767225600],
			['source' => 'kimai', 'rowCount' => 2, 'entryCount' => 2, 'skippedCount' => 0,
				'totalSeconds' => 3 * self::H, 'createdBy' => 'synthetic-manager', 'createdAt' => 1767225600]],
			array_map(static fn (array $b): array => array_diff_key($b, ['id' => true]), $summary['batches']));
		self::assertSame([['memberId' => 1, 'seconds' => 23400]], $summary['members']);
		self::assertEqualsCanonicalizing(['csv', 'csv', 'kimai', 'kimai'], array_column($summary['rows'], 'source'));
	}

	/** Pins the rejected rows of both imports. */
	public function testCsvAndKimaiImportErrorsArePinned(): void {
		$service = $this->service();
		try {
			$this->imports->importCsv(self::SPACE, self::MONTH, "member_tax_id,customer_ref,date,seconds\n"
				. "98765432100,unknown-ref,2026-03-02,3600\n12345678909,unknown-ref,2026-03-03,60\n", 'synthetic-manager');
			self::fail('expected invalid_import');
		} catch (ImportErrors $e) {
			self::assertSame('invalid_import', $e->getMessage());
			self::assertSame([
				['row' => 2, 'column' => 'member_tax_id', 'code' => 'member_not_found'],
				['row' => 2, 'column' => 'customer_ref', 'code' => 'customer_not_mapped'],
				['row' => 3, 'column' => 'customer_ref', 'code' => 'customer_not_mapped'],
			], $e->errors);
		}
		$this->timesheets[] = KimaiTimesheetMapperTest::sheet(3, 11, 100, 1000, self::H);
		$this->timesheets[] = KimaiTimesheetMapperTest::sheet(4, 11, 100, 1000, self::H);
		$this->timesheets[] = KimaiTimesheetMapperTest::sheet(5, 10, 300, 3000, self::H);
		try {
			$this->imports->importKimai(self::SPACE, self::MONTH, true, 'synthetic-manager');
			self::fail('expected invalid_import');
		} catch (ImportErrors $e) {
			self::assertSame('invalid_import', $e->getMessage());
			self::assertSame([
				['row' => 3, 'column' => 'user', 'code' => 'kimai_user_not_linked', 'reference' => '11'],
				['row' => 5, 'column' => 'customer', 'code' => 'customer_not_mapped', 'reference' => '3000'],
			], $e->errors);
		}
		self::assertSame([], array_filter([$this->tables[self::HOURS] ?? [], $this->tables['lfcp_hour_batches'] ?? []]));
	}

	public function testAnotherAppsSourceIsStoredUnderItsIdAndItsMembersAreChecked(): void {
		$service = $this->service();
		try {
			$this->imports->import(self::SPACE, self::MONTH, 'missing', [], 'synthetic-manager');
			self::fail('expected hours_source_unavailable');
		} catch (DomainException $e) {
			self::assertSame('hours_source_unavailable', $e->getMessage());
		}
		$this->foreignHours = [['row' => 7, 'memberId' => 99, 'contactId' => self::EXTERNAL, 'seconds' => 60, 'contactColumn' => 'client']];
		try {
			$this->imports->import(self::SPACE, self::MONTH, 'synth', [], 'synthetic-manager');
			self::fail('expected invalid_import');
		} catch (ImportErrors $e) {
			self::assertSame([['row' => 7, 'column' => 'member', 'code' => 'member_not_found', 'reference' => '99']], $e->errors);
		}
		$this->foreignHours = [['row' => 7, 'memberId' => 1, 'contactId' => self::EXTERNAL, 'seconds' => -1, 'contactColumn' => 'client'],
			['row' => 8, 'memberId' => 1, 'contactId' => self::EXTERNAL, 'seconds' => Duration::MAX_SECONDS + 1, 'contactColumn' => 'client']];
		try {
			$this->imports->import(self::SPACE, self::MONTH, 'synth', [], 'synthetic-manager');
			self::fail('expected invalid_import');
		} catch (ImportErrors $e) {
			self::assertSame([['row' => 7, 'column' => 'seconds', 'code' => 'invalid_seconds'],
				['row' => 8, 'column' => 'seconds', 'code' => 'invalid_seconds']], $e->errors);
		}
		$this->foreignHours = [['row' => 7, 'memberId' => 1, 'contactId' => self::EXTERNAL, 'seconds' => 60, 'contactColumn' => 'client'],
			['row' => 8, 'memberId' => 1, 'contactId' => self::EXTERNAL, 'seconds' => 40, 'contactColumn' => 'client']];
		$import = $this->imports->import(self::SPACE, self::MONTH, 'synth', [], 'synthetic-manager');
		self::assertSame(['synth', 2, 1, 1, 100, 1], [$import['source'], $import['entryCount'], $import['rowCount'],
			$import['skippedCount'], $import['totalSeconds'], $import['contractedCustomers']]);
		$summary = $service->summary(self::SPACE, self::MONTH);
		self::assertSame(['synth'], array_column($summary['batches'], 'source'));
		self::assertSame([7200, 'synth'], self::contracts($summary)[self::EXTERNAL]);
		// The CSV import keeps the other source's rows.
		$this->imports->importCsv(self::SPACE, self::MONTH,
			"member_id,customer_contact_id,date,seconds\n1," . self::EXTERNAL . ",2026-03-04,3600\n", 'synthetic-manager');
		self::assertSame(['csv', 'synth'], array_column($service->summary(self::SPACE, self::MONTH)['batches'], 'source'));
		self::assertSame(3700, $service->summary(self::SPACE, self::MONTH)['totalSeconds']);
	}
}
