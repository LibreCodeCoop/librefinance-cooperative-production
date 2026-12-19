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
use OCA\LibreFinanceCooperativeProduction\Domain\Production\MemberDeductions;
use OCA\LibreFinanceCooperativeProduction\Domain\Publication\BillPlanner;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Throwable;

/**
 * Publication of an approved calculated run as LibreFinance bills through
 * FinanceApi::createModuleBills, and its withdrawal (voidModuleBills).
 *
 * A publication is planned and stored first (lfcp_publications, status
 * pending, with the exact request and its idempotency key
 * `lfcp:run:<runId>:r<revision>`) inside a transaction that holds the
 * competence's guard row; the core is called after that commit, outside any
 * open transaction; its result is then recorded (published, one
 * lfcp_publication_bills row per bill). When recording fails, or the call's
 * outcome is unknown, the pending row stays and a retry sends the same
 * request under the same key: the core replays it. A refusal of the request
 * itself (the core creates all or nothing) drops the pending row, so the
 * next attempt plans again under the same revision. A competence has at most
 * one active (pending or published) publication. Unpublishing voids the
 * bills (refused by the core while any is paid) and keeps the row as voided;
 * a later publication of the competence takes the next revision, whose bill
 * numbers carry `-R<n>` because cancelled numbers stay reserved. An
 * unpublish of a pending row while its publish is in the core call marks it
 * voided; that publish then voids the bills the core created. Callers pass
 * the FinanceApi module gate first.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionPublication from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionPublicationList from ResponseDefinitions
 */
final class PublicationService {
	public const PENDING = 'pending';
	public const PUBLISHED = 'published';
	public const VOIDED = 'voided';
	private const TABLE = 'lfcp_publications';
	private const BILLS = 'lfcp_publication_bills';
	/**
	 * Errors that say nothing about what the key holds (raised before the
	 * core looks at it, or transient): the pending plan is kept for a retry.
	 */
	private const KEEP_ERRORS = ['permission_denied', 'module_disabled', 'module_not_found', 'space_not_found',
		'authentication_required', 'idempotency_conflict', 'invalid_idempotency_key', 'concurrent_change'];

	public function __construct(
		private IDBConnection $db,
		private FinanceApi $finance,
		private ITimeFactory $time,
		private RunRepository $runs,
		private SettingsService $settings,
		private BillPlanner $planner = new BillPlanner(),
		private ?bool $billApi = null,
	) {
	}

	/**
	 * Publish an approved calculated run. The first call creates the bills
	 * (created true); a repeated call returns the publication unchanged, and
	 * after an interrupted call it completes it (the core replays the key).
	 *
	 * @return array{created: bool, publication: LibreFinanceCooperativeProductionPublication}
	 */
	public function publish(int $spaceId, int $runId, string $uid): array {
		$this->requireBillApi();
		self::requirePublishable($this->runs->run($spaceId, $runId));
		$this->db->beginTransaction();
		try {
			$run = $this->runs->run($spaceId, $runId);
			$competence = (string)$run['competence'];
			$this->runs->lock($spaceId, $competence);
			self::requirePublishable($this->runs->run($spaceId, $runId));
			$active = $this->active($spaceId, $competence);
			if ($active !== null && (int)$active['run_id'] !== $runId) {
				throw new DomainException('competence_already_published');
			}
			if ($active !== null && $active['status'] === self::PUBLISHED) {
				$this->db->commit();
				return ['created' => false, 'publication' => $this->view($spaceId, $active)];
			}
			$publication = $active ?? $this->plan($spaceId, $run, $uid);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw RunRepository::concurrent($e);
		}

		$request = self::request($publication);
		try {
			$result = $this->finance->createModuleBills($spaceId, Application::APP_ID, (string)$publication['op_key'],
				$request['bills']);
		} catch (DomainException $e) {
			if (!in_array($e->getMessage(), self::KEEP_ERRORS, true)) {
				// The core creates all or nothing and replays a key that holds bills: nothing exists under it.
				$this->dropPending($spaceId, (int)$publication['id']);
			}
			throw $e;
		}
		$this->record($spaceId, (int)$publication['id'], $competence, $result['bills'] ?? [], self::PUBLISHED, null, null);
		$row = $this->find($spaceId, (int)$publication['id']);
		if ($row['status'] === self::VOIDED) {
			// Unpublished while the core call was in flight: the unpublish found no bills under the
			// key and marked the plan voided, then the core created them. Void them now (idempotent
			// in the core), so a later revision never doubles the payables.
			$voided = $this->finance->voidModuleBills($spaceId, Application::APP_ID, (string)$row['op_key'],
				(string)$row['void_reason']);
			$this->record($spaceId, (int)$row['id'], $competence, $voided['bills'] ?? [], self::VOIDED,
				($row['voided_by'] ?? null) === null ? null : (string)$row['voided_by'], (string)$row['void_reason']);
			$row = $this->find($spaceId, (int)$row['id']);
		}
		return ['created' => !($result['replayed'] ?? false), 'publication' => $this->view($spaceId, $row)];
	}

	/**
	 * Void the bills of the run's active publication (the core refuses while
	 * any of them is paid, allocated or settled) and mark it voided. The run
	 * stays approved; publish it again, or publish a superseding run, under
	 * the next revision.
	 *
	 * @return LibreFinanceCooperativeProductionPublication
	 */
	public function unpublish(int $spaceId, int $runId, string $reason, string $uid): array {
		$this->requireBillApi();
		$reason = trim($reason);
		if ($reason === '' || mb_strlen($reason) > 255 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
			throw new DomainException('invalid_reason');
		}
		$run = $this->runs->run($spaceId, $runId);
		$publication = null;
		foreach ($this->rows($spaceId, $runId) as $row) {
			if (in_array($row['status'], [self::PENDING, self::PUBLISHED], true)) {
				$publication = $row;
			}
		}
		if ($publication === null) {
			throw new DomainException('publication_not_found');
		}
		$this->requireNotOffset($spaceId, (int)$publication['id']);
		$expect = null;
		try {
			$result = $this->finance->voidModuleBills($spaceId, Application::APP_ID, (string)$publication['op_key'], $reason);
		} catch (DomainException $e) {
			if ($e->getMessage() !== 'module_bills_not_found' || $publication['status'] !== self::PENDING) {
				throw $e;
			}
			// A pending publication whose request the core never accepted (or whose publish is still in
			// flight: that publish voids the bills it gets). Only while the row is still pending: a publish
			// that recorded its bills meanwhile makes this concurrent_change, and a retry voids them.
			$result = ['bills' => []];
			$expect = self::PENDING;
		}
		$this->record($spaceId, (int)$publication['id'], (string)$run['competence'], $result['bills'] ?? [], self::VOIDED,
			$uid, $reason, $expect);
		return $this->view($spaceId, $this->find($spaceId, (int)$publication['id']));
	}

	/**
	 * Every publication of a run, newest first.
	 *
	 * @return LibreFinanceCooperativeProductionPublicationList
	 */
	public function list(int $spaceId, int $runId): array {
		$this->runs->run($spaceId, $runId);
		return ['runId' => $runId, 'publications' => array_map(fn (array $row): array => $this->view($spaceId, $row),
			array_reverse($this->rows($spaceId, $runId)))];
	}

	private function requireBillApi(): void {
		if (!($this->billApi ?? (method_exists($this->finance, 'createModuleBills')
			&& method_exists($this->finance, 'voidModuleBills')))) {
			throw new DomainException('core_bill_api_unavailable');
		}
	}

	/** @param array<string, mixed> $run */
	private static function requirePublishable(array $run): void {
		if ($run['source'] !== RunRepository::SOURCE_CALCULATED) {
			throw new DomainException('run_imported');
		}
		if ($run['status'] !== RunRepository::APPROVED) {
			throw new DomainException('run_not_approved');
		}
	}

	/**
	 * Plan the bills of the run and store them as a pending publication under
	 * the competence's next revision. Called with the guard row locked.
	 *
	 * @param array<string, mixed> $run
	 * @return array<string, mixed> the new row
	 */
	private function plan(int $spaceId, array $run, string $uid): array {
		$competence = (string)$run['competence'];
		$revision = 1;
		foreach ($this->rows($spaceId, null, $competence) as $row) {
			$revision = max($revision, (int)$row['revision'] + 1);
		}
		$contacts = [];
		$q = $this->db->getQueryBuilder();
		$q->select('id', 'contact_id')->from('lfcp_members')
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		foreach ($q->executeQuery()->fetchAllAssociative() as $member) {
			$contacts[(int)$member['id']] = (int)$member['contact_id'];
		}
		// The counted liquid discounts and advances of each member: one negative line each.
		$deductions = [];
		foreach ($this->runs->rows('lfcp_run_lines', $spaceId, (int)$run['id']) as $line) {
			if (!in_array($line['kind'], [MemberDeductions::KIND_LIQUID_DISCOUNT, MemberDeductions::KIND_ADVANCE], true)
				|| ($line['member_id'] ?? null) === null) {
				continue;
			}
			$detail = ($line['detail'] ?? null) === null || $line['detail'] === ''
				? [] : json_decode((string)$line['detail'], true, 8, JSON_THROW_ON_ERROR);
			$deductions[(int)$line['member_id']][] = ['kind' => (string)$line['kind'],
				'amountCents' => (int)$line['amount_cents'],
				'number' => isset($detail['number']) ? (string)$detail['number'] : null,
				'date' => isset($detail['dueOn']) ? (string)$detail['dueOn']
					: (isset($detail['bookedOn']) ? (string)$detail['bookedOn'] : null),
				'journalId' => ($line['journal_id'] ?? null) === null ? null : (int)$line['journal_id']];
		}
		$issueOn = $this->time->getDateTime()->format('Y-m-d');
		$members = $this->runs->rows('lfcp_run_members', $spaceId, (int)$run['id']);
		[$annual, $offsetPublications] = $this->frraSettlement($spaceId, (int)$run['id'], $members);
		$plan = $this->planner->plan(
			['id' => (int)$run['id'], 'competence' => $competence, 'revenueCompetence' => (string)$run['revenue_competence']],
			$members, $contacts, $this->settings->publication($spaceId), $this->settings->settings($spaceId)->paymentDay,
			$issueOn, $revision, $deductions, $annual);
		$values = [
			'space_id' => $spaceId,
			'run_id' => (int)$run['id'],
			'competence' => $competence,
			'revision' => $revision,
			'op_key' => 'lfcp:run:' . (int)$run['id'] . ':r' . $revision,
			'status' => self::PENDING,
			'request' => json_encode(['bills' => $plan['bills'], 'meta' => $plan['meta']]
				+ ($offsetPublications === [] ? [] : ['frraOffsets' => $offsetPublications]),
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			'created_by' => $uid,
			'created_at' => $this->time->getTime(),
		];
		$q = $this->db->getQueryBuilder();
		$q->insert(self::TABLE);
		foreach ($values as $column => $value) {
			$q->setValue($column, $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
		}
		$q->executeStatement();
		return ['id' => $q->getLastInsertId()] + $values + ['published_at' => null, 'voided_by' => null, 'voided_at' => null,
			'void_reason' => null];
	}

	/**
	 * The FRRA settlement month of a run (its statements carry the released
	 * FRRA): per member, the released reserves of the earlier months (the
	 * run's frra_release lines) and the FRRA bills the published runs of
	 * those months already created for them, which pay that part and become
	 * negative lines of the production bill. Every calculated source run
	 * with a release must be published, with the member's FRRA bill of the
	 * same amount (frra_source_not_published otherwise: publish the months
	 * in order). Imported closings have no FRRA bill here: their reserve is
	 * paid by the production bill.
	 *
	 * @param list<array<string, mixed>> $members lfcp_run_members rows of the run
	 * @return array{0: array<int, array{lines: list<array{revenue: string, cents: int}>, offsets: list<array{number: string, cents: int}>}>, 1: list<int>}
	 *     the planner's settlement input and the publications whose FRRA bills it offsets
	 */
	private function frraSettlement(int $spaceId, int $runId, array $members): array {
		$settled = false;
		foreach ($members as $m) {
			$settled = $settled || ($m['annual_frra_cents'] ?? null) !== null;
		}
		if (!$settled) {
			return [[], []];
		}
		$annual = [];
		$sources = [];
		foreach ($this->runs->rows('lfcp_run_lines', $spaceId, $runId) as $line) {
			if ($line['kind'] !== 'frra_release') {
				continue;
			}
			$detail = json_decode((string)$line['detail'], true, 8, JSON_THROW_ON_ERROR);
			$memberId = (int)$line['member_id'];
			$annual[$memberId] ??= ['lines' => [], 'offsets' => []];
			$annual[$memberId]['lines'][] = ['revenue' => (string)$detail['revenueCompetence'],
				'cents' => (int)$line['amount_cents']];
			if ($detail['source'] === RunRepository::SOURCE_CALCULATED) {
				$sources[(int)$detail['runId']][$memberId] = (int)$line['amount_cents'];
			}
		}
		$publications = [];
		ksort($sources);
		foreach ($sources as $sourceRunId => $released) {
			$published = null;
			foreach ($this->rows($spaceId, $sourceRunId) as $row) {
				if ($row['status'] === self::PENDING) {
					throw new DomainException('frra_source_not_published');
				}
				if ($row['status'] === self::PUBLISHED) {
					$published = $row;
				}
			}
			if ($published === null) {
				throw new DomainException('frra_source_not_published');
			}
			$bills = [];
			foreach ($this->view($spaceId, $published)['bills'] as $bill) {
				if ($bill['kind'] === BillPlanner::KIND_FRRA && $bill['status'] !== 'cancelled') {
					$bills[(int)$bill['memberId']] = $bill;
				}
			}
			ksort($released);
			foreach ($released as $memberId => $cents) {
				$bill = $bills[$memberId] ?? throw new DomainException('frra_source_not_published');
				if ($bill['totalCents'] !== $cents) {
					throw new DomainException('publication_inconsistent_run');
				}
				$annual[$memberId]['offsets'][] = ['number' => $bill['number'], 'cents' => $cents];
			}
			$publications[] = (int)$published['id'];
		}
		return [$annual, $publications];
	}

	/**
	 * Refuse to void a publication whose FRRA bills an active FRRA
	 * settlement publication counts as paid (frra_year_settled): unpublish
	 * the settlement month first.
	 */
	private function requireNotOffset(int $spaceId, int $publicationId): void {
		$q = $this->db->getQueryBuilder();
		$q->select('id', 'status', 'request')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->in('status', $q->createNamedParameter([self::PENDING, self::PUBLISHED],
				IQueryBuilder::PARAM_STR_ARRAY)));
		foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
			if (in_array($publicationId, self::request($row)['frraOffsets'] ?? [], true)) {
				throw new DomainException('frra_year_settled');
			}
		}
	}

	/** Drop a pending publication the core refused (nothing was created under its key). */
	private function dropPending(int $spaceId, int $publicationId): void {
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($publicationId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('status', $q->createNamedParameter(self::PENDING)));
		$q->executeStatement();
	}

	/**
	 * Record what the core returned: the publication's new status and the
	 * bills, under the competence's guard row. A second recording (a retry
	 * after a lost response) finds the bills and only refreshes them.
	 *
	 * @param list<array<string, mixed>> $bills core bills in request order
	 * @param ?string $expect the status the row must still have (concurrent_change otherwise)
	 */
	private function record(int $spaceId, int $publicationId, string $competence, array $bills, string $status,
		?string $uid, ?string $reason, ?string $expect = null): void {
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			$this->runs->lock($spaceId, $competence);
			$current = $this->find($spaceId, $publicationId);
			if ($expect !== null && $current['status'] !== $expect) {
				throw new DomainException('concurrent_change');
			}
			$values = $status === self::PUBLISHED
				? ['status' => self::PUBLISHED, 'published_at' => $now]
				: ['status' => self::VOIDED, 'voided_by' => $uid, 'voided_at' => $now, 'void_reason' => $reason];
			if ($current['status'] !== self::VOIDED && $current['status'] !== $status) {
				$q = $this->db->getQueryBuilder();
				$q->update(self::TABLE);
				foreach ($values as $column => $value) {
					$q->set($column, $q->createNamedParameter($value, match (true) {
						$value === null => IQueryBuilder::PARAM_NULL,
						is_int($value) => IQueryBuilder::PARAM_INT,
						default => IQueryBuilder::PARAM_STR,
					}));
				}
				$q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
					->andWhere($q->expr()->eq('id', $q->createNamedParameter($publicationId, IQueryBuilder::PARAM_INT)))
					->andWhere($q->expr()->eq('status', $q->createNamedParameter((string)$current['status'])));
				if ($q->executeStatement() !== 1) {
					throw new DomainException('concurrent_change');
				}
			}
			$known = array_column($this->billRows($spaceId, $publicationId), null, 'seq');
			foreach (array_values($bills) as $seq => $bill) {
				$row = [
					'invoice_id' => [(int)$bill['id'], IQueryBuilder::PARAM_INT],
					'number' => [(string)$bill['number'], IQueryBuilder::PARAM_STR],
					'status' => [(string)$bill['status'], IQueryBuilder::PARAM_STR],
					'total_cents' => [(int)$bill['totalMinor'], IQueryBuilder::PARAM_INT],
					'withheld_cents' => [(int)$bill['withheldMinor'], IQueryBuilder::PARAM_INT],
					'obligation_id' => isset($bill['obligationId'])
						? [(int)$bill['obligationId'], IQueryBuilder::PARAM_INT] : [null, IQueryBuilder::PARAM_NULL],
				];
				$q = $this->db->getQueryBuilder();
				if (isset($known[$seq])) {
					$q->update(self::BILLS);
					foreach ($row as $column => [$value, $type]) {
						$q->set($column, $q->createNamedParameter($value, $type));
					}
					$q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
						->andWhere($q->expr()->eq('id', $q->createNamedParameter((int)$known[$seq]['id'], IQueryBuilder::PARAM_INT)));
				} else {
					$q->insert(self::BILLS)
						->setValue('publication_id', $q->createNamedParameter($publicationId, IQueryBuilder::PARAM_INT))
						->setValue('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT))
						->setValue('seq', $q->createNamedParameter($seq, IQueryBuilder::PARAM_INT));
					foreach ($row as $column => [$value, $type]) {
						$q->setValue($column, $q->createNamedParameter($value, $type));
					}
				}
				$q->executeStatement();
			}
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw RunRepository::concurrent($e);
		}
	}

	/** @return array<string, mixed>|null the pending or published publication of a competence */
	private function active(int $spaceId, string $competence): ?array {
		foreach ($this->rows($spaceId, null, $competence) as $row) {
			if (in_array($row['status'], [self::PENDING, self::PUBLISHED], true)) {
				return $row;
			}
		}
		return null;
	}

	/** @return array<string, mixed> */
	private function find(int $spaceId, int $publicationId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($publicationId, IQueryBuilder::PARAM_INT)));
		$row = $q->executeQuery()->fetchAssociative();
		if ($row === false) {
			throw new DomainException('publication_not_found');
		}
		return $row;
	}

	/** @return list<array<string, mixed>> publications ordered by id */
	private function rows(int $spaceId, ?int $runId, ?string $competence = null): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		if ($runId !== null) {
			$q->andWhere($q->expr()->eq('run_id', $q->createNamedParameter($runId, IQueryBuilder::PARAM_INT)));
		}
		if ($competence !== null) {
			$q->andWhere($q->expr()->eq('competence', $q->createNamedParameter($competence)));
		}
		$rows = $q->executeQuery()->fetchAllAssociative();
		usort($rows, static fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);
		return $rows;
	}

	/** @return list<array<string, mixed>> */
	private function billRows(int $spaceId, int $publicationId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::BILLS)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('publication_id', $q->createNamedParameter($publicationId, IQueryBuilder::PARAM_INT)))
			->orderBy('seq', 'ASC');
		$rows = $q->executeQuery()->fetchAllAssociative();
		usort($rows, static fn (array $a, array $b): int => (int)$a['seq'] <=> (int)$b['seq']);
		return $rows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{bills: list<array<string, mixed>>, meta: list<array{kind: string, memberId: ?int}>, frraOffsets?: list<int>}
	 */
	private static function request(array $row): array {
		return json_decode((string)$row['request'], true, 16, JSON_THROW_ON_ERROR);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return LibreFinanceCooperativeProductionPublication
	 */
	private function view(int $spaceId, array $row): array {
		$request = self::request($row);
		$recorded = array_column($this->billRows($spaceId, (int)$row['id']), null, 'seq');
		$bills = [];
		foreach ($request['bills'] as $seq => $bill) {
			$lines = $bill['lines'];
			$withheld = 0;
			$total = 0;
			foreach ($lines as $line) {
				$lineWithheld = array_sum(array_column($line['withholdings'] ?? [], 'amountMinor'));
				$withheld += $lineWithheld;
				$total += (int)$line['amountMinor'] - $lineWithheld;
			}
			$core = $recorded[$seq] ?? null;
			$bills[] = [
				'seq' => $seq,
				'kind' => (string)$request['meta'][$seq]['kind'],
				'memberId' => $request['meta'][$seq]['memberId'] === null ? null : (int)$request['meta'][$seq]['memberId'],
				'number' => strtoupper((string)$bill['number']),
				'contactId' => (int)$bill['contactId'],
				'categoryId' => (int)$bill['categoryId'],
				'issueOn' => (string)$bill['issueOn'],
				'dueOn' => (string)$bill['dueOn'],
				'totalCents' => $core === null ? $total : (int)$core['total_cents'],
				'withheldCents' => $core === null ? $withheld : (int)$core['withheld_cents'],
				'invoiceId' => $core === null ? null : (int)$core['invoice_id'],
				'obligationId' => $core === null || ($core['obligation_id'] ?? null) === null ? null : (int)$core['obligation_id'],
				'status' => $core === null ? null : (string)$core['status'],
			];
		}
		return [
			'id' => (int)$row['id'],
			'runId' => (int)$row['run_id'],
			'competence' => (string)$row['competence'],
			'revision' => (int)$row['revision'],
			'idempotencyKey' => (string)$row['op_key'],
			'status' => match ((string)$row['status']) {
				self::PUBLISHED => 'published',
				self::VOIDED => 'voided',
				default => 'pending',
			},
			'createdBy' => (string)$row['created_by'],
			'createdAt' => (int)$row['created_at'],
			'publishedAt' => ($row['published_at'] ?? null) === null ? null : (int)$row['published_at'],
			'voidedBy' => ($row['voided_by'] ?? null) === null ? null : (string)$row['voided_by'],
			'voidedAt' => ($row['voided_at'] ?? null) === null ? null : (int)$row['voided_at'],
			'voidReason' => ($row['void_reason'] ?? null) === null ? null : (string)$row['void_reason'],
			'bills' => $bills,
		];
	}
}
