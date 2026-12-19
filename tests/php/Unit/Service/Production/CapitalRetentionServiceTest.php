<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\Production;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Service\Production\CapitalRetentionService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Capital retention against an in-memory database and a fake LibreFinance
 * journal API that behaves like the core: all or nothing, an exact retry of
 * a key replays, another payload conflicts, voiding reverses and repeats as a
 * no-op. Synthetic workspace, members and money only.
 */
final class CapitalRetentionServiceTest extends DatabaseTestCase {
	private const SPACE = 7;
	private const RUN = 10;
	private const IMPORTED = 12;

	/** @var array<string, array{hash: string, journals: list<array<string, mixed>>}> core state by key */
	private array $core = [];
	/** @var list<array{0: string, 1: string}> */
	private array $calls = [];
	private ?string $refuse = null;
	private int $nextJournal = 100;
	/** @var (callable(): void)|null */
	private $duringPost = null;

	protected function setUp(): void {
		$this->tables = [
			'lfcp_settings' => [['space_id' => self::SPACE, 'reference_percent' => '25', 'cap_multiplier' => '2',
				'hours_per_day' => 8, 'frra_divisor' => 12, 'allowance_percent' => '20', 'internal_contact_ids' => '[]',
				'production_category_ids' => '[]', 'payment_day' => null, 'updated_by' => 'synthetic-manager',
				'updated_at' => 1767225600]],
			'lfcp_retention_settings' => [['space_id' => self::SPACE, 'debit_account_id' => 71, 'credit_account_id' => 72,
				'updated_by' => 'synthetic-manager', 'updated_at' => 1767225600]],
			'lfcp_members' => [
				['id' => 1, 'space_id' => self::SPACE, 'contact_id' => 500, 'tax_id' => '12345678909'],
				['id' => 2, 'space_id' => self::SPACE, 'contact_id' => 501, 'tax_id' => '11222333000181'],
			],
			'lfcp_runs' => [self::runRow(self::RUN, 'approved'), self::runRow(11, 'calculated'),
				self::runRow(self::IMPORTED, 'approved', ['source' => 'imported', 'competence' => '2026-01'])],
			'lfcp_run_members' => [
				['run_id' => self::RUN, 'space_id' => self::SPACE, 'member_id' => 2, 'capital_cents' => 0, 'net_cents' => 50000],
				['run_id' => self::RUN, 'space_id' => self::SPACE, 'member_id' => 1, 'capital_cents' => 3000, 'net_cents' => 77784],
				['run_id' => self::IMPORTED, 'space_id' => self::SPACE, 'member_id' => 1, 'capital_cents' => 1500],
				['run_id' => self::IMPORTED, 'space_id' => self::SPACE, 'member_id' => 2, 'capital_cents' => 2000],
			],
		];
	}

	/** @param array<string, mixed> $values */
	private static function runRow(int $id, string $status, array $values = []): array {
		return $values + ['id' => $id, 'space_id' => self::SPACE, 'competence' => '2026-06', 'revenue_competence' => '2026-07',
			'source' => 'calculated', 'status' => $status, 'input_hash' => str_repeat('0', 64)];
	}

	private function finance(): FinanceApi {
		$finance = $this->createStub(FinanceApi::class);
		$finance->method('postModuleJournals')->willReturnCallback(function (int $space, string $module, string $key,
			array $journals): array {
			$this->calls[] = ['post', $key];
			$hash = hash('sha256', json_encode($journals, JSON_THROW_ON_ERROR));
			if (isset($this->core[$key])) {
				if ($this->core[$key]['hash'] !== $hash) {
					throw new DomainException('idempotency_conflict');
				}
				return ['replayed' => true, 'currency' => 'BRL', 'journals' => $this->core[$key]['journals']];
			}
			if ($this->refuse !== null) {
				throw new DomainException($this->refuse);
			}
			if ($this->duringPost !== null) {
				$during = $this->duringPost;
				$this->duringPost = null;
				$during();
			}
			$out = [];
			foreach ($journals as $seq => $journal) {
				$out[] = ['seq' => $seq, 'journalId' => ++$this->nextJournal, 'reference' => $journal['reference'],
					'reversalJournalId' => null, 'postings' => []];
			}
			$this->core[$key] = ['hash' => $hash, 'journals' => $out];
			return ['replayed' => false, 'currency' => 'BRL', 'journals' => $out];
		});
		$finance->method('voidModuleJournals')->willReturnCallback(function (int $space, string $module, string $key): array {
			$this->calls[] = ['void', $key];
			if (!isset($this->core[$key])) {
				throw new DomainException('module_journals_not_found');
			}
			foreach ($this->core[$key]['journals'] as &$journal) {
				$journal['reversalJournalId'] ??= ++$this->nextJournal;
			}
			unset($journal);
			return ['journals' => $this->core[$key]['journals']];
		});
		return $finance;
	}

	private function service(?bool $journalApi = null): CapitalRetentionService {
		$db = $this->db();
		$finance = $this->finance();
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		return new CapitalRetentionService($db, $finance, $time, new RunRepository($db), new SettingsService($db, $finance, $time),
			journalApi: $journalApi);
	}

	public function testRecordsOneJournalPerMemberOnceAndReplays(): void {
		$service = $this->service();
		$first = $service->retain(self::SPACE, self::RUN, 'synthetic-manager');
		self::assertTrue($first['created']);
		$r = $first['retention'];
		self::assertSame(['posted', 1, 'lfcp:cap:10:r1', 71, 72, 3000], [$r['status'], $r['revision'], $r['idempotencyKey'],
			$r['debitAccountId'], $r['creditAccountId'], $r['totalCents']]);
		self::assertSame([['seq' => 0, 'memberId' => 1, 'contactId' => 500, 'capitalCents' => 3000, 'date' => '2026-06-30',
			'journalId' => 101, 'reversalJournalId' => null]], $r['entries']);
		// The core is called after the planning transaction committed, never inside one.
		self::assertSame($this->transactions['begin'], $this->transactions['commit']);
		// Production, discounts and net of the run are untouched.
		self::assertSame([50000, 77784], array_map('intval', array_column(array_slice($this->tables['lfcp_run_members'], 0, 2),
			'net_cents')));

		$again = $service->retain(self::SPACE, self::RUN, 'synthetic-manager');
		self::assertFalse($again['created']);
		self::assertSame($r, $again['retention']);
		self::assertSame([['post', 'lfcp:cap:10:r1']], $this->calls);
		self::assertSame([$r], $service->list(self::SPACE, self::RUN)['retentions']);
	}

	public function testImportedRunsAreRetainedToo(): void {
		$r = $this->service()->retain(self::SPACE, self::IMPORTED, 'x')['retention'];
		self::assertSame([[1, 500, 1500, '2026-01-31'], [2, 501, 2000, '2026-01-31']], array_map(
			static fn (array $e): array => [$e['memberId'], $e['contactId'], $e['capitalCents'], $e['date']], $r['entries']));
		self::assertSame(3500, $r['totalCents']);
	}

	public function testALostRecordingIsCompletedByTheCoreReplay(): void {
		$service = $this->service();
		$fail = true;
		$this->onWrite = static function (array $write) use (&$fail): ?int {
			if ($fail && $write['op'] === 'update' && $write['table'] === 'lfcp_capital_retentions') {
				$fail = false;
				throw new \RuntimeException('synthetic lost connection');
			}
			return null;
		};
		try {
			$service->retain(self::SPACE, self::RUN, 'x');
			self::fail('expected the recording to fail');
		} catch (\RuntimeException $e) {
			self::assertSame('synthetic lost connection', $e->getMessage());
		}
		self::assertSame('pending', $service->list(self::SPACE, self::RUN)['retentions'][0]['status']);
		$retry = $service->retain(self::SPACE, self::RUN, 'x');
		self::assertFalse($retry['created']);
		self::assertSame('posted', $retry['retention']['status']);
		self::assertSame(101, $retry['retention']['entries'][0]['journalId']);
		self::assertSame([['post', 'lfcp:cap:10:r1'], ['post', 'lfcp:cap:10:r1']], $this->calls);
		self::assertCount(1, $this->tables['lfcp_capital_retentions']);
	}

	public function testACoreRefusalDropsThePlanButAGateErrorKeepsIt(): void {
		$service = $this->service();
		$this->refuse = 'module_disabled';
		$this->expectDomain('module_disabled', fn () => $service->retain(self::SPACE, self::RUN, 'x'));
		self::assertSame('pending', $this->tables['lfcp_capital_retentions'][0]['status']);
		$this->refuse = 'bank_account_not_allowed';
		$this->expectDomain('bank_account_not_allowed', fn () => $service->retain(self::SPACE, self::RUN, 'x'));
		self::assertSame([], $this->tables['lfcp_capital_retentions']);
		$this->refuse = null;
		self::assertSame(1, $service->retain(self::SPACE, self::RUN, 'x')['retention']['revision']);
	}

	public function testOnlyConfiguredApprovedRunsWithRetainedCapital(): void {
		$service = $this->service();
		$this->expectDomain('run_not_approved', fn () => $service->retain(self::SPACE, 11, 'x'));
		$this->expectDomain('run_not_found', fn () => $service->retain(self::SPACE, 99, 'x'));
		$this->expectDomain('core_journal_api_unavailable', fn () => $this->service(false)->retain(self::SPACE, self::RUN, 'x'));
		$this->expectDomain('core_journal_api_unavailable', fn () => $this->service(false)->void(self::SPACE, self::RUN, 'r', 'x'));
		$accounts = $this->tables['lfcp_retention_settings'];
		$this->tables['lfcp_retention_settings'] = [];
		$this->expectDomain('capital_retention_not_configured', fn () => $service->retain(self::SPACE, self::RUN, 'x'));
		$this->tables['lfcp_retention_settings'] = $accounts;
		$this->tables['lfcp_run_members'][1]['capital_cents'] = 0;
		$this->expectDomain('nothing_to_retain', fn () => $service->retain(self::SPACE, self::RUN, 'x'));
		self::assertSame([], $this->calls);
		self::assertSame([], $this->tables['lfcp_capital_retentions'] ?? []);
	}

	public function testVoidThenRetainUnderTheNextRevision(): void {
		$service = $this->service();
		$service->retain(self::SPACE, self::RUN, 'x');
		$this->expectDomain('invalid_reason', fn () => $service->void(self::SPACE, self::RUN, ' ', 'x'));
		$voided = $service->void(self::SPACE, self::RUN, 'Superseded closing', 'synthetic-manager');
		self::assertSame(['voided', 'synthetic-manager', 'Superseded closing', 102], [$voided['status'], $voided['voidedBy'],
			$voided['voidReason'], $voided['entries'][0]['reversalJournalId']]);
		$this->expectDomain('capital_retention_not_found', fn () => $service->void(self::SPACE, self::RUN, 'again', 'x'));
		$second = $service->retain(self::SPACE, self::RUN, 'x');
		self::assertTrue($second['created']);
		self::assertSame([2, 'lfcp:cap:10:r2'], [$second['retention']['revision'], $second['retention']['idempotencyKey']]);
		self::assertSame(['posted', 'voided'], array_column($service->list(self::SPACE, self::RUN)['retentions'], 'status'));
	}

	public function testACompetenceHasOneActiveRetention(): void {
		$service = $this->service();
		$service->retain(self::SPACE, self::RUN, 'x');
		$this->tables['lfcp_runs'][0]['status'] = 'superseded';
		$this->tables['lfcp_runs'][1]['status'] = 'approved';
		$this->tables['lfcp_run_members'][] = ['run_id' => 11, 'space_id' => self::SPACE, 'member_id' => 2, 'capital_cents' => 900];
		$this->expectDomain('competence_already_retained', fn () => $service->retain(self::SPACE, 11, 'x'));
		// The superseded run's retention can still be withdrawn.
		$service->void(self::SPACE, self::RUN, 'Superseded by run 11', 'x');
		$next = $service->retain(self::SPACE, 11, 'x')['retention'];
		self::assertSame([11, 2, 'lfcp:cap:11:r2', 900], [$next['runId'], $next['revision'], $next['idempotencyKey'],
			$next['totalCents']]);
	}

	public function testAVoidDuringTheCoreCallReversesWhatThePostGets(): void {
		$service = $this->service();
		$voidedDuring = null;
		$this->duringPost = function () use ($service, &$voidedDuring): void {
			$voidedDuring = $service->void(self::SPACE, self::RUN, 'Wrong month', 'synthetic-manager');
		};
		$r = $service->retain(self::SPACE, self::RUN, 'x')['retention'];
		self::assertSame('voided', $voidedDuring['status']);
		self::assertSame(['voided', 101, 102], [$r['status'], $r['entries'][0]['journalId'], $r['entries'][0]['reversalJournalId']]);
		self::assertSame([['post', 'lfcp:cap:10:r1'], ['void', 'lfcp:cap:10:r1'], ['void', 'lfcp:cap:10:r1']], $this->calls);
	}

	public function testAWorkspaceWithoutProductionSettingsRetainsAnImportedClosing(): void {
		// Only historical closings: no production settings row at all.
		unset($this->tables['lfcp_settings']);
		$this->tables['lfcp_retention_settings'] = [];
		$service = $this->service();
		$this->expectDomain('capital_retention_not_configured', fn () => $service->retain(self::SPACE, self::IMPORTED, 'x'));
		$db = $this->db();
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		$settings = new SettingsService($db, $this->createStub(FinanceApi::class), $time);
		self::assertSame(['configured' => true, 'debitAccountId' => 91, 'creditAccountId' => 92, 'updatedBy' => 'synthetic-manager',
			'updatedAt' => 1775000000], $settings->saveRetention(self::SPACE, 91, 92, 'synthetic-manager'));
		self::assertFalse($settings->get(self::SPACE)['configured']);
		self::assertArrayNotHasKey('lfcp_settings', $this->tables);
		$r = $service->retain(self::SPACE, self::IMPORTED, 'x');
		self::assertTrue($r['created']);
		self::assertSame(['posted', 91, 92, 3500], [$r['retention']['status'], $r['retention']['debitAccountId'],
			$r['retention']['creditAccountId'], $r['retention']['totalCents']]);
		self::assertSame('voided', $service->void(self::SPACE, self::IMPORTED, 'Synthetic correction', 'x')['status']);
		self::assertSame(['voided'], array_column($service->list(self::SPACE, self::IMPORTED)['retentions'], 'status'));
	}

	public function testRetentionSettingsAreIndependentAndNeedTwoAccounts(): void {
		$db = $this->db();
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		$settings = new SettingsService($db, $this->createStub(FinanceApi::class), $time);
		self::assertSame(['configured' => true, 'debitAccountId' => 71, 'creditAccountId' => 72,
			'updatedBy' => 'synthetic-manager', 'updatedAt' => 1767225600], $settings->getRetention(self::SPACE));
		self::assertSame(['configured' => false, 'debitAccountId' => null, 'creditAccountId' => null, 'updatedBy' => null,
			'updatedAt' => null], $settings->getRetention(8));
		foreach ([[0, 72], [71, 71], [71, -1]] as [$debit, $credit]) {
			$this->expectDomain('invalid_retention_accounts', fn () => $settings->saveRetention(self::SPACE, $debit, $credit, 'x'));
		}
		self::assertCount(1, $this->tables['lfcp_retention_settings']);
		// A workspace without production settings saves them too, and stays without production settings.
		self::assertSame(['configured' => true, 'debitAccountId' => 1, 'creditAccountId' => 2, 'updatedBy' => 'x',
			'updatedAt' => 1775000000], $settings->saveRetention(8, 1, 2, 'x'));
		self::assertFalse($settings->get(8)['configured']);
		self::assertSame([self::SPACE], array_column($this->tables['lfcp_settings'], 'space_id'));
		self::assertSame(['configured' => true, 'debitAccountId' => 81, 'creditAccountId' => 82, 'updatedBy' => 'y',
			'updatedAt' => 1775000000], $settings->saveRetention(self::SPACE, 81, 82, 'y'));
		self::assertSame([[self::SPACE, 81, 82], [8, 1, 2]], array_map(static fn (array $r): array => [$r['space_id'],
			$r['debit_account_id'], $r['credit_account_id']], $this->tables['lfcp_retention_settings']));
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
