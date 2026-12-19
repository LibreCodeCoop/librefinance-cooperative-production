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
use OCA\LibreFinanceCooperativeProduction\Domain\Production\LegacyFields;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Throwable;

/**
 * Sector contacts (lfcp_sector_contacts): the LibreFinance contact of a
 * legacy customer identity `<tax id>|<sector>`. The legacy keyed customers
 * by tax id and, when the entry had one, its sector (lower case), so one tax
 * id could be several customers (departments of one public body). An entry
 * whose core custom fields carry `customer_cnpj` and `sector` takes the
 * contact mapped here (LegacyFields, source `sector_mapping`); without a
 * mapping it keeps blocking (`customer_sector_unresolved`). Tax ids are
 * normalized like FinanceApi::contactsByTaxIds (punctuation and spaces
 * removed, upper case, [0-9A-Z]{1,40}); sectors are trimmed and lower case.
 * Callers pass the FinanceApi module gate first.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionSectorContact from ResponseDefinitions
 */
final class SectorContactService {
	public const MAX_ROWS = 1000;
	public const SECTOR_MAX_LENGTH = 120;
	private const TABLE = 'lfcp_sector_contacts';
	/** Ids per FinanceApi::contactsByIds read (its DOCUMENTS_MAX_IDS). */
	private const CHUNK = 500;

	public function __construct(
		private IDBConnection $db,
		private FinanceApi $finance,
		private ITimeFactory $time,
		private RunRepository $runs,
	) {
	}

	/** @return list<LibreFinanceCooperativeProductionSectorContact> ordered by tax id and sector */
	public function list(int $spaceId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->orderBy('tax_id', 'ASC')->addOrderBy('sector', 'ASC');
		$rows = array_map(self::row(...), $q->executeQuery()->fetchAllAssociative());
		usort($rows, static fn (array $a, array $b): int => [$a['taxId'], $a['sector']] <=> [$b['taxId'], $b['sector']]);
		return $rows;
	}

	/**
	 * Normalized tax id → normalized sector → contact id, for the run assembly.
	 *
	 * @return array<string, array<string, int>>
	 */
	public function lookup(int $spaceId): array {
		$map = [];
		foreach ($this->list($spaceId) as $row) {
			$map[$row['taxId']][$row['sector']] = $row['contactId'];
		}
		return $map;
	}

	/**
	 * Replace the workspace's whole list. Every row is validated before any
	 * write: tax id, sector, a contact of the workspace (archived contacts
	 * included: old entries name old customers), no repeated (tax id, sector)
	 * pair. Rows that do not change keep who saved them and when. The
	 * current rows are read inside the transaction, after the workspace lock
	 * (RunRepository::SPACE_LOCK).
	 *
	 * @param mixed $rows list of {taxId, sector, contactId}
	 * @return list<LibreFinanceCooperativeProductionSectorContact>
	 */
	public function replace(int $spaceId, mixed $rows, string $uid): array {
		if (!is_array($rows) || !array_is_list($rows)) {
			throw new DomainException('invalid_sector_contacts');
		}
		if (count($rows) > self::MAX_ROWS) {
			throw new DomainException('too_many_sector_contacts');
		}
		$wanted = [];
		foreach ($rows as $row) {
			if (!is_array($row) || !is_string($row['taxId'] ?? null) || !is_string($row['sector'] ?? null)
				|| !is_int($row['contactId'] ?? null) || $row['contactId'] <= 0) {
				throw new DomainException('invalid_sector_contacts');
			}
			$taxId = self::taxId($row['taxId']);
			$sector = self::sector($row['sector']);
			if ($taxId === null) {
				throw new DomainException('invalid_tax_id');
			}
			if ($sector === null) {
				throw new DomainException('invalid_sector');
			}
			$key = $taxId . '|' . $sector;
			if (isset($wanted[$key])) {
				throw new DomainException('duplicate_sector_contact');
			}
			$wanted[$key] = ['taxId' => $taxId, 'sector' => $sector, 'contactId' => $row['contactId']];
		}
		$this->requireContacts($spaceId, array_values(array_unique(array_column($wanted, 'contactId'))));

		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			// The workspace lock row first (as calculation and approval take
			// it), then the current rows under it: two concurrent replaces
			// never mix their lists.
			$this->runs->lock($spaceId, RunRepository::SPACE_LOCK);
			$current = [];
			foreach ($this->rawRows($spaceId) as $row) {
				$current[(string)$row['tax_id'] . '|' . (string)$row['sector']] = $row;
			}
			foreach ($current as $key => $row) {
				if (($wanted[$key]['contactId'] ?? null) === (int)$row['contact_id']) {
					unset($wanted[$key]);
					continue;
				}
				$delete = $this->db->getQueryBuilder();
				$delete->delete(self::TABLE)
					->where($delete->expr()->eq('space_id', $delete->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
					->andWhere($delete->expr()->eq('id', $delete->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
				$delete->executeStatement();
			}
			ksort($wanted, SORT_STRING);
			foreach ($wanted as $row) {
				$insert = $this->db->getQueryBuilder();
				$insert->insert(self::TABLE)->values([
					'space_id' => $insert->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
					'tax_id' => $insert->createNamedParameter($row['taxId']),
					'sector' => $insert->createNamedParameter($row['sector']),
					'contact_id' => $insert->createNamedParameter($row['contactId'], IQueryBuilder::PARAM_INT),
					'updated_by' => $insert->createNamedParameter($uid),
					'updated_at' => $insert->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				]);
				$insert->executeStatement();
			}
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new DomainException('concurrent_change', previous: $e);
			}
			throw $e;
		}
		return $this->list($spaceId);
	}

	/** Remove the mapping of one (tax id, sector) pair, given in any accepted spelling. */
	public function delete(int $spaceId, string $taxId, string $sector): void {
		$normalizedTaxId = self::taxId($taxId);
		$normalizedSector = self::sector($sector);
		if ($normalizedTaxId === null) {
			throw new DomainException('invalid_tax_id');
		}
		if ($normalizedSector === null) {
			throw new DomainException('invalid_sector');
		}
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('tax_id', $q->createNamedParameter($normalizedTaxId)))
			->andWhere($q->expr()->eq('sector', $q->createNamedParameter($normalizedSector)));
		if ($q->executeStatement() === 0) {
			throw new DomainException('mapping_not_found');
		}
	}

	/** Tax id with punctuation and spaces removed, upper case; null when not [0-9A-Z]{1,40}. */
	public static function taxId(string $value): ?string {
		$normalized = strtoupper(preg_replace('/[\s.\-\/]/', '', $value) ?? '');
		return preg_match('/^[0-9A-Z]{1,40}$/D', $normalized) ? $normalized : null;
	}

	/** Sector trimmed and in lower case; null when empty, longer than 120 characters or with control characters. */
	public static function sector(string $value): ?string {
		return LegacyFields::sector($value, self::SECTOR_MAX_LENGTH);
	}

	/** @param list<int> $ids */
	private function requireContacts(int $spaceId, array $ids): void {
		if ($ids === []) {
			return;
		}
		if (!method_exists($this->finance, 'contactsByIds')) {
			foreach ($ids as $id) {
				$this->finance->requireHistoricalContact($spaceId, Application::APP_ID, $id);
			}
			return;
		}
		$found = [];
		foreach (array_chunk($ids, self::CHUNK) as $chunk) {
			foreach ($this->finance->contactsByIds($spaceId, Application::APP_ID, $chunk)['contacts'] ?? [] as $contact) {
				$found[(int)$contact['id']] = true;
			}
		}
		foreach ($ids as $id) {
			if (!isset($found[$id])) {
				throw new DomainException('contact_not_found');
			}
		}
	}

	/** @return list<array<string, mixed>> */
	private function rawRows(int $spaceId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		return $q->executeQuery()->fetchAllAssociative();
	}

	/**
	 * @param array<string, mixed> $row
	 * @return LibreFinanceCooperativeProductionSectorContact
	 */
	private static function row(array $row): array {
		return [
			'taxId' => (string)$row['tax_id'],
			'sector' => (string)$row['sector'],
			'contactId' => (int)$row['contact_id'],
			'updatedBy' => (string)$row['updated_by'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}
}
