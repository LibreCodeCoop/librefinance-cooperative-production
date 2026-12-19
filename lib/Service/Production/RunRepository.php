<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Production;

use DomainException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Persistence of production runs (lfcp_runs) and their memory
 * (lfcp_run_members, lfcp_run_memory, lfcp_run_lines). Every query is scoped
 * by space_id. No business rules besides the status vocabulary.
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

	public function __construct(private IDBConnection $db) {
	}

	/** Whether an approved run (calculated or imported) closes the worked competence. */
	public function isApproved(int $spaceId, string $competence): bool {
		return $this->runs($spaceId, $competence, self::APPROVED) !== [];
	}

	/**
	 * Cents of each receipt identity already distributed by approved
	 * calculated runs of other competences (the appropriation ledger).
	 *
	 * @return array<string, int>
	 */
	public function appropriated(int $spaceId, string $exceptCompetence): array {
		$ids = [];
		foreach ($this->runs($spaceId, null, self::APPROVED) as $run) {
			if ($run['source'] === self::SOURCE_CALCULATED && $run['competence'] !== $exceptCompetence) {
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

	/** @return array<string, mixed>|null the imported run of an external key */
	public function byExternalKey(int $spaceId, string $competence, string $importSource, string $externalKey): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::RUNS)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('competence', $q->createNamedParameter($competence)))
			->andWhere($q->expr()->eq('import_source', $q->createNamedParameter($importSource)))
			->andWhere($q->expr()->eq('external_key', $q->createNamedParameter($externalKey)));
		$row = $q->executeQuery()->fetchAssociative();
		return $row === false ? null : $row;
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
