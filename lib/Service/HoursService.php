<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Application;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ContractedHours;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\Competence;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\ActiveMembers;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Throwable;

/**
 * Worked hours per competence, member and customer (lfcp_work_hours), the
 * import batches that produced them (lfcp_hour_batches) and the contracted
 * hours per customer (lfcp_contracted_hours). Callers pass the FinanceApi
 * module gate first.
 *
 * An import replaces, atomically, every row of its competence from the same
 * source (a WorkHoursSource id: csv, kimai or another app's); rows of the
 * other sources stay. Every row is validated before anything is written: one
 * error refuses the whole competence ({@see Hours\HoursImportService}).
 *
 * @psalm-import-type LibreFinanceCooperativeProductionHoursImport from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionHoursSummary from ResponseDefinitions
 */
final class HoursService {
	public const MAX_CONTRACTS = 500;
	private const HOURS = 'lfcp_work_hours';
	private const BATCHES = 'lfcp_hour_batches';
	private const CONTRACTED = 'lfcp_contracted_hours';

	public function __construct(
		private IDBConnection $db,
		private FinanceApi $finance,
		private ITimeFactory $time,
		private ActiveMembers $members,
		private SettingsService $settings,
		private RunRepository $runs,
	) {
	}

	/**
	 * A competence is closed once a production run of it is approved
	 * (calculated or imported): its hours are frozen and every import or
	 * contract change is refused with competence_closed.
	 */
	public function isCompetenceClosed(int $spaceId, string $competence): bool {
		return $this->runs->isApproved($spaceId, $competence);
	}

	/**
	 * Replace the competence's hours (and, with $contracts, contracts) of a
	 * source with what an import read ({@see Hours\HoursImportService}): each
	 * distinct customer and each contract's customer must be an active
	 * contact of the workspace.
	 *
	 * @param list<array{row: int, memberId: int, contactId: int, seconds: int, contactColumn: string}> $entries
	 * @param array<int, int>|null $contracts contact ID → contracted seconds of the source, or null to keep them
	 * @return LibreFinanceCooperativeProductionHoursImport
	 */
	public function replaceSource(int $spaceId, string $competence, string $source, array $entries, int $skipped,
		?array $contracts, string $uid): array {
		$this->requireContacts($spaceId, $entries);
		if ($contracts !== null) {
			$this->requireContractContacts($spaceId, $entries, $contracts);
		}
		return $this->store($spaceId, $competence, $source, $entries, $skipped, $uid, $contracts);
	}

	/**
	 * Replace the manually contracted hours of the competence. A Kimai-derived
	 * contract of the same customer is kept but shadowed by the manual one
	 * ({@see ContractedHours}); it applies again once the manual contract is
	 * cleared.
	 *
	 * @param list<mixed> $contracts list of {contactId, seconds}
	 * @return LibreFinanceCooperativeProductionHoursSummary
	 */
	public function saveContracted(int $spaceId, string $competence, array $contracts, string $uid): array {
		$competence = Competence::parse($competence);
		$this->requireOpen($spaceId, $competence);
		if (count($contracts) > self::MAX_CONTRACTS) {
			throw new DomainException('too_many_contracts');
		}
		$seconds = [];
		foreach ($contracts as $contract) {
			$contactId = is_array($contract) ? ($contract['contactId'] ?? null) : null;
			$value = is_array($contract) ? ($contract['seconds'] ?? null) : null;
			if (!is_int($contactId) || $contactId <= 0 || isset($seconds[$contactId])) {
				throw new DomainException('invalid_contract');
			}
			if (!is_int($value) || $value <= 0 || $value > ContractedHours::MAX_SECONDS) {
				throw new DomainException('invalid_contracted_seconds');
			}
			$this->finance->requireActiveContact($spaceId, Application::APP_ID, $contactId);
			$seconds[$contactId] = $value;
		}
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			$delete = $this->db->getQueryBuilder();
			$delete->delete(self::CONTRACTED)
				->where($delete->expr()->eq('space_id', $delete->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($delete->expr()->eq('competence', $delete->createNamedParameter($competence)))
				->andWhere($delete->expr()->eq('source', $delete->createNamedParameter('manual')));
			$delete->executeStatement();
			foreach ($seconds as $contactId => $value) {
				$this->insertContract($spaceId, $competence, $contactId, $value, ContractedHours::MANUAL, $uid, $now);
			}
			$this->db->commit();
		} catch (DbException $e) {
			$this->db->rollBack();
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new DomainException('concurrent_change', previous: $e);
			}
			throw $e;
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $this->summary($spaceId, $competence);
	}

	/** @return LibreFinanceCooperativeProductionHoursSummary */
	public function summary(int $spaceId, string $competence): array {
		$competence = Competence::parse($competence);
		$rows = $this->hourRows($spaceId, $competence);
		$contracts = $this->contractRows($spaceId, $competence);
		$perMember = [];
		$perCustomer = [];
		$total = 0;
		$out = [];
		foreach ($rows as $r) {
			$seconds = (int)$r['seconds'];
			$memberId = (int)$r['member_id'];
			$contactId = (int)$r['contact_id'];
			$total += $seconds;
			$perMember[$memberId] = ($perMember[$memberId] ?? 0) + $seconds;
			$perCustomer[$contactId] = ($perCustomer[$contactId] ?? 0) + $seconds;
			$out[] = ['memberId' => $memberId, 'contactId' => $contactId, 'source' => (string)$r['source'],
				'seconds' => $seconds, 'entryCount' => (int)$r['entry_count'], 'batchId' => (int)$r['batch_id']];
		}
		ksort($perMember);
		$customerIds = array_unique(array_merge(array_keys($perCustomer), array_keys($contracts)));
		sort($customerIds);
		$customers = [];
		foreach ($customerIds as $contactId) {
			$customers[] = ['contactId' => $contactId, 'seconds' => $perCustomer[$contactId] ?? 0,
				'contractedSeconds' => $contracts[$contactId]['seconds'] ?? null,
				'contractSource' => $contracts[$contactId]['source'] ?? null];
		}
		$members = [];
		foreach ($perMember as $memberId => $seconds) {
			$members[] = ['memberId' => $memberId, 'seconds' => $seconds];
		}
		return [
			'competence' => $competence,
			'closed' => $this->isCompetenceClosed($spaceId, $competence),
			'totalSeconds' => $total,
			'batches' => $this->currentBatches($spaceId, $competence),
			'members' => $members,
			'customers' => $customers,
			'rows' => $out,
		];
	}

	/**
	 * Work rows of the competence in the shape of the calculation kernel
	 * (the work rows of the revenue distribution kernel): customer and member as string references
	 * (contact and member IDs), weight of the member's terms valid in the
	 * competence, and the customer's contracted seconds (0 when none; for an
	 * internal customer without a stored contract, its own worked seconds, so
	 * the internal work is contracted once, as in the legacy statements); a
	 * manual contract takes precedence over a Kimai-derived one
	 * ({@see ContractedHours}).
	 *
	 * @return list<array{customer: string, member: string, seconds: int, weight: string, contractedSeconds: int}>
	 */
	public function kernelWork(int $spaceId, string $competence): array {
		$competence = Competence::parse($competence);
		$members = $this->members->of($spaceId, $competence);
		$rows = $this->hourRows($spaceId, $competence);
		$byContact = [];
		foreach ($rows as $r) {
			$byContact[(int)$r['contact_id']] = ($byContact[(int)$r['contact_id']] ?? 0) + (int)$r['seconds'];
		}
		// Legacy parity: the internal work is contracted once (each internal
		// customer its own hours), unless a contract was entered for it.
		$contracts = ContractedHours::forKernel($this->contractRows($spaceId, $competence), $byContact,
			$this->internalContacts($spaceId));
		$work = [];
		foreach ($rows as $r) {
			$key = $r['contact_id'] . ':' . $r['member_id'];
			$work[$key] ??= ['customer' => (string)$r['contact_id'], 'member' => (string)$r['member_id'], 'seconds' => 0,
				'weight' => $members[(int)$r['member_id']]['weight'] ?? '1',
				'contractedSeconds' => $contracts[(int)$r['contact_id']] ?? 0];
			$work[$key]['seconds'] += (int)$r['seconds'];
		}
		return array_values($work);
	}

	/** @throws DomainException competence_closed */
	public function requireOpen(int $spaceId, string $competence): void {
		if ($this->isCompetenceClosed($spaceId, $competence)) {
			throw new DomainException('competence_closed');
		}
	}

	/**
	 * Each distinct customer must be an active contact of the workspace; the
	 * first row naming a missing one carries the error.
	 *
	 * @param list<array{row: int, memberId: int, contactId: int, seconds: int, contactColumn: string}> $entries
	 */
	private function requireContacts(int $spaceId, array $entries): void {
		$checked = [];
		$errors = [];
		foreach ($entries as $e) {
			if (isset($checked[$e['contactId']])) {
				continue;
			}
			$checked[$e['contactId']] = true;
			try {
				$this->finance->requireActiveContact($spaceId, Application::APP_ID, $e['contactId']);
			} catch (DomainException $ex) {
				if ($ex->getMessage() !== 'contact_not_found') {
					throw $ex;
				}
				$errors[] = ['row' => $e['row'], 'column' => $e['contactColumn'], 'code' => 'contact_not_found',
					'reference' => (string)$e['contactId']];
			}
		}
		ImportErrors::throwIfAny($errors);
	}

	/**
	 * A source's contract of a customer without hours in the import must
	 * also name an active contact (row 0: no entry of the source).
	 *
	 * @param list<array{row: int, memberId: int, contactId: int, seconds: int, contactColumn: string}> $entries
	 * @param array<int, int> $contracts
	 */
	private function requireContractContacts(int $spaceId, array $entries, array $contracts): void {
		$known = array_fill_keys(array_column($entries, 'contactId'), true);
		$errors = [];
		foreach ($contracts as $contactId => $seconds) {
			if (isset($known[$contactId])) {
				continue;
			}
			try {
				$this->finance->requireActiveContact($spaceId, Application::APP_ID, $contactId);
			} catch (DomainException $ex) {
				if ($ex->getMessage() !== 'contact_not_found') {
					throw $ex;
				}
				$errors[] = ['row' => 0, 'column' => 'contract', 'code' => 'contact_not_found', 'reference' => (string)$contactId];
			}
		}
		ImportErrors::throwIfAny($errors);
	}

	/**
	 * @param list<array{row: int, memberId: int, contactId: int, seconds: int, contactColumn: string}> $entries
	 * @param array<int, int>|null $contracts contact ID → contracted seconds to store from this source, or null to keep
	 * @return LibreFinanceCooperativeProductionHoursImport
	 */
	private function store(int $spaceId, string $competence, string $source, array $entries, int $skipped,
		string $uid, ?array $contracts = null): array {
		$aggregate = [];
		$total = 0;
		foreach ($entries as $e) {
			$key = $e['memberId'] . ':' . $e['contactId'];
			$aggregate[$key] ??= ['memberId' => $e['memberId'], 'contactId' => $e['contactId'], 'seconds' => 0, 'count' => 0];
			$aggregate[$key]['seconds'] += $e['seconds'];
			$aggregate[$key]['count']++;
			$total += $e['seconds'];
		}
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			$q = $this->db->getQueryBuilder();
			$q->insert(self::BATCHES)->values([
				'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
				'competence' => $q->createNamedParameter($competence),
				'source' => $q->createNamedParameter($source),
				'row_count' => $q->createNamedParameter(count($aggregate), IQueryBuilder::PARAM_INT),
				'entry_count' => $q->createNamedParameter(count($entries), IQueryBuilder::PARAM_INT),
				'skipped_count' => $q->createNamedParameter($skipped, IQueryBuilder::PARAM_INT),
				'total_seconds' => $q->createNamedParameter($total, IQueryBuilder::PARAM_INT),
				'created_by' => $q->createNamedParameter($uid),
				'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$batchId = $q->getLastInsertId();
			$delete = $this->db->getQueryBuilder();
			$delete->delete(self::HOURS)
				->where($delete->expr()->eq('space_id', $delete->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($delete->expr()->eq('competence', $delete->createNamedParameter($competence)))
				->andWhere($delete->expr()->eq('source', $delete->createNamedParameter($source)));
			$replaced = $delete->executeStatement();
			foreach ($aggregate as $a) {
				$insert = $this->db->getQueryBuilder();
				$insert->insert(self::HOURS)->values([
					'space_id' => $insert->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
					'competence' => $insert->createNamedParameter($competence),
					'member_id' => $insert->createNamedParameter($a['memberId'], IQueryBuilder::PARAM_INT),
					'contact_id' => $insert->createNamedParameter($a['contactId'], IQueryBuilder::PARAM_INT),
					'seconds' => $insert->createNamedParameter($a['seconds'], IQueryBuilder::PARAM_INT),
					'entry_count' => $insert->createNamedParameter($a['count'], IQueryBuilder::PARAM_INT),
					'source' => $insert->createNamedParameter($source),
					'batch_id' => $insert->createNamedParameter($batchId, IQueryBuilder::PARAM_INT),
				])->executeStatement();
			}
			if ($contracts !== null) {
				$this->replaceSourceContracts($spaceId, $competence, $source, $contracts, $uid, $now);
			}
			$this->db->commit();
		} catch (DbException $e) {
			$this->db->rollBack();
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new DomainException('concurrent_change', previous: $e);
			}
			throw $e;
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return [
			'batchId' => $batchId,
			'competence' => $competence,
			'source' => $source,
			'rowCount' => count($aggregate),
			'entryCount' => count($entries),
			'skippedCount' => $skipped,
			'totalSeconds' => $total,
			'replacedRows' => $replaced,
			'contractedCustomers' => $contracts === null ? null : count($contracts),
		];
	}

	/**
	 * Replace the contracts of a source. Rows of the other source stay: a
	 * manual contract keeps shadowing the new Kimai one ({@see ContractedHours}).
	 *
	 * @param array<int, int> $contracts
	 */
	private function replaceSourceContracts(int $spaceId, string $competence, string $source, array $contracts,
		string $uid, int $now): void {
		$delete = $this->db->getQueryBuilder();
		$delete->delete(self::CONTRACTED)
			->where($delete->expr()->eq('space_id', $delete->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($delete->expr()->eq('competence', $delete->createNamedParameter($competence)))
			->andWhere($delete->expr()->eq('source', $delete->createNamedParameter($source)));
		$delete->executeStatement();
		foreach ($contracts as $contactId => $seconds) {
			$this->insertContract($spaceId, $competence, $contactId, $seconds, $source, $uid, $now);
		}
	}

	private function insertContract(int $spaceId, string $competence, int $contactId, int $seconds, string $source,
		string $uid, int $now): void {
		$q = $this->db->getQueryBuilder();
		$q->insert(self::CONTRACTED)->values([
			'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
			'competence' => $q->createNamedParameter($competence),
			'contact_id' => $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT),
			'seconds' => $q->createNamedParameter($seconds, IQueryBuilder::PARAM_INT),
			'source' => $q->createNamedParameter($source),
			'updated_by' => $q->createNamedParameter($uid),
			'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
	}

	/** @return list<array<string, mixed>> */
	private function hourRows(int $spaceId, string $competence): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::HOURS)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('competence', $q->createNamedParameter($competence)))
			->orderBy('member_id', 'ASC')->addOrderBy('contact_id', 'ASC')->addOrderBy('source', 'ASC');
		return $q->executeQuery()->fetchAllAssociative();
	}

	/** @return array<int, array{seconds: int, source: string}> contact ID → effective contract */
	private function contractRows(int $spaceId, string $competence): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::CONTRACTED)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('competence', $q->createNamedParameter($competence)));
		return ContractedHours::effective($q->executeQuery()->fetchAllAssociative());
	}

	/**
	 * The latest batch of each source of the competence, by source.
	 *
	 * @return list<array{id: int, source: string, rowCount: int, entryCount: int, skippedCount: int, totalSeconds: int, createdBy: string, createdAt: int}>
	 */
	private function currentBatches(int $spaceId, string $competence): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::BATCHES)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('competence', $q->createNamedParameter($competence)));
		$latest = [];
		foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
			$source = (string)$r['source'];
			if (!isset($latest[$source]) || (int)$r['id'] > (int)$latest[$source]['id']) {
				$latest[$source] = $r;
			}
		}
		ksort($latest, SORT_STRING);
		$batches = [];
		foreach ($latest as $r) {
			$batches[] = ['id' => (int)$r['id'], 'source' => (string)$r['source'],
				'rowCount' => (int)$r['row_count'], 'entryCount' => (int)$r['entry_count'],
				'skippedCount' => (int)$r['skipped_count'], 'totalSeconds' => (int)$r['total_seconds'],
				'createdBy' => (string)$r['created_by'], 'createdAt' => (int)$r['created_at']];
		}
		return $batches;
	}

	/** @return array<int, true> */
	private function internalContacts(int $spaceId): array {
		return array_fill_keys($this->settings->settings($spaceId)->internalContactIds, true);
	}
}
