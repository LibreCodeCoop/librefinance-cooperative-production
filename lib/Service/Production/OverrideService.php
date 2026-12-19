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
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Module-side overrides of core financial entries (lfcp_overrides), keyed by
 * core ids: a cash event (FinanceApi::cashEvents eventKey) or a document id.
 * They hold what the legacy kept in Akaunting custom fields and the core has
 * no field for: the financial competence (`transaction_of_month`), the fixed
 * administrative discount (`discount_percentage`), the production treatment
 * (`production_treatment`: include_pending | ignore; and `distinct`, which
 * only acknowledges a possible duplicate cash pairing) and the contract
 * customer of a standalone journal or a bill (`customer_reference`). Callers
 * pass the FinanceApi module gate first. Approved runs keep their own input
 * snapshot; saving or deleting an override of an entry an approved run read,
 * into or out of an approved revenue month, is refused (competence_closed),
 * except an override that only says `distinct` (it never changes counting).
 * Saves and deletes hold the workspace lock (RunRepository::SPACE_LOCK), as
 * approvals do.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionOverride from ResponseDefinitions
 */
final class OverrideService {
	public const KINDS = ['event', 'document'];
	public const TREATMENTS = ['include_pending', 'ignore', 'distinct'];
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
		$new = ['competence' => $competence, 'discountPercent' => $discountPercent, 'treatment' => $treatment,
			'customerContactId' => $customerContactId];
		$values = [
			'competence' => [$competence, $competence === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR],
			'discount_percent' => [$discountPercent, $discountPercent === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR],
			'treatment' => [$treatment, $treatment === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR],
			'customer_contact_id' => [$customerContactId, $customerContactId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT],
			'updated_by' => [$uid, IQueryBuilder::PARAM_STR],
			'updated_at' => [$this->time->getTime(), IQueryBuilder::PARAM_INT],
		];
		$this->db->beginTransaction();
		try {
			$this->runs->lock($spaceId, RunRepository::SPACE_LOCK);
			$old = $this->find($spaceId, $entityKind, $entityKey, null);
			$this->requireOpen($spaceId, $entityKind, $entityKey, $old, $new);
			if ($old !== null) {
				$update = $this->db->getQueryBuilder();
				$update->update(self::TABLE);
				foreach ($values as $column => [$value, $type]) {
					$update->set($column, $update->createNamedParameter($value, $type));
				}
				$update->where($update->expr()->eq('space_id', $update->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
					->andWhere($update->expr()->eq('id', $update->createNamedParameter($old['id'], IQueryBuilder::PARAM_INT)));
				$update->executeStatement();
			} else {
				$insert = $this->db->getQueryBuilder();
				$insert->insert(self::TABLE)
					->setValue('space_id', $insert->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT))
					->setValue('entity_kind', $insert->createNamedParameter($entityKind))
					->setValue('entity_key', $insert->createNamedParameter($entityKey));
				foreach ($values as $column => [$value, $type]) {
					$insert->setValue($column, $insert->createNamedParameter($value, $type));
				}
				$insert->executeStatement();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw RunRepository::concurrent($e);
		}
		return $this->find($spaceId, $entityKind, $entityKey, null) ?? throw new DomainException('override_not_found');
	}

	/** Delete an override; refused like a save (competence_closed) when it changes what an approved run read. */
	public function delete(int $spaceId, int $overrideId): void {
		$this->db->beginTransaction();
		try {
			$this->runs->lock($spaceId, RunRepository::SPACE_LOCK);
			$old = $this->find($spaceId, null, null, $overrideId) ?? throw new DomainException('override_not_found');
			$this->requireOpen($spaceId, $old['entityKind'], $old['entityKey'], $old, null);
			$q = $this->db->getQueryBuilder();
			$q->delete(self::TABLE)
				->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->eq('id', $q->createNamedParameter($overrideId, IQueryBuilder::PARAM_INT)));
			if ($q->executeStatement() === 0) {
				throw new DomainException('override_not_found');
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw RunRepository::concurrent($e);
		}
	}

	/** @return LibreFinanceCooperativeProductionOverride|null by entity, or by id */
	private function find(int $spaceId, ?string $entityKind, ?string $entityKey, ?int $id): ?array {
		foreach ($this->list($spaceId) as $o) {
			if ($id !== null ? $o['id'] === $id : ($o['entityKind'] === $entityKind && $o['entityKey'] === $entityKey)) {
				return $o;
			}
		}
		return null;
	}

	/**
	 * An override never changes what an approved run read. Refused with
	 * competence_closed when an approved run has a line of the entry, when
	 * the new competence is the revenue month of an approved run, or when the
	 * competence changes (set, changed or cleared) and the old effective
	 * month or the entry's natural month (booking date of an event, due date
	 * of a document) is one. For a document the effective month before and
	 * after (its competence, else its due month) is checked even when the
	 * competence does not change: a treatment such as include_pending on an
	 * unpaid document of an approved month would change what that month
	 * counts. Exempt: an override that only says `distinct`, before and after
	 * (it changes no counting).
	 *
	 * @param array<string, mixed>|null $old current override, null when none
	 * @param array<string, mixed>|null $new new values, null when deleting
	 */
	private function requireOpen(int $spaceId, string $entityKind, string $entityKey, ?array $old, ?array $new): void {
		if (self::onlyDistinct($old) && self::onlyDistinct($new)) {
			return;
		}
		if ($this->runs->inApprovedRun($spaceId, $entityKind, $entityKey)) {
			throw new DomainException('competence_closed');
		}
		$closed = [];
		foreach ($this->runs->runs($spaceId, null, RunRepository::APPROVED) as $run) {
			$closed[(string)$run['revenue_competence']] = true;
		}
		$before = $old['competence'] ?? null;
		$after = $new['competence'] ?? null;
		if ($after !== null && isset($closed[$after])) {
			throw new DomainException('competence_closed');
		}
		if ($closed === []) {
			return;
		}
		if ($entityKind === 'document') {
			// A changed competence also keeps the natural (due) month closed, as for events.
			$due = ($before === null || $after === null || $before !== $after) ? $this->documentMonth($spaceId, $entityKey) : null;
			foreach ([$before ?? $due, $after ?? $due, $before !== $after ? $due : null] as $month) {
				if ($month !== null && isset($closed[$month])) {
					throw new DomainException('competence_closed');
				}
			}
			return;
		}
		if ($before === $after) {
			return;
		}
		if (($before !== null && isset($closed[$before])) || $this->eventMonthIn($spaceId, $entityKey, $before, $after, $closed)) {
			throw new DomainException('competence_closed');
		}
	}

	/** @param array<string, mixed>|null $values */
	private static function onlyDistinct(?array $values): bool {
		return $values === null || (($values['competence'] ?? null) === null && ($values['discountPercent'] ?? null) === null
			&& ($values['customerContactId'] ?? null) === null && in_array($values['treatment'] ?? null, [null, 'distinct'], true));
	}

	/** The due month (YYYY-MM) of a document, null when the core does not return it. */
	private function documentMonth(int $spaceId, string $entityKey): ?string {
		foreach ($this->finance->documents($spaceId, Application::APP_ID, [(int)$entityKey])['documents'] ?? [] as $d) {
			if ((int)$d['id'] === (int)$entityKey) {
				return substr((string)$d['dueOn'], 0, 7);
			}
		}
		return null;
	}

	/**
	 * Whether the event's booking month is one of the approved months. Only
	 * the approved months within three months of the old and new competence
	 * are scanned, with one cashEvents read over that range (an override
	 * moves an entry by a few months; the booking month of an event is the
	 * month around which it is moved).
	 *
	 * @param array<string, true> $months
	 */
	private function eventMonthIn(int $spaceId, string $entityKey, ?string $before, ?string $after, array $months): bool {
		$bounds = array_values(array_filter([$before, $after], static fn (?string $m): bool => $m !== null));
		if ($bounds === []) {
			return false;
		}
		sort($bounds);
		$low = InputAssembler::shift($bounds[0], -3);
		$high = InputAssembler::shift($bounds[count($bounds) - 1], 3);
		$candidates = array_values(array_filter(array_keys($months),
			static fn (string $m): bool => $m >= $low && $m <= $high));
		if ($candidates === []) {
			return false;
		}
		if (!method_exists($this->finance, 'cashEvents')) {
			throw new DomainException('core_read_api_unavailable');
		}
		sort($candidates);
		$from = $candidates[0] . '-01';
		$through = (new \DateTimeImmutable($candidates[count($candidates) - 1] . '-01'))->format('Y-m-t');
		$cursor = null;
		do {
			$page = $this->finance->cashEvents($spaceId, Application::APP_ID, $from, $through, $cursor);
			foreach ($page['events'] as $event) {
				if ((string)$event['eventKey'] === $entityKey && isset($months[substr((string)$event['bookedOn'], 0, 7)])) {
					return true;
				}
			}
			$cursor = $page['nextCursor'] ?? null;
		} while ($cursor !== null);
		return false;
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
				'distinct' => 'distinct',
				default => null,
			},
			'customerContactId' => $row['customer_contact_id'] === null ? null : (int)$row['customer_contact_id'],
			'updatedBy' => (string)$row['updated_by'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}
}
