<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Production;

use DomainException;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Persistence of production runs (lfcp_runs) and their memory
 * (lfcp_run_members, lfcp_run_memory, lfcp_run_lines). Every query is scoped
 * by space_id. No business rules besides the status vocabulary and the
 * closing guard (lfcp_closings).
 */
final class RunRepository {
	public const CALCULATED = 'calculated';
	public const BLOCKED = 'blocked';
	public const APPROVED = 'approved';
	public const SUPERSEDED = 'superseded';
	public const SOURCE_CALCULATED = 'calculated';
	public const SOURCE_IMPORTED = 'imported';

	private const RUNS = 'lfcp_runs';
	private const MEMBERS = 'lfcp_run_members';
	private const MEMORY = 'lfcp_run_memory';
	private const LINES = 'lfcp_run_lines';
	private const CLOSINGS = 'lfcp_closings';
	/** lfcp_closings competence of the per-workspace lock row. */
	public const SPACE_LOCK = '*';
	/** Reasons of excluded lines that only show why a document is absent. */
	private const NOT_READ = ['draft', 'cancelled', 'unpaid'];

	public function __construct(private IDBConnection $db) {
	}

	/** Whether an approved run (calculated or imported) closes the worked competence. */
	public function isApproved(int $spaceId, string $competence): bool {
		return $this->runs($spaceId, $competence, self::APPROVED) !== [];
	}

	/**
	 * Lock the guard row of a worked competence (or of the workspace with
	 * SPACE_LOCK) for the rest of the current transaction. The row's version
	 * is bumped (UPDATE … SET version = version + 1); only when the row is
	 * missing it is created by an insert-if-missing in its own statement
	 * (IDBConnection::insertIgnoreConflict) and bumped again. The bump holds the row lock on
	 * PostgreSQL/MySQL/MariaDB and the write lock on SQLite, so concurrent
	 * approvals, imports, calculations and override changes run one after
	 * the other. A deadlock or lock wait timeout is concurrent_change. Call
	 * inside a transaction.
	 *
	 * @return array{approvedRunId: ?int, version: int}
	 */
	public function lock(int $spaceId, string $competence): array {
		try {
			// UPDATE first: on MySQL/MariaDB an INSERT that hits the existing
			// row takes a shared lock, and two such lockers then deadlock on
			// their UPDATEs. Only a missing row is created.
			if ($this->bump($spaceId, $competence) === 0) {
				$this->db->insertIgnoreConflict(self::CLOSINGS, ['space_id' => $spaceId, 'competence' => $competence,
					'approved_run_id' => null, 'version' => 0]);
				$this->bump($spaceId, $competence);
			}
			$q = $this->db->getQueryBuilder();
			$q->select('approved_run_id', 'version')->from(self::CLOSINGS)
				->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->eq('competence', $q->createNamedParameter($competence)));
			$row = $q->executeQuery()->fetchAssociative();
		} catch (DbException $e) {
			throw self::concurrent($e);
		}
		if ($row === false) {
			throw new DomainException('concurrent_change');
		}
		return ['approvedRunId' => $row['approved_run_id'] === null ? null : (int)$row['approved_run_id'],
			'version' => (int)$row['version']];
	}

	private function bump(int $spaceId, string $competence): int {
		$q = $this->db->getQueryBuilder();
		$q->update(self::CLOSINGS)
			->set('version', $q->createFunction($q->getColumnName('version') . ' + 1'))
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('competence', $q->createNamedParameter($competence)));
		return $q->executeStatement();
	}

	/**
	 * A database error of a concurrent writer (unique-key violation,
	 * deadlock, lock wait timeout) is concurrent_change; anything else is
	 * returned unchanged.
	 */
	public static function concurrent(\Throwable $e): \Throwable {
		if ($e instanceof DbException && in_array($e->getReason(), [DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION,
			DbException::REASON_DEADLOCK, DbException::REASON_LOCK_WAIT_TIMEOUT], true)) {
			return new DomainException('concurrent_change', previous: $e);
		}
		return $e;
	}

	/**
	 * Record the approved run of a locked competence when its guard row still
	 * has the version lock() returned; anything else is concurrent_change.
	 */
	public function close(int $spaceId, string $competence, int $expectedVersion, int $runId): void {
		$q = $this->db->getQueryBuilder();
		$q->update(self::CLOSINGS)
			->set('approved_run_id', $q->createNamedParameter($runId, IQueryBuilder::PARAM_INT))
			->set('version', $q->createNamedParameter($expectedVersion + 1, IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('competence', $q->createNamedParameter($competence)))
			->andWhere($q->expr()->eq('version', $q->createNamedParameter($expectedVersion, IQueryBuilder::PARAM_INT)));
		if ($q->executeStatement() !== 1) {
			throw new DomainException('concurrent_change');
		}
	}

	/**
	 * Cents of each receipt identity already distributed by approved runs
	 * (calculated, or imported with appropriations) of other competences (the
	 * appropriation ledger).
	 *
	 * @return array<string, int>
	 */
	public function appropriated(int $spaceId, string $exceptCompetence): array {
		$ids = [];
		foreach ($this->runs($spaceId, null, self::APPROVED) as $run) {
			if ($run['competence'] !== $exceptCompetence) {
				$ids[] = (int)$run['id'];
			}
		}
		$out = [];
		foreach (array_chunk($ids, 500) as $chunk) {
			$q = $this->db->getQueryBuilder();
			$q->select('identity', 'amount_cents', 'kind')->from(self::LINES)
				->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->in('run_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
				if ($row['identity'] !== null && in_array($row['kind'], ['receipt', 'general_income'], true)) {
					$out[(string)$row['identity']] = ($out[(string)$row['identity']] ?? 0) + (int)$row['amount_cents'];
				}
			}
		}
		return $out;
	}

	/**
	 * Whether a line of an approved run reads the core entry: a document (by
	 * document id) or a cash event (by line key, one of its event keys, or
	 * the imported appropriation line `appropriation:event:<key>`). Excluded
	 * lines that only show why a document is absent (draft, cancelled,
	 * unpaid) do not count as read.
	 */
	public function inApprovedRun(int $spaceId, string $entityKind, string $entityKey): bool {
		$ids = array_map(static fn (array $r): int => (int)$r['id'], $this->runs($spaceId, null, self::APPROVED));
		foreach (array_chunk($ids, 500) as $chunk) {
			$q = $this->db->getQueryBuilder();
			$q->select('kind', 'line_key', 'document_id', 'detail')->from(self::LINES)
				->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->in('run_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			if ($entityKind === 'document') {
				$q->andWhere($q->expr()->eq('document_id', $q->createNamedParameter((int)$entityKey, IQueryBuilder::PARAM_INT)));
			}
			foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
				$detail = ($row['detail'] ?? null) === null || $row['detail'] === ''
					? [] : json_decode((string)$row['detail'], true, 8, JSON_THROW_ON_ERROR);
				if ((string)$row['kind'] === 'excluded' && in_array($detail['reason'] ?? null, self::NOT_READ, true)) {
					continue;
				}
				if ($entityKind === 'document') {
					if ((int)$row['document_id'] === (int)$entityKey) {
						return true;
					}
					continue;
				}
				if ((string)$row['line_key'] === $entityKey || (string)$row['line_key'] === 'appropriation:event:' . $entityKey
					|| in_array($entityKey, $detail['eventKeys'] ?? [], true)) {
					return true;
				}
			}
		}
		return false;
	}

	/** @return list<array<string, mixed>> runs ordered by id */
	public function runs(int $spaceId, ?string $competence, ?string $status = null): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::RUNS)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		if ($competence !== null) {
			$q->andWhere($q->expr()->eq('competence', $q->createNamedParameter($competence)));
		}
		if ($status !== null) {
			$q->andWhere($q->expr()->eq('status', $q->createNamedParameter($status)));
		}
		$rows = $q->executeQuery()->fetchAllAssociative();
		usort($rows, static fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);
		return $rows;
	}

	/** @return array<string, mixed> */
	public function run(int $spaceId, int $runId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::RUNS)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($runId, IQueryBuilder::PARAM_INT)));
		$row = $q->executeQuery()->fetchAssociative();
		if ($row === false) {
			throw new DomainException('run_not_found');
		}
		return $row;
	}

	/**
	 * The latest imported run of an external key (a replaced closing keeps
	 * its key on the superseded run).
	 *
	 * @return array<string, mixed>|null
	 */
	public function byExternalKey(int $spaceId, string $competence, string $importSource, string $externalKey): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::RUNS)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('competence', $q->createNamedParameter($competence)))
			->andWhere($q->expr()->eq('import_source', $q->createNamedParameter($importSource)))
			->andWhere($q->expr()->eq('external_key', $q->createNamedParameter($externalKey)));
		$latest = null;
		foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
			if ($latest === null || (int)$row['id'] > (int)$latest['id']) {
				$latest = $row;
			}
		}
		return $latest;
	}

	/**
	 * Whether a module table holds an active (not voided) row of the run:
	 * a capital retention (pending, posted) or a publication (pending, published).
	 */
	public function hasActive(string $table, int $spaceId, int $runId, string $voided): bool {
		if (!in_array($table, ['lfcp_capital_retentions', 'lfcp_publications'], true)) {
			throw new DomainException('invalid_table');
		}
		$q = $this->db->getQueryBuilder();
		$q->select('status')->from($table)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('run_id', $q->createNamedParameter($runId, IQueryBuilder::PARAM_INT)));
		foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
			if ((string)$row['status'] !== $voided) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string, mixed> $values column → value (null allowed)
	 */
	public function insertRun(int $spaceId, array $values): int {
		$q = $this->db->getQueryBuilder();
		$q->insert(self::RUNS)->setValue('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT));
		foreach ($values as $column => $value) {
			$q->setValue($column, $q->createNamedParameter($value, self::type($value)));
		}
		$q->executeStatement();
		return $q->getLastInsertId();
	}

	/**
	 * Change a run's columns when it still has the expected status.
	 *
	 * @param array<string, mixed> $values
	 * @return int matched rows (0 = status changed meanwhile)
	 */
	public function updateRun(int $spaceId, int $runId, string $expectedStatus, array $values): int {
		$q = $this->db->getQueryBuilder();
		$q->update(self::RUNS);
		foreach ($values as $column => $value) {
			$q->set($column, $q->createNamedParameter($value, self::type($value)));
		}
		$q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($runId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('status', $q->createNamedParameter($expectedStatus)));
		return $q->executeStatement();
	}

	/** @param list<array<string, mixed>> $rows column → value */
	public function insertRows(string $table, int $spaceId, int $runId, array $rows): void {
		if (!in_array($table, [self::MEMBERS, self::MEMORY, self::LINES], true)) {
			throw new DomainException('invalid_table');
		}
		foreach ($rows as $row) {
			$q = $this->db->getQueryBuilder();
			$q->insert($table)
				->setValue('run_id', $q->createNamedParameter($runId, IQueryBuilder::PARAM_INT))
				->setValue('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT));
			foreach ($row as $column => $value) {
				$q->setValue($column, $q->createNamedParameter($value, self::type($value)));
			}
			$q->executeStatement();
		}
	}

	/** @return list<array<string, mixed>> */
	public function rows(string $table, int $spaceId, int $runId, ?int $memberId = null): array {
		if (!in_array($table, [self::MEMBERS, self::MEMORY, self::LINES], true)) {
			throw new DomainException('invalid_table');
		}
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from($table)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('run_id', $q->createNamedParameter($runId, IQueryBuilder::PARAM_INT)));
		if ($memberId !== null) {
			$q->andWhere($q->expr()->eq('member_id', $q->createNamedParameter($memberId, IQueryBuilder::PARAM_INT)));
		}
		$order = match ($table) {
			self::MEMBERS => 'member_id',
			self::LINES => 'line_no',
			default => 'indicator',
		};
		$q->orderBy($order, 'ASC');
		$rows = $q->executeQuery()->fetchAllAssociative();
		usort($rows, static fn (array $a, array $b): int => $table === self::MEMORY
			? strcmp((string)$a[$order], (string)$b[$order]) : (int)$a[$order] <=> (int)$b[$order]);
		return $rows;
	}

	private static function type(mixed $value): int {
		return match (true) {
			$value === null => IQueryBuilder::PARAM_NULL,
			is_int($value) => IQueryBuilder::PARAM_INT,
			default => IQueryBuilder::PARAM_STR,
		};
	}
}
