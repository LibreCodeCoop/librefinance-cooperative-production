<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Listener;

use DomainException;
use OCA\LibreFinance\PublicAPI\ContactsMergedEvent;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IDBConnection;

/**
 * When LibreFinance merges duplicate contacts, this app's records of the merged
 * contacts move to the kept one, in the core's transaction. Two members, or two
 * hour records of one competence, that would become one are refused: the whole
 * merge is rolled back and the person decides which record stays.
 *
 * @template-implements IEventListener<Event>
 */
final class ContactsMergedListener implements IEventListener {
	/** Tables of this app that keep a LibreFinance contact id: table => column. */
	public const REFERENCES = [
		'lfcp_contracted_hours' => 'contact_id',
		'lfcp_customer_map' => 'contact_id',
		'lfcp_members' => 'contact_id',
		'lfcp_overrides' => 'customer_contact_id',
		'lfcp_production_entries' => 'contact_id',
		'lfcp_run_lines' => 'contact_id',
		'lfcp_sector_contacts' => 'contact_id',
		'lfcp_settings' => 'pub_inss_contact_id',
		'lfcp_work_hours' => 'contact_id',
	];
	/** Columns beside REFERENCES in the same tables. */
	public const MORE_REFERENCES = [['lfcp_settings', 'pub_irpf_contact_id']];

	public function __construct(private IDBConnection $db) {}

	public function handle(Event $event): void {
		if (!$event instanceof ContactsMergedEvent) {
			return;
		}
		$merged = array_values(array_map('intval', $event->mergedContactIds));
		if ($merged === []) {
			return;
		}
		$this->refuseTwoMembers($event->spaceId, $event->keptContactId, $merged);
		$columns = [...array_map(null, array_keys(self::REFERENCES), array_values(self::REFERENCES)), ...self::MORE_REFERENCES];
		foreach ($columns as [$table, $column]) {
			$q = $this->db->getQueryBuilder();
			$q->update($table)->set($column, $q->createNamedParameter($event->keptContactId, IQueryBuilder::PARAM_INT))
				->where($q->expr()->eq('space_id', $q->createNamedParameter($event->spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->in($column, $q->createNamedParameter($merged, IQueryBuilder::PARAM_INT_ARRAY)));
			try {
				$q->executeStatement();
			} catch (DbException $e) {
				if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw new DomainException('contact_merge_production_conflict', previous: $e);
				}
				throw $e;
			}
		}
		$this->moveInternalContacts($event->spaceId, $event->keptContactId, $merged);
	}

	/**
	 * Internal contacts (the cooperative's own) after a merge: each merged id becomes the kept one, once.
	 *
	 * @param list<int> $ids
	 * @param list<int> $merged
	 * @return list<int>
	 */
	public static function mergedInternalContacts(array $ids, int $kept, array $merged): array {
		$out = [];
		foreach ($ids as $id) {
			$id = in_array((int)$id, $merged, true) ? $kept : (int)$id;
			$out[$id] = $id;
		}
		return array_values($out);
	}

	/** @param list<int> $merged */
	private function refuseTwoMembers(int $spaceId, int $kept, array $merged): void {
		$q = $this->db->getQueryBuilder();
		$q->select('contact_id')->from('lfcp_members')
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->in('contact_id', $q->createNamedParameter([$kept, ...$merged], IQueryBuilder::PARAM_INT_ARRAY)));
		if (count($q->executeQuery()->fetchAllAssociative()) > 1) {
			throw new DomainException('contact_merge_member_conflict');
		}
	}

	/** @param list<int> $merged */
	private function moveInternalContacts(int $spaceId, int $kept, array $merged): void {
		$q = $this->db->getQueryBuilder();
		$q->select('internal_contact_ids')->from('lfcp_settings')
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		$row = $q->executeQuery()->fetchAssociative();
		if ($row === false) {
			return;
		}
		$ids = json_decode((string)$row['internal_contact_ids'], true, 4, JSON_THROW_ON_ERROR);
		$ids = is_array($ids) ? array_values($ids) : [];
		$moved = self::mergedInternalContacts($ids, $kept, $merged);
		if ($moved === array_map('intval', $ids)) {
			return;
		}
		$u = $this->db->getQueryBuilder();
		$u->update('lfcp_settings')
			->set('internal_contact_ids', $u->createNamedParameter(json_encode($moved, JSON_THROW_ON_ERROR)))
			->where($u->expr()->eq('space_id', $u->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		$u->executeStatement();
	}
}
