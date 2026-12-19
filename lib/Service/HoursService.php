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
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\Duration;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\HoursCsvParser;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\KimaiTimesheetMapper;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\LegacyHoursRules;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\Competence;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\TaxId;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\Kimai\KimaiClient;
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
 * source (csv or kimai); rows of the other source stay. Every row is validated
 * before anything is written: one error refuses the whole competence.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionHoursImport from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionHoursSummary from ResponseDefinitions
 */
final class HoursService {
	public const SOURCES = ['csv', 'kimai'];
	public const MAX_CONTRACTS = 500;
	private const HOURS = 'lfcp_work_hours';
	private const BATCHES = 'lfcp_hour_batches';
	private const CONTRACTED = 'lfcp_contracted_hours';

	public function __construct(
		private IDBConnection $db,
		private FinanceApi $finance,
		private ITimeFactory $time,
		private MemberService $members,
		private CustomerMappingService $mappings,
		private KimaiSettingsService $kimai,
		private KimaiClient $client,
		private SettingsService $settings,
	) {
	}

	/**
	 * Hook for the competence close: once a production run of the competence
	 * is closed, its hours are frozen and every import or contract change is
	 * refused with competence_closed. There are no runs yet, so nothing is
	 * closed; the run slice replaces this body with its own check.
	 */
	public function isCompetenceClosed(int $spaceId, string $competence): bool {
		return false;
	}

	/** @return LibreFinanceCooperativeProductionHoursImport */
	public function importCsv(int $spaceId, string $competence, string $csv, string $uid): array {
		$competence = Competence::parse($competence);
		$this->requireOpen($spaceId, $competence);
		$entries = HoursCsvParser::parse($csv, $competence);
		$members = $this->activeMembers($spaceId, $competence);
		$byTax = [];
		foreach ($members as $id => $m) {
			$byTax[$m['taxId']] = $id;
		}
		$customerRefs = $this->mappings->contactsByExternal($spaceId, 'csv');
		$errors = [];
		$resolved = [];
		foreach ($entries as $e) {
			$memberId = $e['memberId'] ?? ($e['memberTaxId'] !== null ? ($byTax[$e['memberTaxId']] ?? null) : null);
			$column = $e['memberId'] !== null ? 'member_id' : 'member_tax_id';
			if ($memberId === null || !isset($members[$memberId])) {
				$errors[] = ['row' => $e['row'], 'column' => $column, 'code' => 'member_not_found'];
			} elseif (!$members[$memberId]['active']) {
				$errors[] = ['row' => $e['row'], 'column' => $column, 'code' => 'member_inactive'];
			}
			$contactId = $e['contactId'] ?? ($e['customerRef'] !== null ? ($customerRefs[$e['customerRef']] ?? null) : null);
			if ($contactId === null) {
				$errors[] = ['row' => $e['row'], 'column' => 'customer_ref', 'code' => 'customer_not_mapped'];
			}
			$resolved[] = ['row' => $e['row'], 'memberId' => (int)$memberId, 'contactId' => (int)$contactId,
				'seconds' => $e['seconds'], 'contactColumn' => $e['contactId'] !== null ? 'customer_contact_id' : 'customer_ref'];
		}
		ImportErrors::throwIfAny($errors);
		$this->requireContacts($spaceId, $resolved);
		return $this->store($spaceId, $competence, 'csv', $resolved, 0, $uid);
	}

	/**
	 * Fetch the competence's timesheets from Kimai and replace its Kimai rows.
	 * As the legacy ETL, entries of external customers on projects without a
	 * time budget or inactive in the month are skipped (counted in
	 * skippedCount). With $contracted, the contracted hours of the imported
	 * external customers are derived per project from the Kimai time budgets
	 * and worked time ({@see LegacyHoursRules::contracts}), except where a
	 * manual contract exists. Kimai's budgetType is ignored, as in the legacy.
	 *
	 * @return LibreFinanceCooperativeProductionHoursImport
	 */
	public function importKimai(int $spaceId, string $competence, bool $contracted, string $uid): array {
		$competence = Competence::parse($competence);
		$this->requireOpen($spaceId, $competence);
		$connection = $this->kimai->connection($spaceId);
		$members = $this->activeMembers($spaceId, $competence);
		$timesheets = $this->client->timesheets($connection['baseUrl'], $connection['token'], $competence);
		$mapped = KimaiTimesheetMapper::map($timesheets, $competence, $connection['userField'],
			$this->kimai->memberByKimaiUser($spaceId), $this->mappings->contactsByExternal($spaceId, 'kimai'));
		$errors = [];
		foreach ($mapped['entries'] as $e) {
			if (!isset($members[$e['memberId']])) {
				$errors[] = ['row' => $e['row'], 'column' => 'user', 'code' => 'member_not_found', 'reference' => (string)$e['memberId']];
			} elseif (!$members[$e['memberId']]['active']) {
				$errors[] = ['row' => $e['row'], 'column' => 'user', 'code' => 'member_inactive', 'reference' => (string)$e['memberId']];
			}
		}
		ImportErrors::throwIfAny(array_values(array_intersect_key($errors,
			array_unique(array_map(static fn (array $e): string => $e['code'] . $e['reference'], $errors)))));
		// Legacy parity (LegacyHoursRules): external customers count only the
		// hours of budgeted projects active in the month; internal ones all.
		$internal = $this->internalContacts($spaceId);
		$projects = [];
		foreach ($mapped['entries'] as $e) {
			if (!isset($internal[$e['contactId']]) && !isset($projects[$e['projectId']])) {
				$projects[$e['projectId']] = $this->client->project($connection['baseUrl'], $connection['token'], $e['projectId']);
			}
		}
		$countable = LegacyHoursRules::countable($mapped['entries'], $internal, $projects, $competence);
		$entries = array_map(static fn (array $e): array => [
			'row' => $e['row'], 'memberId' => $e['memberId'], 'contactId' => $e['contactId'], 'seconds' => $e['seconds'],
			'contactColumn' => 'customer'], $countable['entries']);
		$this->requireContacts($spaceId, $entries);
		$contracts = null;
		if ($contracted) {
			$projectBudgets = array_map(static fn (array $p): int => LegacyHoursRules::budget($p['timeBudget'] ?? null), $projects);
			$customerBudgets = [];
			foreach ($countable['entries'] as $e) {
				if (!isset($internal[$e['contactId']]) && !isset($customerBudgets[$e['kimaiCustomerId']])) {
					$customer = $this->client->customer($connection['baseUrl'], $connection['token'], $e['kimaiCustomerId']);
					$customerBudgets[$e['kimaiCustomerId']] = LegacyHoursRules::budget($customer['timeBudget'] ?? null);
				}
			}
			$contracts = array_filter(LegacyHoursRules::contracts($countable['entries'], $internal, $projectBudgets, $customerBudgets),
				static fn (int $seconds): bool => $seconds > 0);
		}
		return $this->store($spaceId, $competence, 'kimai', $entries, $mapped['skipped'] + $countable['dropped'], $uid,
			$contracts);
	}

	/**
	 * Replace the manually contracted hours of the competence (a Kimai-derived
	 * contract of the same customer is replaced as well).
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
			if (!is_int($value) || $value <= 0 || $value > Duration::MAX_SECONDS) {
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
			if ($seconds !== []) {
				$drop = $this->db->getQueryBuilder();
				$drop->delete(self::CONTRACTED)
					->where($drop->expr()->eq('space_id', $drop->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
					->andWhere($drop->expr()->eq('competence', $drop->createNamedParameter($competence)))
					->andWhere($drop->expr()->in('contact_id',
						$drop->createNamedParameter(array_keys($seconds), IQueryBuilder::PARAM_INT_ARRAY)));
				$drop->executeStatement();
			}
			foreach ($seconds as $contactId => $value) {
				$this->insertContract($spaceId, $competence, $contactId, $value, 'manual', $uid, $now);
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
			$out[] = ['memberId' => $memberId, 'contactId' => $contactId, 'source' => self::sourceOf((string)$r['source']),
				'seconds' => $seconds, 'entryCount' => (int)$r['entry_count'], 'batchId' => (int)$r['batch_id']];
		}
		ksort($perMember);
		$customerIds = array_unique(array_merge(array_keys($perCustomer), array_keys($contracts)));
		sort($customerIds);
		$customers = [];
		foreach ($customerIds as $contactId) {
			$customers[] = ['contactId' => $contactId, 'seconds' => $perCustomer[$contactId] ?? 0,
				'contractedSeconds' => isset($contracts[$contactId]) ? (int)$contracts[$contactId]['seconds'] : null,
				'contractSource' => isset($contracts[$contactId])
					? ((string)$contracts[$contactId]['source'] === 'kimai' ? 'kimai' : 'manual') : null];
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
	 * (CompetenceInput::$work): customer and member as string references
	 * (contact and member IDs), weight of the member's terms valid in the
	 * competence, and the customer's contracted seconds (0 when none; for an
	 * internal customer without a stored contract, the competence's total on
	 * all internal customers, as the legacy ETL).
	 *
	 * @return list<array{customer: string, member: string, seconds: int, weight: string, contractedSeconds: int}>
	 */
	public function kernelWork(int $spaceId, string $competence): array {
		$competence = Competence::parse($competence);
		$members = $this->activeMembers($spaceId, $competence);
		$contracts = array_map(static fn (array $c): int => (int)$c['seconds'], $this->contractRows($spaceId, $competence));
		$rows = $this->hourRows($spaceId, $competence);
		$byContact = [];
		foreach ($rows as $r) {
			$byContact[(int)$r['contact_id']] = ($byContact[(int)$r['contact_id']] ?? 0) + (int)$r['seconds'];
		}
		// Legacy parity: an internal customer's contract is the month's total
		// on all internal customers, unless a contract was entered for it.
		$contracts += LegacyHoursRules::internalContracts($byContact, $this->internalContacts($spaceId));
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

	private function requireOpen(int $spaceId, string $competence): void {
		if ($this->isCompetenceClosed($spaceId, $competence)) {
			throw new DomainException('competence_closed');
		}
	}

	/**
	 * Members of the workspace with their terms valid in the competence.
	 *
	 * @return array<int, array{taxId: string, active: bool, weight: string}>
	 */
	private function activeMembers(int $spaceId, string $competence): array {
		$members = [];
		foreach ($this->members->list($spaceId, $competence)['members'] as $entry) {
			$members[$entry['member']['id']] = [
				'taxId' => TaxId::parse($entry['member']['taxId'])->digits,
				'active' => $entry['active'],
				'weight' => $entry['version']['weight'] ?? '1',
			];
		}
		return $members;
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
			'source' => self::sourceOf($source),
			'rowCount' => count($aggregate),
			'entryCount' => count($entries),
			'skippedCount' => $skipped,
			'totalSeconds' => $total,
			'replacedRows' => $replaced,
			'contractedCustomers' => $contracts === null ? null : count($contracts),
		];
	}

	/**
	 * Replace the contracts of a source; customers with a manual contract keep it.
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
		$existing = $this->contractRows($spaceId, $competence);
		foreach ($contracts as $contactId => $seconds) {
			if (!isset($existing[$contactId])) {
				$this->insertContract($spaceId, $competence, $contactId, $seconds, $source, $uid, $now);
			}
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

	/** @return array<int, array<string, mixed>> contact ID → row */
	private function contractRows(int $spaceId, string $competence): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::CONTRACTED)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('competence', $q->createNamedParameter($competence)));
		$rows = [];
		foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
			$rows[(int)$r['contact_id']] = $r;
		}
		return $rows;
	}

	/** @return list<array{id: int, source: 'csv'|'kimai', rowCount: int, entryCount: int, skippedCount: int, totalSeconds: int, createdBy: string, createdAt: int}> */
	private function currentBatches(int $spaceId, string $competence): array {
		$batches = [];
		foreach (self::SOURCES as $source) {
			$q = $this->db->getQueryBuilder();
			$q->select('*')->from(self::BATCHES)
				->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->eq('competence', $q->createNamedParameter($competence)))
				->andWhere($q->expr()->eq('source', $q->createNamedParameter($source)))
				->orderBy('id', 'DESC')
				->setMaxResults(1);
			$r = $q->executeQuery()->fetchAssociative();
			if ($r !== false) {
				$batches[] = ['id' => (int)$r['id'], 'source' => self::sourceOf((string)$r['source']),
					'rowCount' => (int)$r['row_count'], 'entryCount' => (int)$r['entry_count'],
					'skippedCount' => (int)$r['skipped_count'], 'totalSeconds' => (int)$r['total_seconds'],
					'createdBy' => (string)$r['created_by'], 'createdAt' => (int)$r['created_at']];
			}
		}
		return $batches;
	}

	/** @return 'csv'|'kimai' */
	private static function sourceOf(string $source): string {
		return $source === 'kimai' ? 'kimai' : 'csv';
	}

	/** @return array<int, true> */
	private function internalContacts(int $spaceId): array {
		return array_fill_keys($this->settings->settings($spaceId)->internalContactIds, true);
	}
}
