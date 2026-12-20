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
use OCA\LibreFinanceCooperativeProduction\Domain\Production\InputClassifier;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\LegacyFields;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\RevenueDistributionModel;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Module-side overrides of core financial entries (lfcp_overrides), keyed by
 * core ids: a cash event (FinanceApi::cashEvents eventKey) or a document id:
 * the financial competence (`transaction_of_month`), the fixed
 * administrative discount (`discount_percentage`), the production treatment
 * (`production_treatment`: include_pending | ignore; and `distinct`, which
 * only acknowledges a possible duplicate cash pairing) and the contract
 * customer of a standalone journal or a bill. They take precedence over the
 * same adjustments an import keeps in core custom fields (LegacyFields). Callers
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
	 * after (its competence, else its custom field competence, else its due
	 * month) is checked even when the competence does not change: a treatment
	 * such as include_pending on an unpaid document of an approved month
	 * would change what that month counts. A cleared competence moves the
	 * entry, and a document's payments without a competence of their own, to
	 * the month the classifier then counts them in (InputClassifier::
	 * eventMonthOf, documentMonthOf over the core custom fields, LegacyFields):
	 * the document's custom field competence, else its due month; a
	 * payment's journal custom field competence, else its document's
	 * competence (explicit, else custom field), else its booking month. Each
	 * month an entry is moved to or from is checked: an approved run never
	 * had a line for money that a cleared competence moves into its month.
	 * Exempt: an override that only says `distinct`, before and after (it
	 * changes no counting).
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
		$key = $entityKind . ':' . $entityKey;
		$explicit = $this->forClassifier($spaceId);
		$explicitAfter = $explicit;
		unset($explicitAfter[$key]);
		if ($new !== null) {
			$explicitAfter[$key] = ['competence' => $new['competence'] ?? null, 'discountPercent' => $new['discountPercent'] ?? null,
				'treatment' => $new['treatment'] ?? null, 'customerContactId' => $new['customerContactId'] ?? null];
		}
		if ($entityKind === 'document') {
			$this->requireOpenDocument($spaceId, $entityKey, $before, $after, $explicit, $explicitAfter, $closed);
			return;
		}
		if ($before === $after) {
			return;
		}
		if ($before !== null && isset($closed[$before])) {
			throw new DomainException('competence_closed');
		}
		$this->requireOpenEvent($spaceId, $entityKey, $before, $after, $explicitAfter, $closed);
	}

	/**
	 * @param array<string, array<string, mixed>> $explicit explicit overrides now
	 * @param array<string, array<string, mixed>> $explicitAfter explicit overrides after the change
	 * @param array<string, true> $closed approved revenue months
	 */
	private function requireOpenDocument(int $spaceId, string $entityKey, ?string $before, ?string $after,
		array $explicit, array $explicitAfter, array $closed): void {
		if ($before !== null && $before === $after) {
			// Unchanged competence: the effective month is $after, already checked.
			return;
		}
		$document = $this->document($spaceId, $entityKey);
		if ($document === null) {
			if ($before !== null && isset($closed[$before])) {
				throw new DomainException('competence_closed');
			}
			return;
		}
		$id = 'document:' . (int)$entityKey;
		$due = substr((string)$document['dueOn'], 0, 7);
		$values = $this->customFields($spaceId, [(string)$document['kind'] => [(int)$entityKey]]);
		$payments = [];
		if ($before !== $after && $after === null) {
			// Cleared: the payments without a competence of their own leave $before for the document's
			// custom field competence or their booking months. Also read in every approved month: an
			// explicit competence can be far from a payment's booking month, which clearing it moves into.
			$bounds = [$before, $due, self::months($explicitAfter, [$document], [], $values)[$id]];
			$payments = $this->cashEventsAroundAndClosed($spaceId, $bounds, $closed,
				static fn (array $e): bool => $e['documentId'] !== null && (int)$e['documentId'] === (int)$entityKey);
			$journals = array_values(array_filter(array_map(
				static fn (array $e): ?int => $e['journalId'] === null ? null : (int)$e['journalId'], $payments)));
			$values += $this->customFields($spaceId, ['journal' => $journals]);
		}
		$monthsBefore = self::months($explicit, [$document], $payments, $values);
		$monthsAfter = self::months($explicitAfter, [$document], $payments, $values);
		// A changed competence also keeps the natural (due) month closed, as for events.
		$check = [$before ?? $due, $after ?? $due, $before !== $after ? $due : null, $monthsBefore[$id], $monthsAfter[$id]];
		foreach ($payments as $payment) {
			$eventKey = 'event:' . (string)$payment['eventKey'];
			if ($monthsBefore[$eventKey] !== $monthsAfter[$eventKey]) {
				array_push($check, $monthsBefore[$eventKey], $monthsAfter[$eventKey]);
			}
		}
		foreach ($check as $month) {
			if ($month !== null && isset($closed[$month])) {
				throw new DomainException('competence_closed');
			}
		}
	}

	/**
	 * Whether the event's booking month is one of the approved months, and,
	 * when its competence is cleared, the month it then counts in. Only the
	 * approved months within three months of the old and new competence are
	 * scanned for the booking month, with one cashEvents read over that range
	 * (an override moves an entry by a few months; the booking month of an
	 * event is the month around which it is moved). A cleared competence
	 * moves the event back to its booking month (or its journal's or
	 * document's competence) however far the old competence was: it reads
	 * three months around the old competence and every approved month.
	 *
	 * @param array<string, array<string, mixed>> $explicitAfter explicit overrides after the change
	 * @param array<string, true> $closed approved revenue months
	 */
	private function requireOpenEvent(int $spaceId, string $entityKey, ?string $before, ?string $after,
		array $explicitAfter, array $closed): void {
		$bounds = array_values(array_filter([$before, $after], static fn (?string $m): bool => $m !== null));
		if ($bounds === []) {
			return;
		}
		sort($bounds);
		$low = InputAssembler::shift($bounds[0], -3);
		$high = InputAssembler::shift($bounds[count($bounds) - 1], 3);
		$candidates = array_values(array_filter(array_keys($closed),
			static fn (string $m): bool => $m >= $low && $m <= $high));
		$cleared = $after === null;
		if ($candidates === [] && !$cleared) {
			return;
		}
		sort($candidates);
		$keep = static fn (array $e): bool => (string)$e['eventKey'] === $entityKey;
		$events = $cleared
			? $this->cashEventsAroundAndClosed($spaceId, $bounds, $closed, $keep)
			: $this->cashEventsAround($spaceId, [$candidates[0], $candidates[count($candidates) - 1]], $keep, 0);
		foreach ($events as $event) {
			if (isset($closed[substr((string)$event['bookedOn'], 0, 7)])) {
				throw new DomainException('competence_closed');
			}
		}
		if (!$cleared || $events === []) {
			return;
		}
		$event = $events[0];
		$documents = $event['documentId'] === null ? [] : array_values(array_filter(
			$this->finance->documents($spaceId, Application::APP_ID, [(int)$event['documentId']])['documents'] ?? [],
			static fn (array $d): bool => (int)$d['id'] === (int)$event['documentId']));
		$ids = ['journal' => $event['journalId'] === null ? [] : [(int)$event['journalId']]];
		foreach ($documents as $document) {
			$ids[(string)$document['kind']] = [(int)$document['id']];
		}
		$month = self::months($explicitAfter, $documents, [$event], $this->customFields($spaceId, $ids))['event:' . $entityKey];
		if (isset($closed[$month])) {
			throw new DomainException('competence_closed');
		}
	}

	/** @param array<string, mixed>|null $values */
	private static function onlyDistinct(?array $values): bool {
		return $values === null || (($values['competence'] ?? null) === null && ($values['discountPercent'] ?? null) === null
			&& ($values['customerContactId'] ?? null) === null && in_array($values['treatment'] ?? null, [null, 'distinct'], true));
	}

	/** @return array<string, mixed>|null the document, null when the core does not return it */
	private function document(int $spaceId, string $entityKey): ?array {
		foreach ($this->finance->documents($spaceId, Application::APP_ID, [(int)$entityKey])['documents'] ?? [] as $d) {
			if ((int)$d['id'] === (int)$entityKey) {
				return $d;
			}
		}
		return null;
	}

	/**
	 * Core custom field values (LegacyFields::KEYS) of the given entities;
	 * none when the core has no read API.
	 *
	 * @param array<string, list<int>> $ids entity kind → ids
	 * @return array<string, array<int, array<string, mixed>>> kind → id → field values
	 */
	private function customFields(int $spaceId, array $ids): array {
		if (!method_exists($this->finance, 'customFieldValues')) {
			return [];
		}
		$out = [];
		foreach ($ids as $kind => $list) {
			$list = array_values(array_unique($list));
			if ($list === [] || !in_array($kind, LegacyFields::ENTITY_KINDS, true)) {
				continue;
			}
			sort($list);
			$out[$kind] = $this->finance->customFieldValues($spaceId, Application::APP_ID, $kind, $list, LegacyFields::KEYS);
		}
		return $out;
	}

	/**
	 * Cash events booked from $margin months before the earliest through
	 * $margin months after the latest of $months, with one cashEvents read,
	 * that $keep accepts.
	 *
	 * @param list<?string> $months YYYY-MM, nulls ignored
	 * @param callable(array<string, mixed>): bool $keep
	 * @return list<array<string, mixed>>
	 */
	private function cashEventsAround(int $spaceId, array $months, callable $keep, int $margin = 3): array {
		$months = array_values(array_filter($months, static fn (?string $m): bool => $m !== null));
		if ($months === []) {
			return [];
		}
		if (!method_exists($this->finance, 'cashEvents')) {
			throw new DomainException('core_read_api_unavailable');
		}
		sort($months);
		$from = InputAssembler::shift($months[0], -$margin) . '-01';
		$through = (new \DateTimeImmutable(InputAssembler::shift($months[count($months) - 1], $margin) . '-01'))->format('Y-m-t');
		$out = [];
		$cursor = null;
		do {
			$page = $this->finance->cashEvents($spaceId, Application::APP_ID, $from, $through, $cursor);
			foreach ($page['events'] as $event) {
				if ($keep($event)) {
					$out[] = $event;
				}
			}
			$cursor = $page['nextCursor'] ?? null;
		} while ($cursor !== null);
		return $out;
	}

	/**
	 * Cash events $keep accepts booked within three months of $months
	 * (cashEventsAround) or in an approved month: one more cashEvents read,
	 * without margin, for each run of consecutive approved months that is
	 * not inside the first range.
	 *
	 * @param list<?string> $months YYYY-MM, nulls ignored
	 * @param array<string, true> $closed approved revenue months
	 * @param callable(array<string, mixed>): bool $keep
	 * @return list<array<string, mixed>> one per event key
	 */
	private function cashEventsAroundAndClosed(int $spaceId, array $months, array $closed, callable $keep): array {
		$months = array_values(array_filter($months, static fn (?string $m): bool => $m !== null));
		if ($months === []) {
			return [];
		}
		sort($months);
		$low = InputAssembler::shift($months[0], -3);
		$high = InputAssembler::shift($months[count($months) - 1], 3);
		$events = $this->cashEventsAround($spaceId, $months, $keep);
		$approved = array_map('strval', array_keys($closed));
		sort($approved);
		$ranges = [];
		foreach ($approved as $month) {
			$last = count($ranges) - 1;
			if ($last >= 0 && InputAssembler::shift($ranges[$last][1], 1) === $month) {
				$ranges[$last][1] = $month;
			} else {
				$ranges[] = [$month, $month];
			}
		}
		foreach ($ranges as [$first, $through]) {
			if ($first >= $low && $through <= $high) {
				continue;
			}
			array_push($events, ...$this->cashEventsAround($spaceId, [$first, $through], $keep, 0));
		}
		$unique = [];
		foreach ($events as $event) {
			$unique[(string)$event['eventKey']] ??= $event;
		}
		return array_values($unique);
	}

	/**
	 * The months the documents and cash events count in under the explicit
	 * overrides: the classifier's precedence (InputClassifier::eventMonthOf,
	 * documentMonthOf) over the core custom field defaults, merged as
	 * InputAssembler merges them (LegacyFields::merge; a document's fields
	 * inherited by its payments unless its explicit override sets them).
	 *
	 * @param array<string, array<string, mixed>> $explicit explicit overrides, keyed as forClassifier
	 * @param list<array<string, mixed>> $documents
	 * @param list<array<string, mixed>> $events
	 * @param array<string, array<int, array<string, mixed>>> $values kind → id → custom field values
	 * @return array<string, string> 'document:<id>' or 'event:<eventKey>' → month
	 */
	private static function months(array $explicit, array $documents, array $events, array $values): array {
		$defaults = [];
		foreach ($documents as $document) {
			$entity = (string)$document['kind'] . ':' . (int)$document['id'];
			if (isset($values[(string)$document['kind']][(int)$document['id']])) {
				$defaults['document:' . (int)$document['id']] = ['entity' => $entity]
					+ LegacyFields::defaults($entity, $values[(string)$document['kind']][(int)$document['id']]);
			}
		}
		$inherited = [];
		foreach ($events as $event) {
			$key = 'event:' . (string)$event['eventKey'];
			if ($event['journalId'] !== null && isset($values['journal'][(int)$event['journalId']])) {
				$entity = 'journal:' . (int)$event['journalId'];
				$defaults[$key] = ['entity' => $entity] + LegacyFields::defaults($entity, $values['journal'][(int)$event['journalId']]);
			}
			$document = $event['documentId'] === null ? null : 'document:' . (int)$event['documentId'];
			if ($document !== null && isset($defaults[$document])) {
				$inherited[$key] = RevenueDistributionModel::withoutExplicit($defaults[$document], $explicit[$document] ?? null);
			}
		}
		$merged = LegacyFields::merge($explicit, $defaults, [], $inherited);
		$out = [];
		foreach ($documents as $document) {
			$out['document:' . (int)$document['id']] = InputClassifier::documentMonthOf($document,
				$merged['document:' . (int)$document['id']] ?? null);
		}
		foreach ($events as $event) {
			$out['event:' . (string)$event['eventKey']] = InputClassifier::eventMonthOf($event, $merged);
		}
		return $out;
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
