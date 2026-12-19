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
use OCA\LibreFinanceCooperativeProduction\Domain\Publication\CapitalRetentionPlanner;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Throwable;

/**
 * Records the capital (cota parte) retained from each member in an approved
 * closing (calculated or imported) as LibreFinance journals through
 * FinanceApi::postModuleJournals, and withdraws them (voidModuleJournals).
 * See docs/CAPITAL-RETENTION.md.
 *
 * Same crash-safe pattern as PublicationService: the journals are planned
 * and stored first (lfcp_capital_retentions, status pending, with the exact
 * request and its key `lfcp:cap:<runId>:r<revision>`) under the competence's
 * guard row; the core is called after that commit, outside any open
 * transaction; its answer is then recorded (posted). A lost answer leaves the
 * pending row and a retry sends the same request under the same key, which
 * the core replays. A refusal of the request itself (the core posts all or
 * nothing) drops the pending row. A competence has at most one active
 * (pending or posted) retention; voiding reverses its journals and keeps the
 * row, and a later retention of the competence takes the next revision.
 * Callers pass the FinanceApi module gate first.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionCapitalRetention from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionCapitalRetentionList from ResponseDefinitions
 */
final class CapitalRetentionService {
	public const PENDING = 'pending';
	public const POSTED = 'posted';
	public const VOIDED = 'voided';
	private const TABLE = 'lfcp_capital_retentions';
	/** Errors that say nothing about what the key holds: the pending plan is kept for a retry. */
	private const KEEP_ERRORS = ['permission_denied', 'module_disabled', 'module_not_found', 'space_not_found',
		'authentication_required', 'idempotency_conflict', 'invalid_idempotency_key', 'concurrent_change',
		'account_reference_busy'];

	public function __construct(
		private IDBConnection $db,
		private FinanceApi $finance,
		private ITimeFactory $time,
		private RunRepository $runs,
		private SettingsService $settings,
		private CapitalRetentionPlanner $planner = new CapitalRetentionPlanner(),
		private ?bool $journalApi = null,
	) {
	}

	/**
	 * Post the retention of an approved run: one journal per member with a
	 * positive retention (created true); a repeated call returns it unchanged,
	 * and after an interrupted call it completes it.
	 *
	 * @return array{created: bool, retention: LibreFinanceCooperativeProductionCapitalRetention}
	 */
	public function retain(int $spaceId, int $runId, string $uid): array {
		$this->requireJournalApi();
		self::requireApproved($this->runs->run($spaceId, $runId));
		$accounts = $this->settings->retention($spaceId);
		if ($accounts === null) {
			throw new DomainException('capital_retention_not_configured');
		}
		$this->db->beginTransaction();
		try {
			$run = $this->runs->run($spaceId, $runId);
			$competence = (string)$run['competence'];
			$this->runs->lock($spaceId, $competence);
			self::requireApproved($this->runs->run($spaceId, $runId));
			$active = $this->active($spaceId, $competence);
			if ($active !== null && (int)$active['run_id'] !== $runId) {
				throw new DomainException('competence_already_retained');
			}
			if ($active !== null && $active['status'] === self::POSTED) {
				$this->db->commit();
				return ['created' => false, 'retention' => self::view($active)];
			}
			$retention = $active ?? $this->plan($spaceId, $run, $accounts, $uid);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw RunRepository::concurrent($e);
		}

		try {
			$result = $this->finance->postModuleJournals($spaceId, Application::APP_ID, (string)$retention['op_key'],
				self::request($retention)['journals']);
		} catch (DomainException $e) {
			if (!in_array($e->getMessage(), self::KEEP_ERRORS, true)) {
				// The core posts all or nothing and replays a key that holds journals: nothing exists under it.
				$this->dropPending($spaceId, (int)$retention['id']);
			}
			throw $e;
		}
		$this->record($spaceId, (int)$retention['id'], $competence, $result['journals'] ?? [], self::POSTED, null, null);
		$row = $this->find($spaceId, (int)$retention['id']);
		if ($row['status'] === self::VOIDED) {
			// Voided while the core call was in flight: reverse what the core just posted.
			$voided = $this->finance->voidModuleJournals($spaceId, Application::APP_ID, (string)$row['op_key'],
				(string)$row['void_reason']);
			$this->record($spaceId, (int)$row['id'], $competence, $voided['journals'] ?? [], self::VOIDED,
				($row['voided_by'] ?? null) === null ? null : (string)$row['voided_by'], (string)$row['void_reason']);
			$row = $this->find($spaceId, (int)$row['id']);
		}
		return ['created' => !($result['replayed'] ?? false), 'retention' => self::view($row)];
	}

	/**
	 * Reverse the journals of the run's active retention and mark it voided.
	 * The run keeps its status; retain it again, or retain a superseding run,
	 * under the next revision.
	 *
	 * @return LibreFinanceCooperativeProductionCapitalRetention
	 */
	public function void(int $spaceId, int $runId, string $reason, string $uid): array {
		$this->requireJournalApi();
		$reason = trim($reason);
		if ($reason === '' || mb_strlen($reason) > 255 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
			throw new DomainException('invalid_reason');
		}
		$run = $this->runs->run($spaceId, $runId);
		$retention = null;
		foreach ($this->rows($spaceId, $runId) as $row) {
			if (in_array($row['status'], [self::PENDING, self::POSTED], true)) {
				$retention = $row;
			}
		}
		if ($retention === null) {
			throw new DomainException('capital_retention_not_found');
		}
		$expect = null;
		try {
			$result = $this->finance->voidModuleJournals($spaceId, Application::APP_ID, (string)$retention['op_key'], $reason);
		} catch (DomainException $e) {
			if ($e->getMessage() !== 'module_journals_not_found' || $retention['status'] !== self::PENDING) {
				throw $e;
			}
			// A pending retention the core never posted (or whose post is still in flight: that post
			// reverses the journals it gets). Only while the row is still pending.
			$result = ['journals' => []];
			$expect = self::PENDING;
		}
		$this->record($spaceId, (int)$retention['id'], (string)$run['competence'], $result['journals'] ?? [], self::VOIDED,
			$uid, $reason, $expect);
		return self::view($this->find($spaceId, (int)$retention['id']));
	}

	/** @return LibreFinanceCooperativeProductionCapitalRetentionList */
	public function list(int $spaceId, int $runId): array {
		$this->runs->run($spaceId, $runId);
		return ['runId' => $runId, 'retentions' => array_map(static fn (array $row): array => self::view($row),
			array_reverse($this->rows($spaceId, $runId)))];
	}

	private function requireJournalApi(): void {
		if (!($this->journalApi ?? (method_exists($this->finance, 'postModuleJournals')
			&& method_exists($this->finance, 'voidModuleJournals')))) {
			throw new DomainException('core_journal_api_unavailable');
		}
	}

	/** @param array<string, mixed> $run */
	private static function requireApproved(array $run): void {
		if ($run['status'] !== RunRepository::APPROVED) {
			throw new DomainException('run_not_approved');
		}
	}

	/**
	 * @param array<string, mixed> $run
	 * @param array{debitAccountId: int, creditAccountId: int} $accounts
	 * @return array<string, mixed> the new pending row
	 */
	private function plan(int $spaceId, array $run, array $accounts, string $uid): array {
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
		$plan = $this->planner->plan(['id' => (int)$run['id'], 'competence' => $competence],
			$this->runs->rows('lfcp_run_members', $spaceId, (int)$run['id']), $contacts,
			$accounts['debitAccountId'], $accounts['creditAccountId']);
		$values = [
			'space_id' => $spaceId,
			'run_id' => (int)$run['id'],
			'competence' => $competence,
			'revision' => $revision,
			'op_key' => 'lfcp:cap:' . (int)$run['id'] . ':r' . $revision,
			'status' => self::PENDING,
			'request' => json_encode(['journals' => $plan['journals'], 'meta' => $plan['meta']] + $accounts,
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
		return ['id' => $q->getLastInsertId()] + $values + ['result' => null, 'posted_at' => null, 'voided_by' => null,
			'voided_at' => null, 'void_reason' => null];
	}

	private function dropPending(int $spaceId, int $retentionId): void {
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($retentionId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('status', $q->createNamedParameter(self::PENDING)));
		$q->executeStatement();
	}

	/**
	 * Record what the core returned: the new status and the journals, under
	 * the competence's guard row. A second recording only refreshes them.
	 *
	 * @param list<array<string, mixed>> $journals core journals in request order
	 * @param ?string $expect the status the row must still have (concurrent_change otherwise)
	 */
	private function record(int $spaceId, int $retentionId, string $competence, array $journals, string $status,
		?string $uid, ?string $reason, ?string $expect = null): void {
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			$this->runs->lock($spaceId, $competence);
			$current = $this->find($spaceId, $retentionId);
			if ($expect !== null && $current['status'] !== $expect) {
				throw new DomainException('concurrent_change');
			}
			$values = [];
			if ($current['status'] !== self::VOIDED && $current['status'] !== $status) {
				$values = $status === self::POSTED
					? ['status' => self::POSTED, 'posted_at' => $now]
					: ['status' => self::VOIDED, 'voided_by' => $uid, 'voided_at' => $now, 'void_reason' => $reason];
			}
			if ($journals !== []) {
				$values['result'] = json_encode(array_map(static fn (array $j): array => [
					'seq' => (int)$j['seq'], 'journalId' => (int)$j['journalId'],
					'reversalJournalId' => ($j['reversalJournalId'] ?? null) === null ? null : (int)$j['reversalJournalId'],
				], $journals), JSON_THROW_ON_ERROR);
			}
			if ($values !== []) {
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
					->andWhere($q->expr()->eq('id', $q->createNamedParameter($retentionId, IQueryBuilder::PARAM_INT)))
					->andWhere($q->expr()->eq('status', $q->createNamedParameter((string)$current['status'])));
				if ($q->executeStatement() !== 1) {
					throw new DomainException('concurrent_change');
				}
			}
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw RunRepository::concurrent($e);
		}
	}

	/** @return array<string, mixed>|null the pending or posted retention of a competence */
	private function active(int $spaceId, string $competence): ?array {
		foreach ($this->rows($spaceId, null, $competence) as $row) {
			if (in_array($row['status'], [self::PENDING, self::POSTED], true)) {
				return $row;
			}
		}
		return null;
	}

	/** @return array<string, mixed> */
	private function find(int $spaceId, int $retentionId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($retentionId, IQueryBuilder::PARAM_INT)));
		$row = $q->executeQuery()->fetchAssociative();
		if ($row === false) {
			throw new DomainException('capital_retention_not_found');
		}
		return $row;
	}

	/** @return list<array<string, mixed>> retentions ordered by id */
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

	/**
	 * @param array<string, mixed> $row
	 * @return array{journals: list<array<string, mixed>>, meta: list<array{memberId: int, capitalCents: int}>,
	 *     debitAccountId: int, creditAccountId: int}
	 */
	private static function request(array $row): array {
		return json_decode((string)$row['request'], true, 16, JSON_THROW_ON_ERROR);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return LibreFinanceCooperativeProductionCapitalRetention
	 */
	private static function view(array $row): array {
		$request = self::request($row);
		$result = ($row['result'] ?? null) === null ? []
			: array_column(json_decode((string)$row['result'], true, 4, JSON_THROW_ON_ERROR), null, 'seq');
		$entries = [];
		foreach ($request['journals'] as $seq => $journal) {
			$core = $result[$seq] ?? null;
			$entries[] = [
				'seq' => $seq,
				'memberId' => (int)$request['meta'][$seq]['memberId'],
				'contactId' => (int)$journal['lines'][0]['memberContactId'],
				'capitalCents' => (int)$request['meta'][$seq]['capitalCents'],
				'date' => (string)$journal['date'],
				'journalId' => $core === null ? null : (int)$core['journalId'],
				'reversalJournalId' => $core === null || $core['reversalJournalId'] === null ? null : (int)$core['reversalJournalId'],
			];
		}
		return [
			'id' => (int)$row['id'],
			'runId' => (int)$row['run_id'],
			'competence' => (string)$row['competence'],
			'revision' => (int)$row['revision'],
			'idempotencyKey' => (string)$row['op_key'],
			'status' => match ((string)$row['status']) {
				self::POSTED => 'posted',
				self::VOIDED => 'voided',
				default => 'pending',
			},
			'debitAccountId' => (int)$request['debitAccountId'],
			'creditAccountId' => (int)$request['creditAccountId'],
			'totalCents' => array_sum(array_column($request['meta'], 'capitalCents')),
			'createdBy' => (string)$row['created_by'],
			'createdAt' => (int)$row['created_at'],
			'postedAt' => ($row['posted_at'] ?? null) === null ? null : (int)$row['posted_at'],
			'voidedBy' => ($row['voided_by'] ?? null) === null ? null : (string)$row['voided_by'],
			'voidedAt' => ($row['voided_at'] ?? null) === null ? null : (int)$row['voided_at'],
			'voidReason' => ($row['void_reason'] ?? null) === null ? null : (string)$row['void_reason'],
			'entries' => $entries,
		];
	}
}
