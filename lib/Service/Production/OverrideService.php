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
use OCA\LibreFinanceCooperativeProduction\Domain\Member\Competence;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Module-side overrides of core financial entries (lfcp_overrides), keyed by
 * core ids: a cash event (FinanceApi::cashEvents eventKey) or a document id.
 * They hold what the legacy kept in Akaunting custom fields and the core has
 * no field for: the financial competence (`transaction_of_month`), the fixed
 * administrative discount (`discount_percentage`), the production treatment
 * (`production_treatment`: include_pending | ignore) and the contract
 * customer of a standalone journal or a bill (`customer_reference`). Callers
 * pass the FinanceApi module gate first. Approved runs keep their own input
 * snapshot; an override of an entry an approved run read, or into an
 * approved revenue month, is refused (competence_closed).
 *
 * @psalm-import-type LibreFinanceCooperativeProductionOverride from ResponseDefinitions
 */
final class OverrideService {
	public const KINDS = ['event', 'document'];
	public const TREATMENTS = ['include_pending', 'ignore'];
	private const TABLE = 'lfcp_overrides';

	public function __construct(
		private IDBConnection $db,
		private FinanceApi $finance,
		private ITimeFactory $time,
		private RunRepository $runs,
	) {
	}

	/** @return list<LibreFinanceCooperativeProductionOverride> */
	public function list(int $spaceId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return array_map(self::override(...), $q->executeQuery()->fetchAllAssociative());
	}

	/**
	 * Overrides in the shape of the classifier, keyed 'event:<eventKey>' or 'document:<id>'.
	 *
	 * @return array<string, array{competence: ?string, discountPercent: ?string, treatment: ?string, customerContactId: ?int}>
	 */
	public function forClassifier(int $spaceId): array {
		$out = [];
		foreach ($this->list($spaceId) as $o) {
			$out[$o['entityKind'] . ':' . $o['entityKey']] = [
				'competence' => $o['competence'],
				'discountPercent' => $o['discountPercent'],
				'treatment' => $o['treatment'],
				'customerContactId' => $o['customerContactId'],
			];
		}
		return $out;
	}

	/**
	 * Create or replace the override of one core entry.
	 *
	 * @return LibreFinanceCooperativeProductionOverride
	 */
	public function save(int $spaceId, string $entityKind, string $entityKey, ?string $competence,
		?string $discountPercent, ?string $treatment, ?int $customerContactId, string $uid): array {
		if (!in_array($entityKind, self::KINDS, true)) {
			throw new DomainException('invalid_entity_kind');
		}
		$pattern = $entityKind === 'event' ? '/^(alloc|hist|journal):[1-9][0-9]{0,18}$/D' : '/^[1-9][0-9]{0,18}$/D';
		if (!preg_match($pattern, $entityKey)) {
			throw new DomainException('invalid_entity_key');
		}
		if ($competence !== null) {
			$competence = Competence::parse($competence);
		}
		if ($discountPercent !== null) {
			$canonical = Decimal::canonical(trim($discountPercent));
			if ($canonical === null || !preg_match('/^[0-9]{1,3}(\.[0-9]{1,6})?$/D', $canonical)
				|| bccomp($canonical, '0', 6) <= 0 || bccomp($canonical, '100', 6) > 0) {
				throw new DomainException('invalid_discount_percent');
			}
			$discountPercent = $canonical;
		}
		if ($treatment !== null && (!in_array($treatment, self::TREATMENTS, true)
			|| ($treatment === 'include_pending' && $entityKind !== 'document'))) {
			// "Include even if unpaid" applies to customer invoices only (legacy production-treatment).
			throw new DomainException('invalid_treatment');
		}
		if ($competence === null && $discountPercent === null && $treatment === null && $customerContactId === null) {
			throw new DomainException('empty_override');
		}
		if ($customerContactId !== null) {
			// Inactive (historical) contacts are fine: old entries name old customers.
			$this->finance->requireHistoricalContact($spaceId, Application::APP_ID, $customerContactId);
		}
		$this->requireOpen($spaceId, $entityKind, $entityKey, $competence);
		$values = [
			'competence' => [$competence, $competence === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR],
			'discount_percent' => [$discountPercent, $discountPercent === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR],
			'treatment' => [$treatment, $treatment === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR],
			'customer_contact_id' => [$customerContactId, $customerContactId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT],
			'updated_by' => [$uid, IQueryBuilder::PARAM_STR],
			'updated_at' => [$this->time->getTime(), IQueryBuilder::PARAM_INT],
		];
		$update = $this->db->getQueryBuilder();
		$update->update(self::TABLE);
		foreach ($values as $column => [$value, $type]) {
			$update->set($column, $update->createNamedParameter($value, $type));
		}
		$update->where($update->expr()->eq('space_id', $update->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($update->expr()->eq('entity_kind', $update->createNamedParameter($entityKind)))
			->andWhere($update->expr()->eq('entity_key', $update->createNamedParameter($entityKey)));
		if ($update->executeStatement() === 0) {
			$insert = $this->db->getQueryBuilder();
			$insert->insert(self::TABLE)
				->setValue('space_id', $insert->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT))
				->setValue('entity_kind', $insert->createNamedParameter($entityKind))
				->setValue('entity_key', $insert->createNamedParameter($entityKey));
			foreach ($values as $column => [$value, $type]) {
				$insert->setValue($column, $insert->createNamedParameter($value, $type));
			}
			try {
				$insert->executeStatement();
			} catch (DbException $e) {
				if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw new DomainException('concurrent_change', previous: $e);
				}
				throw $e;
			}
		}
		foreach ($this->list($spaceId) as $o) {
			if ($o['entityKind'] === $entityKind && $o['entityKey'] === $entityKey) {
				return $o;
			}
		}
		throw new DomainException('override_not_found');
	}

	public function delete(int $spaceId, int $overrideId): void {
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($overrideId, IQueryBuilder::PARAM_INT)));
		if ($q->executeStatement() === 0) {
			throw new DomainException('override_not_found');
		}
	}

	/**
	 * An override never changes what an approved run read: refused with
	 * competence_closed when an approved run has a line of the entry, or when
	 * it would move the entry into a revenue month whose run is approved.
	 */
	private function requireOpen(int $spaceId, string $entityKind, string $entityKey, ?string $competence): void {
		if ($this->runs->inApprovedRun($spaceId, $entityKind, $entityKey)) {
			throw new DomainException('competence_closed');
		}
		if ($competence !== null) {
			foreach ($this->runs->runs($spaceId, null, RunRepository::APPROVED) as $run) {
				if ((string)$run['revenue_competence'] === $competence) {
					throw new DomainException('competence_closed');
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @return LibreFinanceCooperativeProductionOverride
	 */
	private static function override(array $row): array {
		return [
			'id' => (int)$row['id'],
			'entityKind' => (string)$row['entity_kind'] === 'event' ? 'event' : 'document',
			'entityKey' => (string)$row['entity_key'],
			'competence' => $row['competence'] === null ? null : (string)$row['competence'],
			'discountPercent' => $row['discount_percent'] === null ? null : (string)$row['discount_percent'],
			'treatment' => match ($row['treatment']) {
				'include_pending' => 'include_pending',
				'ignore' => 'ignore',
				default => null,
			},
			'customerContactId' => $row['customer_contact_id'] === null ? null : (int)$row['customer_contact_id'],
			'updatedBy' => (string)$row['updated_by'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}
}
