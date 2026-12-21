<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Production;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Application;
use OCA\LibreFinanceCooperativeProduction\Domain\Publication\BillPlanner;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Payment batch (lote de pagamento) of the members' net production, from the
 * production bills (PDC) of a run's active publication, through
 * FinanceApi::createPaymentBatchFromPayables.
 *
 * Only a DRAFT batch is created: nothing is submitted, approved or sent here;
 * a person submits it in LibreFinance (Finanças > Pagamentos) and the
 * workspace's approval rule applies. One item per member whose production
 * bill is still open, for its open amount, to the member's preferred payment
 * destination (FinanceApi::payeeDestinationStatus). A member without one
 * refuses the request (members_without_destination, listing them) unless the
 * caller asks to leave them out.
 *
 * A request is stored as pending (lfcp_payment_batches) under the
 * competence's guard row before the core call and then gets the batch id; a
 * second request returns the stored batch unless `again` is asked (for a
 * batch cancelled in LibreFinance). The core itself refuses a bill that is
 * already in another live batch (payable_in_other_batch), so a lost or
 * repeated request never pays a member twice. A pending row older than
 * PENDING_TTL seconds (an interrupted request) no longer blocks a retry; it
 * is kept, so a late completion still records its batch on its own row.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionPaymentBatchPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionPaymentBatchResult from ResponseDefinitions
 */
final class PaymentBatchService {
	public const PENDING = 'pending';
	public const CREATED = 'created';
	public const PENDING_TTL = 600;
	private const TABLE = 'lfcp_payment_batches';
	private const CHUNK = 500;
	private const OPEN_STATUSES = ['issued', 'partially_paid'];

	public function __construct(
		private IDBConnection $db,
		private FinanceApi $finance,
		private ITimeFactory $time,
		private RunRepository $runs,
		private PublicationService $publications,
		private ?LoggerInterface $logger = null,
	) {
	}

	/**
	 * What a batch of the run would pay: one row per member production bill,
	 * with the open amount and the preferred destination (masked).
	 *
	 * @return LibreFinanceCooperativeProductionPaymentBatchPreview
	 */
	public function preview(int $spaceId, int $runId): array {
		$this->requireCoreApi();
		[$run, $publication] = $this->source($spaceId, $runId);
		$members = $this->members($spaceId, $publication);
		$payable = array_values(array_filter($members, static fn (array $m): bool => $m['payable']));
		$withDestination = array_values(array_filter($payable, static fn (array $m): bool => $m['destination'] !== null));
		return [
			'runId' => $runId,
			'competence' => (string)$run['competence'],
			'publicationId' => (int)$publication['id'],
			'members' => array_map(static function (array $m): array {
				unset($m['fullDestination'], $m['taxId']);
				return $m;
			}, $members),
			'payableCount' => count($payable),
			'withoutDestinationCount' => count($payable) - count($withDestination),
			'totalCents' => array_sum(array_column($withDestination, 'openCents')),
			'batch' => $this->latest($spaceId, $runId),
		];
	}

	/**
	 * Create the draft batch of the run (created true), or return the one
	 * already created for it (created false) unless $again.
	 *
	 * @return LibreFinanceCooperativeProductionPaymentBatchResult
	 */
	public function create(int $spaceId, int $runId, int $connectionId, int $counterAccountId, int $scheduledAt,
		string $description, bool $bankScheduling, bool $excludeWithoutDestination, bool $again, string $uid): array {
		$this->requireCoreApi();
		[$run, $publication] = $this->source($spaceId, $runId);
		$competence = (string)$run['competence'];
		$description = trim($description) === '' ? 'Producao cooperativista ' . $competence : trim($description);
		$latest = $this->latest($spaceId, $runId);
		if ($latest !== null && $latest['status'] === self::CREATED && !$again) {
			return ['created' => false, 'batch' => $latest];
		}

		$members = array_values(array_filter($this->members($spaceId, $publication),
			static fn (array $m): bool => $m['payable']));
		$without = array_values(array_filter($members, static fn (array $m): bool => $m['destination'] === null));
		if ($without !== [] && !$excludeWithoutDestination) {
			throw new MembersWithoutDestination(array_map(static fn (array $m): array => [
				'memberId' => $m['memberId'], 'contactId' => $m['contactId'], 'name' => $m['name'],
			], $without));
		}
		$items = [];
		foreach ($members as $m) {
			if ($m['destination'] === null) {
				continue;
			}
			if ($m['fullDestination'] === null) {
				// Masked only: the caller may not read payment destinations (payees.read).
				throw new DomainException('payees_read_required');
			}
			$item = [
				// No amount: the core pays the bill's open amount, as it computes it.
				'invoiceId' => $m['invoiceId'],
				'counterAccountId' => $counterAccountId,
				'destination' => $m['fullDestination'],
				'destinationRef' => $m['destination']['id'],
				'contactId' => $m['contactId'],
				'description' => 'Producao ' . $competence,
			];
			// A Pix key carries no holder: the member's tax id lets the core check the key owner.
			if ($m['destination']['method'] === 'pix_key' && $m['taxId'] !== '') {
				$item['payeeTaxId'] = $m['taxId'];
			}
			$items[] = $item;
		}
		if ($items === []) {
			throw new DomainException('payment_batch_empty');
		}
		$excluded = array_map(static fn (array $m): array => ['memberId' => $m['memberId'],
			'contactId' => $m['contactId'], 'name' => $m['name']], $without);

		$rowId = $this->reserve($spaceId, $competence, $runId, (int)$publication['id'], $again, $uid);
		try {
			$batch = $this->finance->createPaymentBatchFromPayables($spaceId, Application::APP_ID, $connectionId,
				$description, $scheduledAt, $items, $bankScheduling);
		} catch (Throwable $e) {
			$this->drop($spaceId, $rowId);
			throw $e;
		}
		try {
			$this->record($spaceId, $rowId, $batch, count($items), $excluded);
		} catch (Throwable $e) {
			// The draft exists in LibreFinance but is not linked here: its id is logged so that it can be found
			// (or cancelled) on the payments screen; a retry is refused by the core while it is live.
			$this->logger?->error('Payment batch {batchId} of run {runId} was created but could not be recorded',
				['app' => Application::APP_ID, 'batchId' => (int)$batch['id'], 'runId' => $runId, 'exception' => $e]);
			throw $e;
		}
		return ['created' => true, 'batch' => $this->format($this->row($spaceId, $rowId))];
	}

	/**
	 * @param array<string, mixed> $batch
	 * @param list<array{memberId: int, contactId: int, name: ?string}> $excluded
	 */
	private function record(int $spaceId, int $rowId, array $batch, int $itemCount, array $excluded): void {
		$q = $this->db->getQueryBuilder();
		$q->update(self::TABLE)
			->set('status', $q->createNamedParameter(self::CREATED))
			->set('batch_id', $q->createNamedParameter((int)$batch['id'], IQueryBuilder::PARAM_INT))
			->set('item_count', $q->createNamedParameter((int)($batch['itemCount'] ?? $itemCount), IQueryBuilder::PARAM_INT))
			->set('total_cents', $q->createNamedParameter((int)($batch['totalCents']
				?? 0), IQueryBuilder::PARAM_INT))
			->set('excluded', $q->createNamedParameter(json_encode($excluded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)))
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)));
		// By this request's own row, which a later request never removes: a completion after PENDING_TTL
		// still records its batch.
		$q->executeStatement();
	}

	/** The payment batch FinanceApi methods (LibreFinance 0.18.64 or later). */
	private function requireCoreApi(): void {
		if (!method_exists($this->finance, 'createPaymentBatchFromPayables')
			|| !method_exists($this->finance, 'payeeDestinationStatus')) {
			throw new DomainException('core_payment_api_unavailable');
		}
	}

	/**
	 * The approved calculated run and its published publication.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
	 */
	private function source(int $spaceId, int $runId): array {
		$run = $this->runs->run($spaceId, $runId);
		if ($run['source'] !== RunRepository::SOURCE_CALCULATED) {
			throw new DomainException('run_imported');
		}
		if ($run['status'] !== RunRepository::APPROVED) {
			throw new DomainException('run_not_approved');
		}
		foreach ($this->publications->list($spaceId, $runId)['publications'] as $publication) {
			if ($publication['status'] === 'published') {
				return [$run, $publication];
			}
		}
		throw new DomainException('run_not_published');
	}

	/**
	 * One row per production bill of the publication, in bill order.
	 *
	 * @param array<string, mixed> $publication
	 * @return list<array<string, mixed>>
	 */
	private function members(int $spaceId, array $publication): array {
		$bills = array_values(array_filter($publication['bills'], static fn (array $b): bool =>
			$b['kind'] === BillPlanner::KIND_PRODUCTION && $b['invoiceId'] !== null && $b['memberId'] !== null));
		if ($bills === []) {
			return [];
		}
		$documents = [];
		foreach (array_chunk(array_column($bills, 'invoiceId'), self::CHUNK) as $chunk) {
			foreach ($this->finance->documents($spaceId, Application::APP_ID, $chunk, 'bill')['documents'] ?? [] as $doc) {
				$documents[(int)$doc['id']] = $doc;
			}
		}
		$contactIds = array_values(array_unique(array_column($bills, 'contactId')));
		$names = [];
		$destinations = [];
		foreach (array_chunk($contactIds, self::CHUNK) as $chunk) {
			foreach ($this->finance->contactsByIds($spaceId, Application::APP_ID, $chunk)['contacts'] ?? [] as $contact) {
				$names[(int)$contact['id']] = (string)$contact['name'];
			}
			foreach ($this->finance->payeeDestinationStatus($spaceId, Application::APP_ID, $chunk)['contacts'] ?? [] as $status) {
				$destinations[(int)$status['contactId']] = $status;
			}
		}
		$taxIds = $this->taxIds($spaceId, array_values(array_unique(array_column($bills, 'memberId'))));
		$out = [];
		foreach ($bills as $bill) {
			$invoiceId = (int)$bill['invoiceId'];
			$contactId = (int)$bill['contactId'];
			$doc = $documents[$invoiceId] ?? null;
			$status = $doc === null ? 'not_found' : (string)$doc['status'];
			$total = $doc === null ? (int)$bill['totalCents'] : (int)$doc['totalMinor'];
			$open = $doc === null ? 0 : max(0, $total - (int)($doc['paidMinor'] ?? 0));
			$preferred = $destinations[$contactId]['preferred'] ?? null;
			$out[] = [
				'memberId' => (int)$bill['memberId'],
				'contactId' => $contactId,
				'name' => $names[$contactId] ?? null,
				'invoiceId' => $invoiceId,
				'number' => (string)$bill['number'],
				'netCents' => $total,
				'openCents' => $open,
				'billStatus' => $status,
				'payable' => $open > 0 && in_array($status, self::OPEN_STATUSES, true),
				'activeDestinations' => (int)($destinations[$contactId]['activeCount'] ?? 0),
				'destination' => $preferred === null ? null : [
					'id' => (int)$preferred['id'],
					'method' => (string)$preferred['method'],
					'masked' => (string)$preferred['masked'],
					'verified' => (bool)$preferred['verified'],
				],
				'fullDestination' => $preferred['destination'] ?? null,
				'taxId' => $taxIds[(int)$bill['memberId']] ?? '',
			];
		}
		return $out;
	}

	/**
	 * @param list<int> $memberIds
	 * @return array<int, string>
	 */
	private function taxIds(int $spaceId, array $memberIds): array {
		$out = [];
		foreach (array_chunk($memberIds, self::CHUNK) as $chunk) {
			$q = $this->db->getQueryBuilder();
			$q->select('id', 'tax_id')->from('lfcp_members')
				->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->in('id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
				$out[(int)$row['id']] = (string)$row['tax_id'];
			}
		}
		return $out;
	}

	/** Store the pending request under the competence's guard row; @return int its id */
	private function reserve(int $spaceId, string $competence, int $runId, int $publicationId, bool $again, string $uid): int {
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			$this->runs->lock($spaceId, $competence);
			foreach ($this->rows($spaceId, $runId) as $row) {
				if ($row['status'] === self::PENDING && $now - (int)$row['created_at'] < self::PENDING_TTL) {
					throw new DomainException('payment_batch_in_progress');
				}
				if ($row['status'] === self::CREATED && !$again) {
					throw new DomainException('concurrent_change');
				}
			}
			// An expired pending row (an interrupted request) no longer blocks and is kept, so that a late
			// completion still records its batch; the core refuses a bill already in a live batch.
			$q = $this->db->getQueryBuilder();
			$q->insert(self::TABLE)->values([
				'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
				'run_id' => $q->createNamedParameter($runId, IQueryBuilder::PARAM_INT),
				'publication_id' => $q->createNamedParameter($publicationId, IQueryBuilder::PARAM_INT),
				'status' => $q->createNamedParameter(self::PENDING),
				'item_count' => $q->createNamedParameter(0, IQueryBuilder::PARAM_INT),
				'total_cents' => $q->createNamedParameter(0, IQueryBuilder::PARAM_INT),
				'created_by' => $q->createNamedParameter($uid),
				'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			]);
			$q->executeStatement();
			$id = $q->getLastInsertId();
			$this->db->commit();
			return $id;
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw RunRepository::concurrent($e);
		}
	}

	private function drop(int $spaceId, int $rowId): void {
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('status', $q->createNamedParameter(self::PENDING)));
		$q->executeStatement();
	}

	/** @return list<array<string, mixed>> the run's request rows, newest first */
	private function rows(int $spaceId, int $runId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('run_id', $q->createNamedParameter($runId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC');
		$rows = $q->executeQuery()->fetchAllAssociative();
		usort($rows, static fn (array $a, array $b): int => (int)$b['id'] <=> (int)$a['id']);
		return $rows;
	}

	/** @return array<string, mixed> */
	private function row(int $spaceId, int $rowId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)));
		$row = $q->executeQuery()->fetchAssociative();
		if ($row === false) {
			throw new DomainException('concurrent_change');
		}
		return $row;
	}

	/**
	 * The run's newest created batch, else its newest request.
	 *
	 * @return array{id: int, status: string, batchId: ?int, itemCount: int, totalCents: int, excluded: list<array{memberId: int, contactId: int, name: ?string}>, createdBy: string, createdAt: int}|null
	 */
	private function latest(int $spaceId, int $runId): ?array {
		$rows = $this->rows($spaceId, $runId);
		foreach ($rows as $row) {
			if ($row['status'] === self::CREATED) {
				return $this->format($row);
			}
		}
		return $rows === [] ? null : $this->format($rows[0]);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{id: int, status: string, batchId: ?int, itemCount: int, totalCents: int, excluded: list<array{memberId: int, contactId: int, name: ?string}>, createdBy: string, createdAt: int}
	 */
	private function format(array $row): array {
		return [
			'id' => (int)$row['id'],
			'status' => (string)$row['status'],
			'batchId' => ($row['batch_id'] ?? null) === null ? null : (int)$row['batch_id'],
			'itemCount' => (int)$row['item_count'],
			'totalCents' => (int)$row['total_cents'],
			'excluded' => ($row['excluded'] ?? null) === null ? []
				: json_decode((string)$row['excluded'], true, 4, JSON_THROW_ON_ERROR),
			'createdBy' => (string)$row['created_by'],
			'createdAt' => (int)$row['created_at'],
		];
	}
}
