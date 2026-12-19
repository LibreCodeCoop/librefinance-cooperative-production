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
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Mapping of external customers (a CSV `customer_ref`, a Kimai customer ID) to
 * active LibreFinance contacts of the workspace (lfcp_customer_map). Callers
 * pass the FinanceApi module gate first.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionCustomerMapping from ResponseDefinitions
 */
final class CustomerMappingService {
	public const SOURCES = ['csv', 'kimai'];
	private const TABLE = 'lfcp_customer_map';

	public function __construct(
		private IDBConnection $db,
		private FinanceApi $finance,
		private ITimeFactory $time,
	) {
	}

	/** @return list<LibreFinanceCooperativeProductionCustomerMapping> */
	public function list(int $spaceId, ?string $source): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->orderBy('source', 'ASC')->addOrderBy('external_id', 'ASC');
		if ($source !== null) {
			$q->andWhere($q->expr()->eq('source', $q->createNamedParameter(self::source($source))));
		}
		return array_map(self::mapping(...), $q->executeQuery()->fetchAllAssociative());
	}

	/** @return array<string, int> external ID → contact ID of one source */
	public function contactsByExternal(int $spaceId, string $source): array {
		$map = [];
		foreach ($this->list($spaceId, $source) as $m) {
			$map[$m['externalId']] = $m['contactId'];
		}
		return $map;
	}

	/**
	 * Create or replace the mapping of an external customer.
	 *
	 * @return LibreFinanceCooperativeProductionCustomerMapping
	 */
	public function save(int $spaceId, string $source, string $externalId, int $contactId, ?string $externalName,
		string $uid): array {
		$source = self::source($source);
		$externalId = trim($externalId);
		if ($externalId === '' || mb_strlen($externalId) > 64 || preg_match('/[\x00-\x1F\x7F]/', $externalId)
			|| ($source === 'kimai' && !preg_match('/^[1-9][0-9]{0,17}$/D', $externalId))) {
			throw new DomainException('invalid_external_id');
		}
		if ($externalName !== null) {
			$externalName = trim($externalName);
			if (mb_strlen($externalName) > 255 || preg_match('/[\x00-\x1F\x7F]/', $externalName)) {
				throw new DomainException('invalid_external_name');
			}
			$externalName = $externalName === '' ? null : $externalName;
		}
		$this->finance->requireActiveContact($spaceId, Application::APP_ID, $contactId);
		$now = $this->time->getTime();
		$update = $this->db->getQueryBuilder();
		$update->update(self::TABLE)
			->set('contact_id', $update->createNamedParameter($contactId, IQueryBuilder::PARAM_INT))
			->set('external_name', $update->createNamedParameter($externalName,
				$externalName === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
			->set('updated_by', $update->createNamedParameter($uid))
			->set('updated_at', $update->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($update->expr()->eq('space_id', $update->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($update->expr()->eq('source', $update->createNamedParameter($source)))
			->andWhere($update->expr()->eq('external_id', $update->createNamedParameter($externalId)));
		if ($update->executeStatement() === 0) {
			$insert = $this->db->getQueryBuilder();
			$insert->insert(self::TABLE)->values([
				'space_id' => $insert->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
				'source' => $insert->createNamedParameter($source),
				'external_id' => $insert->createNamedParameter($externalId),
				'external_name' => $insert->createNamedParameter($externalName,
					$externalName === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
				'contact_id' => $insert->createNamedParameter($contactId, IQueryBuilder::PARAM_INT),
				'updated_by' => $insert->createNamedParameter($uid),
				'updated_at' => $insert->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			]);
			try {
				$insert->executeStatement();
			} catch (\OCP\DB\Exception $e) {
				if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw new DomainException('concurrent_change', previous: $e);
				}
				throw $e;
			}
		}
		foreach ($this->list($spaceId, $source) as $m) {
			if ($m['externalId'] === $externalId) {
				return $m;
			}
		}
		throw new DomainException('mapping_not_found');
	}

	public function delete(int $spaceId, int $mappingId): void {
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($mappingId, IQueryBuilder::PARAM_INT)));
		if ($q->executeStatement() === 0) {
			throw new DomainException('mapping_not_found');
		}
	}

	private static function source(string $source): string {
		if (!in_array($source, self::SOURCES, true)) {
			throw new DomainException('invalid_source');
		}
		return $source;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return LibreFinanceCooperativeProductionCustomerMapping
	 */
	private static function mapping(array $row): array {
		return [
			'id' => (int)$row['id'],
			'source' => (string)$row['source'] === 'kimai' ? 'kimai' : 'csv',
			'externalId' => (string)$row['external_id'],
			'externalName' => $row['external_name'] === null ? null : (string)$row['external_name'],
			'contactId' => (int)$row['contact_id'],
			'updatedBy' => (string)$row['updated_by'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}
}
