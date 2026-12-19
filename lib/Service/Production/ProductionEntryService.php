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
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\Decimal;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\Competence;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\ValuedEntries;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Throwable;

/**
 * Valued production entries of a worked competence (lfcp_production_entries),
 * posted by a source app for workspaces whose production model is
 * valued_entries (see docs/PRODUCTION-ENTRIES.md). Callers pass the
 * FinanceApi module gate first.
 *
 * A post is all or nothing and idempotent per (source, externalKey): an
 * identical entry is left as it is, a new one is added, a different content
 * for a stored key is an entry_conflict unless `replace` replaces the whole
 * (competence, source) batch. Writes hold the competence's guard row
 * (RunRepository::lock) and are refused (competence_closed) once a run of
 * the competence is approved; an identical replay changes nothing and is
 * answered even then.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionEntryPost from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionEntryList from ResponseDefinitions
 */
final class ProductionEntryService {
	private const TABLE = 'lfcp_production_entries';
	/** Ids per LibreFinance contact read and keys per IN query. */
	private const CHUNK = 500;

	public function __construct(
		private IDBConnection $db,
		private FinanceApi $finance,
		private ITimeFactory $time,
		private SettingsService $settings,
		private RunRepository $runs,
	) {
	}

	/**
	 * @param mixed $entries list of entry objects (validated here)
	 * @return array{changed: bool, result: LibreFinanceCooperativeProductionEntryPost}
	 */
	public function post(int $spaceId, string $competence, mixed $source, mixed $entries, bool $replace, string $uid): array {
		$competence = Competence::parse($competence);
		if (!$this->settings->settings($spaceId)->valuedEntries()) {
			throw new DomainException('valued_entries_disabled');
		}
		$parsed = ValuedEntries::parse($source, $entries);
		$source = $parsed['source'];
		$entries = $parsed['entries'];
		$this->requireMembersAndContacts($spaceId, $entries);
		$batchHash = hash('sha256', json_encode([$competence, $source, array_map(
			static fn (array $e): array => [$e['externalKey'], ...ValuedEntries::content($e)], $entries)],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		$now = $this->time->getTime();

		$this->db->beginTransaction();
		try {
			$closing = $this->runs->lock($spaceId, $competence);
			$stored = $this->byKeys($spaceId, $source, array_column($entries, 'externalKey'));
			$errors = [];
			$insert = [];
			$keep = [];
			foreach ($entries as $i => $entry) {
				$row = $stored[$entry['externalKey']] ?? null;
				if ($row === null) {
					$insert[] = $entry;
					continue;
				}
				if ((string)$row['competence'] !== $competence) {
					$errors[] = ['row' => $i + 1, 'column' => 'externalKey', 'code' => 'entry_in_other_competence',
						'reference' => (string)$row['competence']];
				} elseif (ValuedEntries::content(self::entry($row)) === ValuedEntries::content($entry)) {
					$keep[(int)$row['id']] = true;
				} elseif ($replace) {
					$insert[] = $entry;
				} else {
					$errors[] = ['row' => $i + 1, 'column' => 'externalKey', 'code' => 'entry_conflict',
						'reference' => $entry['externalKey']];
				}
			}
			ImportErrors::throwIfAny($errors, 'entry_conflict');
			$delete = [];
			if ($replace) {
				foreach ($this->rows($spaceId, $competence, $source) as $row) {
					if (!isset($keep[(int)$row['id']])) {
						$delete[] = (int)$row['id'];
					}
				}
			}
			$changed = $insert !== [] || $delete !== [];
			if ($changed && $closing['approvedRunId'] !== null) {
				throw new DomainException('competence_closed');
			}
			foreach (array_chunk($delete, self::CHUNK) as $chunk) {
				$q = $this->db->getQueryBuilder();
				$q->delete(self::TABLE)
					->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
					->andWhere($q->expr()->in('id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
				$q->executeStatement();
			}
			foreach ($insert as $entry) {
				$this->insert($spaceId, $competence, $source, $entry, $batchHash, $uid, $now);
			}
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw RunRepository::concurrent($e);
		}
		$replaced = count(array_filter($insert, static fn (array $e): bool => isset($stored[$e['externalKey']])));
		$list = $this->list($spaceId, $competence, $source);
		return ['changed' => $changed, 'result' => [
			'competence' => $competence,
			'source' => $source,
			'batchHash' => $batchHash,
			'received' => count($entries),
			'inserted' => count($insert) - $replaced,
			'replaced' => $replaced,
			'removed' => count($delete) - $replaced,
			'unchanged' => count($keep),
			'entryCount' => $list['entryCount'],
			'totalCents' => $list['totalCents'],
		]];
	}

	/**
	 * Remove every entry of a source in an open competence.
	 *
	 * @return array{competence: string, source: string, removed: int}
	 */
	public function delete(int $spaceId, string $competence, string $source, string $uid): array {
		$competence = Competence::parse($competence);
		if (!preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/D', $source)) {
			throw new DomainException('invalid_source');
		}
		$this->db->beginTransaction();
		try {
			$closing = $this->runs->lock($spaceId, $competence);
			$ids = array_map(static fn (array $r): int => (int)$r['id'], $this->rows($spaceId, $competence, $source));
			if ($ids !== [] && $closing['approvedRunId'] !== null) {
				throw new DomainException('competence_closed');
			}
			foreach (array_chunk($ids, self::CHUNK) as $chunk) {
				$q = $this->db->getQueryBuilder();
				$q->delete(self::TABLE)
					->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
					->andWhere($q->expr()->in('id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
				$q->executeStatement();
			}
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw RunRepository::concurrent($e);
		}
		return ['competence' => $competence, 'source' => $source, 'removed' => count($ids)];
	}

	/**
	 * Entries of the competence (of one source, or all), with totals per
	 * member and per source.
	 *
	 * @return LibreFinanceCooperativeProductionEntryList
	 */
	public function list(int $spaceId, string $competence, ?string $source = null): array {
		$competence = Competence::parse($competence);
		$entries = $this->forCompetence($spaceId, $competence, $source);
		$members = [];
		$sources = [];
		$total = 0;
		foreach ($entries as $e) {
			$members[$e['memberId']] ??= ['memberId' => $e['memberId'], 'entryCount' => 0, 'amountCents' => 0];
			$members[$e['memberId']]['entryCount']++;
			$members[$e['memberId']]['amountCents'] += $e['amountCents'];
			$sources[$e['source']] ??= ['source' => $e['source'], 'entryCount' => 0, 'amountCents' => 0];
			$sources[$e['source']]['entryCount']++;
			$sources[$e['source']]['amountCents'] += $e['amountCents'];
			$total += $e['amountCents'];
		}
		ksort($members);
		ksort($sources, SORT_STRING);
		return [
			'competence' => $competence,
			'source' => $source,
			'closed' => $this->runs->isApproved($spaceId, $competence),
			'entryCount' => count($entries),
			'totalCents' => $total,
			'members' => array_values($members),
			'sources' => array_values($sources),
			'entries' => $entries,
		];
	}

	/**
	 * Entries of the competence ordered by source and external key.
	 *
	 * @return list<array{source: string, externalKey: string, memberId: int, contactId: int, contractRef: ?string,
	 *     units: string, unitsKind: string, amountCents: int, evidenceRef: ?string, batchHash: string,
	 *     createdBy: string, createdAt: int}>
	 */
	public function forCompetence(int $spaceId, string $competence, ?string $source = null): array {
		$entries = array_map(static fn (array $row): array => self::entry($row), $this->rows($spaceId, $competence, $source));
		// Byte-wise order: '<=>' would compare numeric-looking keys as numbers ("010" == "10").
		usort($entries, static fn (array $a, array $b): int => strcmp((string)$a['source'], (string)$b['source']) ?: strcmp((string)$a['externalKey'], (string)$b['externalKey']));
		return $entries;
	}

	/** Digest of what a calculation reads of the competence's entries (all sources). */
	public function digest(int $spaceId, string $competence): string {
		return self::digestOf($this->forCompetence($spaceId, $competence));
	}

	/** @param list<array<string, mixed>> $entries as forCompetence() returns them */
	public static function digestOf(array $entries): string {
		return hash('sha256', json_encode(array_map(static fn (array $e): array => [$e['source'], $e['externalKey'],
			...ValuedEntries::content($e)], $entries), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
	}

	/**
	 * Every member must be a member of the workspace and every contact a
	 * LibreFinance contact of the workspace (inactive ones accepted: the
	 * month may be past); each unknown one is reported on its first entry.
	 *
	 * @param list<array{memberId: int, contactId: int}> $entries
	 */
	private function requireMembersAndContacts(int $spaceId, array $entries): void {
		$memberIds = array_values(array_unique(array_column($entries, 'memberId')));
		$known = [];
		foreach (array_chunk($memberIds, self::CHUNK) as $chunk) {
			$q = $this->db->getQueryBuilder();
			$q->select('id')->from('lfcp_members')
				->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->in('id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
				$known[(int)$row['id']] = true;
			}
		}
		$contacts = $this->existingContacts($spaceId, array_values(array_unique(array_column($entries, 'contactId'))));
		$errors = [];
		$reported = [];
		foreach ($entries as $i => $e) {
			if (!isset($known[$e['memberId']]) && !isset($reported['m' . $e['memberId']])) {
				$reported['m' . $e['memberId']] = true;
				$errors[] = ['row' => $i + 1, 'column' => 'memberId', 'code' => 'member_not_found',
					'reference' => (string)$e['memberId']];
			}
			if (!isset($contacts[$e['contactId']]) && !isset($reported['c' . $e['contactId']])) {
				$reported['c' . $e['contactId']] = true;
				$errors[] = ['row' => $i + 1, 'column' => 'contactId', 'code' => 'contact_not_found',
					'reference' => (string)$e['contactId']];
			}
		}
		ImportErrors::throwIfAny($errors);
	}

	/**
	 * The ids among $ids that are LibreFinance contacts of the workspace,
	 * read in chunks (FinanceApi::contactsByIds), or one by one on a core
	 * without that reader.
	 *
	 * @param list<int> $ids
	 * @return array<int, true>
	 */
	public function existingContacts(int $spaceId, array $ids): array {
		$found = [];
		if (method_exists($this->finance, 'contactsByIds')) {
			foreach (array_chunk($ids, self::CHUNK) as $chunk) {
				foreach ($this->finance->contactsByIds($spaceId, Application::APP_ID, $chunk)['contacts'] ?? [] as $contact) {
					$found[(int)$contact['id']] = true;
				}
			}
			return $found;
		}
		foreach ($ids as $id) {
			try {
				$this->finance->requireHistoricalContact($spaceId, Application::APP_ID, $id);
				$found[$id] = true;
			} catch (DomainException $e) {
				if ($e->getMessage() !== 'contact_not_found') {
					throw $e;
				}
			}
		}
		return $found;
	}

	/**
	 * @param list<string> $keys
	 * @return array<string, array<string, mixed>> external key → stored row
	 */
	private function byKeys(int $spaceId, string $source, array $keys): array {
		$out = [];
		foreach (array_chunk($keys, self::CHUNK) as $chunk) {
			$q = $this->db->getQueryBuilder();
			$q->select('*')->from(self::TABLE)
				->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->eq('source', $q->createNamedParameter($source)))
				->andWhere($q->expr()->in('external_key', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
				$out[(string)$row['external_key']] = $row;
			}
		}
		return $out;
	}

	/** @return list<array<string, mixed>> */
	private function rows(int $spaceId, string $competence, ?string $source): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('competence', $q->createNamedParameter($competence)));
		if ($source !== null) {
			$q->andWhere($q->expr()->eq('source', $q->createNamedParameter($source)));
		}
		$q->orderBy('source')->addOrderBy('external_key');
		return $q->executeQuery()->fetchAllAssociative();
	}

	/**
	 * @param array{externalKey: string, memberId: int, contactId: int, contractRef: ?string, units: string,
	 *     unitsKind: string, amountCents: int, evidenceRef: ?string} $entry
	 */
	private function insert(int $spaceId, string $competence, string $source, array $entry, string $batchHash,
		string $uid, int $now): void {
		$nullable = static fn (?string $v): array => [$v, $v === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR];
		$values = [
			'space_id' => [$spaceId, IQueryBuilder::PARAM_INT],
			'competence' => [$competence, IQueryBuilder::PARAM_STR],
			'source' => [$source, IQueryBuilder::PARAM_STR],
			'external_key' => [$entry['externalKey'], IQueryBuilder::PARAM_STR],
			'member_id' => [$entry['memberId'], IQueryBuilder::PARAM_INT],
			'contact_id' => [$entry['contactId'], IQueryBuilder::PARAM_INT],
			'contract_ref' => $nullable($entry['contractRef']),
			'units' => [$entry['units'], IQueryBuilder::PARAM_STR],
			'units_kind' => [$entry['unitsKind'], IQueryBuilder::PARAM_STR],
			'amount_cents' => [$entry['amountCents'], IQueryBuilder::PARAM_INT],
			'evidence_ref' => $nullable($entry['evidenceRef']),
			'batch_hash' => [$batchHash, IQueryBuilder::PARAM_STR],
			'created_by' => [$uid, IQueryBuilder::PARAM_STR],
			'created_at' => [$now, IQueryBuilder::PARAM_INT],
		];
		$q = $this->db->getQueryBuilder();
		$q->insert(self::TABLE)->values(array_map(static fn (array $v): mixed => $q->createNamedParameter($v[0], $v[1]),
			$values))->executeStatement();
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{source: string, externalKey: string, memberId: int, contactId: int, contractRef: ?string,
	 *     units: string, unitsKind: string, amountCents: int, evidenceRef: ?string, batchHash: string,
	 *     createdBy: string, createdAt: int}
	 */
	private static function entry(array $row): array {
		return [
			'source' => (string)$row['source'],
			'externalKey' => (string)$row['external_key'],
			'memberId' => (int)$row['member_id'],
			'contactId' => (int)$row['contact_id'],
			'contractRef' => ($row['contract_ref'] ?? null) === null ? null : (string)$row['contract_ref'],
			'units' => Decimal::canonical((string)$row['units']) ?? (string)$row['units'],
			'unitsKind' => (string)$row['units_kind'],
			'amountCents' => (int)$row['amount_cents'],
			'evidenceRef' => ($row['evidence_ref'] ?? null) === null ? null : (string)$row['evidence_ref'],
			'batchHash' => (string)$row['batch_hash'],
			'createdBy' => (string)$row['created_by'],
			'createdAt' => (int)$row['created_at'],
		];
	}
}
