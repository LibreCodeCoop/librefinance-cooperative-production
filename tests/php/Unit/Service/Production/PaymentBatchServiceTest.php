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
use OCA\LibreFinanceCooperativeProduction\Service\Production\MembersWithoutDestination;
use OCA\LibreFinanceCooperativeProduction\Service\Production\PaymentBatchService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\PublicationService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Payment batch of a published run against an in-memory database and a fake
 * LibreFinance that, like the core, refuses a bill already in a live batch.
 * Synthetic workspace, members, destinations and money only.
 */
final class PaymentBatchServiceTest extends DatabaseTestCase {
	private const SPACE = 7;
	private const RUN = 10;
	private const CPF = '52998224725';

	/** @var array<int, array<string, mixed>> core bills by id */
	private array $documents = [];
	/** @var array<int, ?array<string, mixed>> preferred destination by contact */
	private array $destinations = [];
	private bool $payeesRead = true;
	/** @var list<array<string, mixed>> createPaymentBatchFromPayables calls */
	private array $created = [];
	/** @var array<int, bool> bills in a live batch */
	private array $inBatch = [];
	private ?string $refuse = null;
	/** Runs inside the core call, before it answers */
	private ?\Closure $during = null;
	private int $now = 1775000000;

	protected function setUp(): void {
		$bill = static fn (string $number, int $contact, int $cents): array => ['number' => $number, 'contactId' => $contact,
			'categoryId' => 11, 'issueOn' => '2026-07-01', 'dueOn' => '2026-07-07',
			'lines' => [['description' => 'Producao', 'amountMinor' => $cents]]];
		$request = ['bills' => [$bill('PDC_2026-07_1', 500, 77784), $bill('PDC_2026-07_2', 501, 50000),
			$bill('PDC_2026-07_3', 502, 30000), $bill('FRRA_2026-07_1', 500, 8333)],
			'meta' => [['kind' => 'production', 'memberId' => 1], ['kind' => 'production', 'memberId' => 2],
				['kind' => 'production', 'memberId' => 3], ['kind' => 'frra', 'memberId' => 1]]];
		$this->tables = [
			'lfcp_members' => [
				['id' => 1, 'space_id' => self::SPACE, 'contact_id' => 500, 'tax_id' => self::CPF],
				['id' => 2, 'space_id' => self::SPACE, 'contact_id' => 501, 'tax_id' => '11222333000181'],
				['id' => 3, 'space_id' => self::SPACE, 'contact_id' => 502, 'tax_id' => '11144477735'],
			],
			'lfcp_runs' => [self::runRow(self::RUN, 'approved'), self::runRow(11, 'calculated'),
				self::runRow(12, 'approved', ['source' => 'imported']), self::runRow(13, 'approved', ['competence' => '2026-05'])],
			'lfcp_publications' => [['id' => 1, 'space_id' => self::SPACE, 'run_id' => self::RUN, 'competence' => '2026-06',
				'revision' => 1, 'op_key' => 'lfcp:run:10:r1', 'status' => 'published',
				'request' => json_encode($request, JSON_THROW_ON_ERROR), 'created_by' => 'synthetic-manager',
				'created_at' => 1, 'published_at' => 2]],
			'lfcp_publication_bills' => array_map(static fn (int $seq): array => ['id' => $seq + 1, 'publication_id' => 1,
				'space_id' => self::SPACE, 'seq' => $seq, 'invoice_id' => 1001 + $seq, 'number' => 'X', 'status' => 'issued',
				'total_cents' => [77784, 50000, 30000, 8333][$seq], 'withheld_cents' => 0, 'obligation_id' => null], [0, 1, 2, 3]),
		];
		$this->documents = [
			1001 => ['id' => 1001, 'status' => 'issued', 'totalMinor' => 77784, 'paidMinor' => 0],
			1002 => ['id' => 1002, 'status' => 'partially_paid', 'totalMinor' => 50000, 'paidMinor' => 20000],
			1003 => ['id' => 1003, 'status' => 'issued', 'totalMinor' => 30000, 'paidMinor' => 0],
			1004 => ['id' => 1004, 'status' => 'issued', 'totalMinor' => 8333, 'paidMinor' => 0],
		];
		$this->destinations = [
			500 => ['id' => 40, 'method' => 'pix_key', 'masked' => 'CPF ***.982.247-**', 'verified' => true,
				'destination' => ['method' => 'pix_key', 'keyType' => 'cpf', 'key' => self::CPF]],
			501 => ['id' => 41, 'method' => 'ted', 'masked' => 'Banco 756 ag 0001 cc ***45-6', 'verified' => false,
				'destination' => ['method' => 'ted', 'bankCode' => '756', 'branch' => '0001', 'account' => '12345',
					'accountDigit' => '6', 'accountType' => 'checking', 'holderName' => 'Cooperativa Sintetica',
					'holderTaxId' => '11222333000181']],
			502 => null,
		];
	}

	/** @param array<string, mixed> $values */
	private static function runRow(int $id, string $status, array $values = []): array {
		return $values + ['id' => $id, 'space_id' => self::SPACE, 'competence' => '2026-06', 'revenue_competence' => '2026-07',
			'source' => 'calculated', 'status' => $status, 'input_hash' => str_repeat('0', 64)];
	}

	private function finance(): FinanceApi {
		$finance = $this->createStub(FinanceApi::class);
		$finance->method('documents')->willReturnCallback(fn (int $space, string $module, array $ids, ?string $kind): array =>
			['documents' => array_values(array_filter($this->documents, static fn (array $d): bool => in_array($d['id'], $ids, true)))]);
		$finance->method('contactsByIds')->willReturnCallback(static fn (int $space, string $module, array $ids): array =>
			['contacts' => array_map(static fn (int $id): array => ['id' => $id, 'name' => 'Cooperado ' . $id], $ids)]);
		$finance->method('payeeDestinationStatus')->willReturnCallback(fn (int $space, string $module, array $ids): array =>
			['contacts' => array_map(function (int $id): array {
				$preferred = $this->destinations[$id] ?? null;
				if ($preferred !== null && !$this->payeesRead) {
					$preferred['destination'] = null;
				}
				return ['contactId' => $id, 'activeCount' => $preferred === null ? 0 : 1, 'preferred' => $preferred];
			}, $ids)]);
		$finance->method('createPaymentBatchFromPayables')->willReturnCallback(function (int $space, string $module,
			int $connection, string $description, int $at, array $items, bool $bankScheduling): array {
			if ($this->refuse !== null) {
				throw new DomainException($this->refuse);
			}
			foreach ($items as $item) {
				if (isset($this->inBatch[$item['invoiceId']])) {
					throw new DomainException('payable_in_other_batch');
				}
			}
			foreach ($items as $item) {
				$this->inBatch[$item['invoiceId']] = true;
			}
			$this->created[] = compact('module', 'connection', 'description', 'at', 'items', 'bankScheduling');
			if ($this->during !== null) {
				($this->during)();
			}
			$total = 0;
			foreach ($items as $item) {
				$doc = $this->documents[$item['invoiceId']];
				$total += $doc['totalMinor'] - $doc['paidMinor'];
			}
			return ['id' => 90 + count($this->created), 'status' => 'draft', 'itemCount' => count($items), 'totalCents' => $total];
		});
		return $finance;
	}

	private function service(): PaymentBatchService {
		$db = $this->db();
		$finance = $this->finance();
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$time->method('getDateTime')->willReturn(new DateTime('2026-07-20'));
		$runs = new RunRepository($db);
		return new PaymentBatchService($db, $finance, $time, $runs,
			new PublicationService($db, $finance, $time, $runs, new SettingsService($db, $finance, $time), billApi: true));
	}

	private function create(PaymentBatchService $service, bool $exclude = false, bool $again = false): array {
		return $service->create(self::SPACE, self::RUN, 3, 60, 1775100000, '', false, $exclude, $again, 'synthetic-manager');
	}

	public function testPreviewListsEachProductionBillWithItsOpenAmountAndMaskedDestination(): void {
		$preview = $this->service()->preview(self::SPACE, self::RUN);
		self::assertSame([1, 2, 3], array_column($preview['members'], 'memberId'));
		self::assertSame([77784, 30000, 30000], array_column($preview['members'], 'openCents'));
		self::assertSame(['pix_key', 'ted'], array_column(array_filter(array_column($preview['members'], 'destination')), 'method'));
		self::assertNull($preview['members'][2]['destination']);
		self::assertSame([3, 1, 107784, null], [$preview['payableCount'], $preview['withoutDestinationCount'],
			$preview['totalCents'], $preview['batch']]);
		// The full destination and the tax id never leave the module.
		$json = json_encode($preview, JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString(self::CPF, $json);
		self::assertStringNotContainsString('12345', $json);
	}

	public function testMembersWithoutDestinationRefuseUnlessLeftOut(): void {
		$service = $this->service();
		try {
			$this->create($service);
			self::fail('expected members_without_destination');
		} catch (MembersWithoutDestination $e) {
			self::assertSame([['memberId' => 3, 'contactId' => 502, 'name' => 'Cooperado 502']], $e->members);
		}
		self::assertSame([], $this->created);
		self::assertSame([], $this->tables['lfcp_payment_batches'] ?? []);

		$result = $this->create($service, exclude: true);
		self::assertTrue($result['created']);
		self::assertSame(['created', 91, 2, 107784], [$result['batch']['status'], $result['batch']['batchId'],
			$result['batch']['itemCount'], $result['batch']['totalCents']]);
		self::assertSame([['memberId' => 3, 'contactId' => 502, 'name' => 'Cooperado 502']], $result['batch']['excluded']);
		$items = $this->created[0]['items'];
		self::assertSame([1001, 1002], array_column($items, 'invoiceId'));
		self::assertSame([60, 60], array_column($items, 'counterAccountId'));
		self::assertSame([40, 41], array_column($items, 'destinationRef'));
		// The core pays each bill's open amount; the Pix key carries the member's tax id for the owner check.
		self::assertArrayNotHasKey('amountCents', $items[0]);
		self::assertSame(self::CPF, $items[0]['payeeTaxId']);
		self::assertArrayNotHasKey('payeeTaxId', $items[1]);
		self::assertSame(['librefinance_coop_production', 3, 'Producao cooperativista 2026-06', 1775100000],
			[$this->created[0]['module'], $this->created[0]['connection'], $this->created[0]['description'], $this->created[0]['at']]);
	}

	public function testASecondRequestReturnsTheBatchAndAgainAsksTheCore(): void {
		$service = $this->service();
		$this->destinations[502] = $this->destinations[500];
		$first = $this->create($service);
		$second = $this->create($service);
		self::assertFalse($second['created']);
		self::assertSame($first['batch'], $second['batch']);
		self::assertCount(1, $this->created);
		self::assertSame($first['batch'], $service->preview(self::SPACE, self::RUN)['batch']);
		// The first batch is still live in the core: a new one is refused there and nothing is stored.
		$this->expectDomain('payable_in_other_batch', fn () => $this->create($service, again: true));
		self::assertCount(1, $this->tables['lfcp_payment_batches']);
		// Cancelled in LibreFinance: again creates a new batch.
		$this->inBatch = [];
		$third = $this->create($service, again: true);
		self::assertTrue($third['created']);
		self::assertSame(92, $third['batch']['batchId']);
	}

	public function testAPendingRequestBlocksUntilItExpires(): void {
		$service = $this->service();
		$this->tables['lfcp_payment_batches'] = [['id' => 5, 'space_id' => self::SPACE, 'run_id' => self::RUN,
			'publication_id' => 1, 'status' => 'pending', 'batch_id' => null, 'item_count' => 0, 'total_cents' => 0,
			'excluded' => null, 'created_by' => 'other', 'created_at' => $this->now - 10]];
		$this->expectDomain('payment_batch_in_progress', fn () => $this->create($service, exclude: true));
		$this->now += PaymentBatchService::PENDING_TTL;
		$result = $this->create($service, exclude: true);
		self::assertTrue($result['created']);
		// The expired request's row is kept (a late completion records its batch there).
		self::assertSame(['pending', 'created'], array_column($this->tables['lfcp_payment_batches'], 'status'));
		self::assertSame($result['batch'], $service->preview(self::SPACE, self::RUN)['batch']);
		self::assertSame('created', $result['batch']['status']);
	}

	public function testALateCompletionRecordsItsOwnBatch(): void {
		$service = $this->service();
		// While the core answers, the request expires and another one stores its pending row.
		$this->during = function (): void {
			$this->now += PaymentBatchService::PENDING_TTL;
			$this->tables['lfcp_payment_batches'][] = ['id' => 50, 'space_id' => self::SPACE, 'run_id' => self::RUN,
				'publication_id' => 1, 'status' => 'pending', 'batch_id' => null, 'item_count' => 0, 'total_cents' => 0,
				'excluded' => null, 'created_by' => 'other', 'created_at' => $this->now];
		};
		$result = $this->create($service, exclude: true);
		self::assertTrue($result['created']);
		self::assertSame('created', $result['batch']['status']);
		self::assertSame(91, $result['batch']['batchId']);
		self::assertNotSame(50, $result['batch']['id']);
		self::assertSame(91, $service->preview(self::SPACE, self::RUN)['batch']['batchId']);
	}

	public function testACoreRefusalLeavesNothingStored(): void {
		$service = $this->service();
		$this->refuse = 'payment_capability_unsupported';
		$this->expectDomain('payment_capability_unsupported', fn () => $this->create($service, exclude: true));
		self::assertSame([], $this->tables['lfcp_payment_batches']);
		self::assertNull($service->preview(self::SPACE, self::RUN)['batch']);
	}

	public function testMaskedDestinationsOnlyRefuseTheBatch(): void {
		$this->payeesRead = false;
		$this->expectDomain('payees_read_required', fn () => $this->create($this->service(), exclude: true));
		self::assertSame([], $this->created);
	}

	public function testOnlyOpenProductionBillsArePaid(): void {
		$this->documents[1001]['status'] = 'paid';
		$this->documents[1001]['paidMinor'] = 77784;
		$this->documents[1002]['status'] = 'cancelled';
		$this->destinations[502] = $this->destinations[500];
		$service = $this->service();
		self::assertSame([false, false, true], array_column($service->preview(self::SPACE, self::RUN)['members'], 'payable'));
		$this->create($service);
		self::assertSame([1003], array_column($this->created[0]['items'], 'invoiceId'));
		$this->documents[1003]['status'] = 'paid';
		$this->expectDomain('payment_batch_empty', fn () => $this->create($service, again: true));
	}

	public function testOnlyAnApprovedPublishedCalculatedRun(): void {
		$service = $this->service();
		$this->expectDomain('run_not_approved', fn () => $service->preview(self::SPACE, 11));
		$this->expectDomain('run_imported', fn () => $service->preview(self::SPACE, 12));
		$this->expectDomain('run_not_published', fn () => $service->preview(self::SPACE, 13));
		$this->tables['lfcp_publications'][0]['status'] = 'voided';
		$this->expectDomain('run_not_published', fn () => $this->create($service, exclude: true));
		$this->expectDomain('run_not_found', fn () => $service->preview(self::SPACE, 99));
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
