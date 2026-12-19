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
use OCA\LibreFinanceCooperativeProduction\Service\Production\PublicationService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Publication\BillPlannerTest;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Publication against an in-memory database and a fake LibreFinance bill
 * API that behaves like the core: all or nothing, an exact retry of a key
 * replays, another payload conflicts, voiding refuses paid bills. Synthetic
 * workspace, members and money only.
 */
final class PublicationServiceTest extends DatabaseTestCase {
	private const SPACE = 7;
	private const RUN = 10;

	/** @var array<string, array{hash: string, bills: list<array<string, mixed>>}> core state by key */
	private array $core = [];
	/** @var list<array{0: string, 1: string}> calls (method, key) */
	private array $calls = [];
	private ?string $refuse = null;
	private bool $paid = false;
	private int $nextInvoice = 1000;
	/** @var (callable(): void)|null runs inside createModuleBills, before the core commits the bills */
	private $duringCreate = null;
	/** @var (callable(): void)|null runs inside voidModuleBills, after it read the key */
	private $duringVoid = null;

	protected function setUp(): void {
		$this->tables = [
			'lfcp_settings' => [['space_id' => self::SPACE, 'reference_percent' => '25', 'cap_multiplier' => '2',
				'hours_per_day' => 8, 'frra_divisor' => 12, 'allowance_percent' => '20', 'internal_contact_ids' => '[]',
				'production_category_ids' => '[]', 'payment_day' => null, 'updated_by' => 'synthetic-manager',
				'updated_at' => 1767225600, 'pub_inss_contact_id' => 900, 'pub_irpf_contact_id' => 901,
				'pub_production_category_id' => 11, 'pub_frra_category_id' => 33, 'pub_tax_category_id' => 38,
				'pub_payment_business_days' => 5, 'pub_frra_payment_month' => 12, 'pub_country' => 'BR',
				'pub_prefixes' => '["PDC_","FRRA_","INSS_","IRRF_"]', 'pub_updated_by' => 'synthetic-manager',
				'pub_updated_at' => 1767225600]],
			'lfcp_members' => [
				['id' => 1, 'space_id' => self::SPACE, 'contact_id' => 500, 'tax_id' => '12345678909'],
				['id' => 2, 'space_id' => self::SPACE, 'contact_id' => 501, 'tax_id' => '11222333000181'],
			],
			'lfcp_runs' => [self::runRow(self::RUN, 'approved'), self::runRow(11, 'calculated'),
				self::runRow(12, 'approved', ['source' => 'imported', 'competence' => '2026-01'])],
			'lfcp_run_members' => array_map(static fn (array $m): array => $m + ['run_id' => self::RUN, 'space_id' => self::SPACE],
				BillPlannerTest::members()),
		];
	}

	/** @param array<string, mixed> $values */
	private static function runRow(int $id, string $status, array $values = []): array {
		return $values + ['id' => $id, 'space_id' => self::SPACE, 'competence' => '2026-06', 'revenue_competence' => '2026-07',
			'source' => 'calculated', 'status' => $status, 'input_hash' => str_repeat('0', 64)];
	}

	private function finance(): FinanceApi {
		$finance = $this->createStub(FinanceApi::class);
		$finance->method('createModuleBills')->willReturnCallback(function (int $space, string $module, string $key,
			array $bills): array {
			$this->calls[] = ['create', $key];
			$hash = hash('sha256', json_encode($bills, JSON_THROW_ON_ERROR));
			if (isset($this->core[$key])) {
				if ($this->core[$key]['hash'] !== $hash) {
					throw new DomainException('idempotency_conflict');
				}
				return ['replayed' => true, 'currency' => 'BRL', 'bills' => $this->core[$key]['bills']];
			}
			if ($this->refuse !== null) {
				throw new DomainException($this->refuse);
			}
			if ($this->duringCreate !== null) {
				$during = $this->duringCreate;
				$this->duringCreate = null;
				$during();
			}
			$out = [];
			foreach ($bills as $bill) {
				$total = 0;
				$withheld = 0;
				foreach ($bill['lines'] as $line) {
					$w = array_sum(array_column($line['withholdings'] ?? [], 'amountMinor'));
					$withheld += $w;
					$total += $line['amountMinor'] - $w;
				}
				$out[] = ['id' => ++$this->nextInvoice, 'number' => strtoupper($bill['number']), 'status' => 'issued',
					'contactId' => $bill['contactId'], 'categoryId' => $bill['categoryId'], 'subtotalMinor' => $total + $withheld,
					'withheldMinor' => $withheld, 'totalMinor' => $total, 'paidMinor' => 0,
					'obligationId' => $this->nextInvoice + 5000, 'reference' => $bill['reference']];
			}
			$this->core[$key] = ['hash' => $hash, 'bills' => $out];
			return ['replayed' => false, 'currency' => 'BRL', 'bills' => $out];
		});
		$finance->method('voidModuleBills')->willReturnCallback(function (int $space, string $module, string $key): array {
			$this->calls[] = ['void', $key];
			$missing = !isset($this->core[$key]);
			if ($this->duringVoid !== null) {
				$during = $this->duringVoid;
				$this->duringVoid = null;
				$during();
			}
			if ($missing) {
				throw new DomainException('module_bills_not_found');
			}
			if ($this->paid) {
				throw new DomainException('invoice_not_cancellable');
			}
			foreach ($this->core[$key]['bills'] as &$bill) {
				$bill['status'] = 'cancelled';
			}
			unset($bill);
			return ['bills' => $this->core[$key]['bills']];
		});
		return $finance;
	}

	private function service(?bool $billApi = null): PublicationService {
		$db = $this->db();
		$finance = $this->finance();
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		$time->method('getDateTime')->willReturn(new DateTime('2026-07-20'));
		return new PublicationService($db, $finance, $time, new RunRepository($db), new SettingsService($db, $finance, $time),
			billApi: $billApi);
	}

	public function testPublishesOnceAndReplaysWithoutCallingTheCore(): void {
		$service = $this->service();
		$first = $service->publish(self::SPACE, self::RUN, 'synthetic-manager');
		self::assertTrue($first['created']);
		$p = $first['publication'];
		self::assertSame(['published', 1, 'lfcp:run:10:r1'], [$p['status'], $p['revision'], $p['idempotencyKey']]);
		self::assertSame(['production', 'production', 'frra', 'inss', 'irpf'], array_column($p['bills'], 'kind'));
		self::assertSame([1001, 1002, 1003, 1004, 1005], array_column($p['bills'], 'invoiceId'));
		self::assertSame([77784, 50000, 8333, 7883, 1000], array_column($p['bills'], 'totalCents'));
		self::assertSame(['issued'], array_values(array_unique(array_column($p['bills'], 'status'))));
		self::assertCount(5, $this->tables['lfcp_publication_bills']);
		// The core is called after the planning transaction committed, never inside one.
		self::assertSame($this->transactions['begin'], $this->transactions['commit']);

		$again = $service->publish(self::SPACE, self::RUN, 'synthetic-manager');
		self::assertFalse($again['created']);
		self::assertSame($p, $again['publication']);
		self::assertSame([['create', 'lfcp:run:10:r1']], $this->calls);
		self::assertSame([$p], $service->list(self::SPACE, self::RUN)['publications']);
	}

	public function testTheRunDeductionsArePublishedAsSeparateLines(): void {
		// Member 1: other discounts 5000 = capital 3000 + liquid discount 1200 + advance 800 (read by the run).
		$this->tables['lfcp_run_members'][1] += ['liquid_discount_cents' => 1200, 'advances_cents' => 800];
		$line = static fn (int $no, string $kind, string $key, ?int $member, int $cents, array $detail, ?int $journal = null): array => [
			'id' => $no, 'space_id' => self::SPACE, 'run_id' => self::RUN, 'line_no' => $no, 'kind' => $kind, 'line_key' => $key,
			'identity' => null, 'document_id' => $journal === null ? 70 + $no : null, 'journal_id' => $journal, 'category_id' => 60,
			'contact_id' => 500, 'member_id' => $member, 'amount_cents' => $cents, 'detail' => json_encode($detail)];
		$this->tables['lfcp_run_lines'] = [
			$line(1, 'liquid_discount', 'liquid-discount:document:71', 1, 1200, ['number' => 'PLAN-1', 'dueOn' => '2026-07-03']),
			$line(2, 'member_advance', 'advance:event:journal:9', 1, 800, ['bookedOn' => '2026-07-04', 'eventKeys' => ['journal:9']], 9),
			// Excluded lines and lines of other runs are not published.
			$line(3, 'excluded', 'advance:document:73', 1, 500, ['reason' => 'unpaid']),
			['run_id' => 11] + $line(4, 'member_advance', 'advance:document:74', 1, 999, []),
		];
		$this->service()->publish(self::SPACE, self::RUN, 'synthetic-manager');
		$request = json_decode((string)$this->tables['lfcp_publications'][0]['request'], true);
		self::assertSame([
			['description' => 'Desconto líquido - Número: PLAN-1, data: 2026-07-03', 'amountMinor' => -1200],
			['description' => 'Adiantamento - Lançamento: 9, data: 2026-07-04', 'amountMinor' => -800],
			['description' => 'Integralização de cota parte', 'amountMinor' => -3000],
		], array_slice($request['bills'][0]['lines'], 2));
	}

	public function testALostRecordingIsCompletedByTheCoreReplay(): void {
		$service = $this->service();
		$fail = true;
		$this->onWrite = static function (array $write) use (&$fail): ?int {
			if ($fail && $write['op'] === 'insert' && $write['table'] === 'lfcp_publication_bills') {
				$fail = false;
				throw new \RuntimeException('synthetic lost connection');
			}
			return null;
		};
		try {
			$service->publish(self::SPACE, self::RUN, 'synthetic-manager');
			self::fail('expected the recording to fail');
		} catch (\RuntimeException $e) {
			self::assertSame('synthetic lost connection', $e->getMessage());
		}
		self::assertSame('pending', $service->list(self::SPACE, self::RUN)['publications'][0]['status']);
		self::assertSame([], $this->tables['lfcp_publication_bills'] ?? []);
		$retry = $service->publish(self::SPACE, self::RUN, 'synthetic-manager');
		// The core replayed the key: nothing was created by this call (200).
		self::assertFalse($retry['created']);
		self::assertSame('published', $retry['publication']['status']);
		self::assertSame([1001, 1002, 1003, 1004, 1005], array_column($retry['publication']['bills'], 'invoiceId'));
		// Same key, same request: the second call was the core's replay.
		self::assertSame([['create', 'lfcp:run:10:r1'], ['create', 'lfcp:run:10:r1']], $this->calls);
		self::assertCount(1, $this->tables['lfcp_publications']);
	}

	public function testACoreRefusalDropsThePlanButAGateErrorKeepsIt(): void {
		$service = $this->service();
		$this->refuse = 'module_disabled';
		$this->expectDomain('module_disabled', fn () => $service->publish(self::SPACE, self::RUN, 'x'));
		self::assertSame('pending', $this->tables['lfcp_publications'][0]['status']);
		$this->refuse = 'category_not_leaf';
		$this->expectDomain('category_not_leaf', fn () => $service->publish(self::SPACE, self::RUN, 'x'));
		self::assertSame([], $this->tables['lfcp_publications']);
		// After the fix the next attempt plans again under the same revision.
		$this->refuse = null;
		self::assertSame(1, $service->publish(self::SPACE, self::RUN, 'x')['publication']['revision']);
	}

	public function testATransientErrorKeepsThePlan(): void {
		$service = $this->service();
		$this->refuse = 'concurrent_change';
		$this->expectDomain('concurrent_change', fn () => $service->publish(self::SPACE, self::RUN, 'x'));
		self::assertSame('pending', $this->tables['lfcp_publications'][0]['status']);
		$this->refuse = null;
		$p = $service->publish(self::SPACE, self::RUN, 'x')['publication'];
		self::assertSame(['published', 1], [$p['status'], $p['revision']]);
		self::assertCount(1, $this->tables['lfcp_publications']);
	}

	public function testAnUnpublishDuringTheCoreCallVoidsTheBillsThePublishGets(): void {
		$service = $this->service();
		$voidedDuring = null;
		// The core is still creating the bills: the unpublish finds none under the key.
		$this->duringCreate = function () use ($service, &$voidedDuring): void {
			$voidedDuring = $service->unpublish(self::SPACE, self::RUN, 'Wrong month', 'synthetic-manager');
		};
		$result = $service->publish(self::SPACE, self::RUN, 'synthetic-manager');
		self::assertSame('voided', $voidedDuring['status']);
		$p = $result['publication'];
		self::assertSame(['voided', 'synthetic-manager', 'Wrong month'], [$p['status'], $p['voidedBy'], $p['voidReason']]);
		self::assertSame([1001, 1002, 1003, 1004, 1005], array_column($p['bills'], 'invoiceId'));
		self::assertSame(['cancelled'], array_values(array_unique(array_column($p['bills'], 'status'))));
		self::assertSame(['cancelled'], array_values(array_unique(array_column($this->core['lfcp:run:10:r1']['bills'], 'status'))));
		self::assertSame(['cancelled'], array_values(array_unique(array_column($this->tables['lfcp_publication_bills'], 'status'))));
		self::assertSame([['create', 'lfcp:run:10:r1'], ['void', 'lfcp:run:10:r1'], ['void', 'lfcp:run:10:r1']], $this->calls);

		// A republish takes the next revision: the payables are not doubled.
		$second = $service->publish(self::SPACE, self::RUN, 'synthetic-manager')['publication'];
		self::assertSame([2, 'published'], [$second['revision'], $second['status']]);
		$open = 0;
		foreach ($this->core as $state) {
			$open += count(array_filter($state['bills'], static fn (array $b): bool => $b['status'] !== 'cancelled'));
		}
		self::assertSame(5, $open);
	}

	public function testAnUnpublishThatMissedTheBillsOfAFinishedPublishIsRetried(): void {
		$service = $this->service();
		$this->refuse = 'module_disabled';
		$this->expectDomain('module_disabled', fn () => $service->publish(self::SPACE, self::RUN, 'x'));
		$this->refuse = null;
		// The unpublish asked the core before the retried publish created and recorded the bills.
		$this->duringVoid = function () use ($service): void {
			self::assertSame('published', $service->publish(self::SPACE, self::RUN, 'x')['publication']['status']);
		};
		$this->expectDomain('concurrent_change', fn () => $service->unpublish(self::SPACE, self::RUN, 'Wrong month', 'x'));
		self::assertSame('published', $service->list(self::SPACE, self::RUN)['publications'][0]['status']);
		$voided = $service->unpublish(self::SPACE, self::RUN, 'Wrong month', 'x');
		self::assertSame('voided', $voided['status']);
		self::assertSame(['cancelled'], array_values(array_unique(array_column($voided['bills'], 'status'))));
	}

	public function testOnlyApprovedCalculatedRunsArePublished(): void {
		$service = $this->service();
		$this->expectDomain('run_not_approved', fn () => $service->publish(self::SPACE, 11, 'x'));
		$this->expectDomain('run_imported', fn () => $service->publish(self::SPACE, 12, 'x'));
		$this->expectDomain('run_not_found', fn () => $service->publish(self::SPACE, 99, 'x'));
		$this->expectDomain('core_bill_api_unavailable', fn () => $this->service(false)->publish(self::SPACE, self::RUN, 'x'));
		$this->expectDomain('core_bill_api_unavailable', fn () => $this->service(false)->unpublish(self::SPACE, self::RUN, 'r', 'x'));
		$this->tables['lfcp_settings'][0]['pub_updated_at'] = null;
		$this->expectDomain('publication_not_configured', fn () => $service->publish(self::SPACE, self::RUN, 'x'));
		self::assertSame([], $this->calls);
		self::assertSame([], $this->tables['lfcp_publications'] ?? []);
	}

	public function testUnpublishThenRepublishUnderTheNextRevision(): void {
		$service = $this->service();
		$service->publish(self::SPACE, self::RUN, 'synthetic-manager');
		$this->paid = true;
		$this->expectDomain('invoice_not_cancellable', fn () => $service->unpublish(self::SPACE, self::RUN, 'Superseded', 'x'));
		self::assertSame('published', $service->list(self::SPACE, self::RUN)['publications'][0]['status']);
		$this->paid = false;
		$this->expectDomain('invalid_reason', fn () => $service->unpublish(self::SPACE, self::RUN, ' ', 'x'));
		$voided = $service->unpublish(self::SPACE, self::RUN, 'Superseded run', 'synthetic-manager');
		self::assertSame(['voided', 'synthetic-manager', 'Superseded run'], [$voided['status'], $voided['voidedBy'],
			$voided['voidReason']]);
		self::assertSame(['cancelled'], array_values(array_unique(array_column($voided['bills'], 'status'))));
		$this->expectDomain('publication_not_found', fn () => $service->unpublish(self::SPACE, self::RUN, 'again', 'x'));

		$second = $service->publish(self::SPACE, self::RUN, 'synthetic-manager');
		self::assertTrue($second['created']);
		self::assertSame([2, 'lfcp:run:10:r2'], [$second['publication']['revision'], $second['publication']['idempotencyKey']]);
		self::assertSame(['PDC_12345678909-2026-07-R2', 'PDC_11222333000181-2026-07-R2', 'FRRA_12345678909-2026-07-M-R2',
			'INSS_2026-07-R2', 'IRRF_2026-07-R2'], array_column($second['publication']['bills'], 'number'));
		self::assertSame(['published', 'voided'], array_column($service->list(self::SPACE, self::RUN)['publications'], 'status'));
	}

	public function testACompetenceHasOneActivePublication(): void {
		$service = $this->service();
		$service->publish(self::SPACE, self::RUN, 'x');
		// A superseding run approved later must wait for the first publication to be withdrawn.
		$this->tables['lfcp_runs'][0]['status'] = 'superseded';
		$this->tables['lfcp_runs'][1]['status'] = 'approved';
		$this->tables['lfcp_run_members'] = array_merge($this->tables['lfcp_run_members'], array_map(
			static fn (array $m): array => $m + ['run_id' => 11, 'space_id' => self::SPACE], BillPlannerTest::members()));
		$this->expectDomain('competence_already_published', fn () => $service->publish(self::SPACE, 11, 'x'));
		$service->unpublish(self::SPACE, self::RUN, 'Superseded by run 11', 'x');
		$next = $service->publish(self::SPACE, 11, 'x')['publication'];
		self::assertSame([11, 2, 'lfcp:run:11:r2'], [$next['runId'], $next['revision'], $next['idempotencyKey']]);
	}

	public function testUnpublishOfAPlanTheCoreNeverAcceptedVoidsIt(): void {
		$service = $this->service();
		$this->refuse = 'permission_denied';
		$this->expectDomain('permission_denied', fn () => $service->publish(self::SPACE, self::RUN, 'x'));
		$voided = $service->unpublish(self::SPACE, self::RUN, 'Not needed', 'x');
		self::assertSame('voided', $voided['status']);
		self::assertNull($voided['bills'][0]['invoiceId']);
	}

	/**
	 * Run 20, worked in October 2026 (paid in December, the FRRA month): member 1 releases June's reserve
	 * (run 10) plus its own; member 2 is a legal entity.
	 */
	private function settlementRun(int $released = 8333): void {
		$this->tables['lfcp_runs'][] = self::runRow(20, 'approved', ['competence' => '2026-10', 'revenue_competence' => '2026-11']);
		$cpf = ['member_id' => 1, 'tax_id' => '12345678909', 'production_cents' => 100000, 'frra_cents' => 8333,
			'allowance_cents' => 20000, 'gross_cents' => 71667, 'inss_cents' => 9000, 'irpf_cents' => 2000,
			'other_discounts_cents' => 5000, 'capital_cents' => 3000, 'annual_frra_cents' => 16666,
			'net_cents' => 71667 + 20000 + 16666 - 5000 - 9000 - 2000];
		foreach ([BillPlannerTest::members()[0], $cpf] as $m) {
			$this->tables['lfcp_run_members'][] = $m + ['run_id' => 20, 'space_id' => self::SPACE];
		}
		$this->tables['lfcp_run_lines'][] = ['id' => 1, 'run_id' => 20, 'space_id' => self::SPACE, 'line_no' => 1,
			'kind' => 'frra_release', 'line_key' => 'frra:10:1', 'identity' => null, 'member_id' => 1,
			'amount_cents' => $released, 'detail' => json_encode(['runId' => self::RUN, 'competence' => '2026-06',
				'revenueCompetence' => '2026-07', 'source' => 'calculated'])];
	}

	public function testTheSettlementMonthCountsThePublishedFrraBillsAsPaid(): void {
		$this->settlementRun();
		$service = $this->service();
		// June's FRRA bill must exist first (legacy: one accumulator, here one bill per month).
		$this->expectDomain('frra_source_not_published', fn () => $service->publish(self::SPACE, 20, 'x'));
		$service->publish(self::SPACE, self::RUN, 'x');
		$p = $service->publish(self::SPACE, 20, 'synthetic-manager')['publication'];
		self::assertSame(['production', 'production', 'inss', 'irpf'], array_column($p['bills'], 'kind'));
		self::assertSame('2026-12-08', $p['bills'][0]['dueOn']);
		$request = json_decode((string)end($this->tables['lfcp_publications'])['request'], true);
		self::assertSame([
			['description' => 'Bruto produção', 'amountMinor' => 71667, 'withholdings' => [
				['code' => 'INSS', 'label' => 'INSS', 'amountMinor' => 9000],
				['code' => 'IRRF', 'label' => 'IRRF', 'amountMinor' => 2000]]],
			['description' => 'FRRA Referente ao ano/mês: 2026-07', 'amountMinor' => 8333],
			['description' => 'FRRA Referente ao ano/mês: 2026-11', 'amountMinor' => 8333],
			['description' => 'Ajuda de custo', 'amountMinor' => 20000],
			['description' => 'Descontos (adiantamentos, desconto líquido)', 'amountMinor' => -2000],
			['description' => 'Integralização de cota parte', 'amountMinor' => -3000],
			['description' => 'FRRA pago na fatura FRRA_12345678909-2026-07-M', 'amountMinor' => -8333],
		], $request['bills'][0]['lines']);
		self::assertSame(92333 - 8333, $p['bills'][0]['totalCents']);
		// June's publication cannot be withdrawn while the settlement counts its FRRA bill as paid.
		$this->expectDomain('frra_year_settled', fn () => $service->unpublish(self::SPACE, self::RUN, 'Redo June', 'x'));
		$service->unpublish(self::SPACE, 20, 'Redo the settlement', 'x');
		self::assertSame('voided', $service->unpublish(self::SPACE, self::RUN, 'Redo June', 'x')['status']);
		// Its FRRA bill is cancelled now: the settlement is refused until June is published again.
		$this->expectDomain('frra_source_not_published', fn () => $service->publish(self::SPACE, 20, 'x'));
	}

	public function testTheSettlementRefusesAnFrraBillOfAnotherAmount(): void {
		$this->settlementRun(8000);
		$this->tables['lfcp_run_members'][array_key_last($this->tables['lfcp_run_members'])]['annual_frra_cents'] = 16333;
		$this->tables['lfcp_run_members'][array_key_last($this->tables['lfcp_run_members'])]['net_cents'] -= 333;
		$service = $this->service();
		$service->publish(self::SPACE, self::RUN, 'x');
		$this->expectDomain('publication_inconsistent_run', fn () => $service->publish(self::SPACE, 20, 'x'));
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
