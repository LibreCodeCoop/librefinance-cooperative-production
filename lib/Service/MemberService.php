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
use OCA\LibreFinanceCooperativeProduction\Domain\Member\Competence;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\MemberHistory;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\MemberTerms;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\TaxId;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use Throwable;

/**
 * Cooperative members (lfcp_members) and the append-only history of their
 * terms (lfcp_member_versions). Callers pass the FinanceApi module gate first.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionMember from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionMemberVersion from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionMemberDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionMemberList from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionMemberCompetence from ResponseDefinitions
 */
final class MemberService {
	private const MEMBERS = 'lfcp_members';
	private const VERSIONS = 'lfcp_member_versions';

	public function __construct(
		private IDBConnection $db,
		private FinanceApi $finance,
		private ITimeFactory $time,
		private ?IUserManager $users = null,
	) {
	}

	/**
	 * Members with the version valid in a competence, or their latest version
	 * when no competence is given; then `active` refers to the current
	 * competence (the month of the server clock).
	 *
	 * @return LibreFinanceCooperativeProductionMemberList
	 */
	public function list(int $spaceId, ?string $competence): array {
		if ($competence !== null) {
			$competence = Competence::parse($competence);
		}
		$versions = [];
		foreach ($this->versionRows($spaceId, null) as $row) {
			$versions[(int)$row['member_id']][] = self::version($row);
		}
		$members = [];
		foreach ($this->memberRows($spaceId, null) as $row) {
			$history = $versions[(int)$row['id']] ?? [];
			$version = $competence === null
				? ($history === [] ? null : $history[count($history) - 1])
				: MemberHistory::validFor($history, $competence);
			$members[] = [
				'member' => self::member($row),
				'version' => $version,
				'active' => $version !== null && $this->active($version, $competence),
			];
		}
		return ['competence' => $competence, 'members' => $members];
	}

	/** @return LibreFinanceCooperativeProductionMemberDetail */
	public function get(int $spaceId, int $memberId): array {
		$member = $this->memberRow($spaceId, $memberId);
		return [
			'member' => self::member($member),
			'versions' => array_map(self::version(...), $this->versionRows($spaceId, $memberId)),
		];
	}

	/** @return LibreFinanceCooperativeProductionMemberCompetence */
	public function forCompetence(int $spaceId, int $memberId, string $competence): array {
		$competence = Competence::parse($competence);
		$member = $this->memberRow($spaceId, $memberId);
		$version = MemberHistory::validFor(
			array_map(self::version(...), $this->versionRows($spaceId, $memberId)), $competence);
		if ($version === null) {
			throw new DomainException('member_version_not_found');
		}
		return [
			'competence' => $competence,
			'member' => self::member($member),
			'version' => $version,
			'active' => $this->active($version, $competence),
		];
	}

	/**
	 * Register a member linked to an active LibreFinance contact, with its
	 * first version of terms and, optionally, its Nextcloud account.
	 *
	 * @return LibreFinanceCooperativeProductionMemberDetail
	 */
	public function create(int $spaceId, int $contactId, string $taxId, MemberTerms $terms, string $uid,
		?string $userId = null): array {
		$tax = TaxId::parse($taxId);
		$terms->requireFirstVersion();
		$userId = $this->account($userId);
		$this->finance->requireActiveContact($spaceId, Application::APP_ID, $contactId);
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			$q = $this->db->getQueryBuilder();
			$q->insert(self::MEMBERS)->values([
				'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
				'contact_id' => $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT),
				'tax_id' => $q->createNamedParameter($tax->digits),
				'user_id' => $q->createNamedParameter($userId, $userId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
				'created_by' => $q->createNamedParameter($uid),
				'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$memberId = $q->getLastInsertId();
			$this->insertVersion($spaceId, $memberId, $terms, $uid, $now);
			$this->db->commit();
		} catch (DbException $e) {
			$this->db->rollBack();
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new DomainException($userId !== null && $this->userTaken($spaceId, $userId, null)
					? 'member_user_conflict' : 'member_conflict', previous: $e);
			}
			throw $e;
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $this->get($spaceId, $memberId);
	}

	/**
	 * Append a version effective from a competence after every stored one.
	 *
	 * The member row is locked first (a same-value UPDATE, as the core does for
	 * categories) so concurrent appends to one member are serialized on every
	 * supported database; the versions are then re-read under that lock before
	 * the append-only rule is checked and the row inserted.
	 *
	 * @return LibreFinanceCooperativeProductionMemberVersion
	 */
	public function addVersion(int $spaceId, int $memberId, MemberTerms $terms, string $uid): array {
		$this->db->beginTransaction();
		try {
			$lock = $this->db->getQueryBuilder();
			$lock->update(self::MEMBERS)
				->set('space_id', $lock->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT))
				->where($lock->expr()->eq('space_id', $lock->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($lock->expr()->eq('id', $lock->createNamedParameter($memberId, IQueryBuilder::PARAM_INT)));
			// Matched rows (Nextcloud enables MYSQL_ATTR_FOUND_ROWS): 0 means no such member here.
			if ($lock->executeStatement() !== 1) {
				throw new DomainException('member_not_found');
			}
			// Locking read: on MySQL/MariaDB REPEATABLE READ a plain SELECT could reuse an older
			// snapshot; SQLite serializes writers on the database lock taken by the UPDATE.
			MemberHistory::requireAppendable(
				array_map(static fn (array $row): string => (string)$row['effective_from'],
					$this->versionRows($spaceId, $memberId, $this->lockingReads())),
				$terms->effectiveFrom);
			$id = $this->insertVersion($spaceId, $memberId, $terms, $uid, $this->time->getTime());
			$this->db->commit();
		} catch (DbException $e) {
			$this->db->rollBack();
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new DomainException('version_not_after_latest', previous: $e);
			}
			throw $e;
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		foreach ($this->versionRows($spaceId, $memberId) as $row) {
			if ((int)$row['id'] === $id) {
				return self::version($row);
			}
		}
		throw new DomainException('member_version_not_found');
	}

	/**
	 * Link a member to a Nextcloud account, or unlink it with null. The link
	 * is optional and never part of the calculation; an account belongs to at
	 * most one member of the workspace.
	 *
	 * @return LibreFinanceCooperativeProductionMemberDetail
	 */
	public function linkUser(int $spaceId, int $memberId, ?string $userId): array {
		$userId = $this->account($userId);
		$this->memberRow($spaceId, $memberId);
		if ($userId !== null && $this->userTaken($spaceId, $userId, $memberId)) {
			throw new DomainException('member_user_conflict');
		}
		try {
			$q = $this->db->getQueryBuilder();
			$q->update(self::MEMBERS)
				->set('user_id', $q->createNamedParameter($userId, $userId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
				->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->eq('id', $q->createNamedParameter($memberId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		} catch (DbException $e) {
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new DomainException('member_user_conflict', previous: $e);
			}
			throw $e;
		}
		return $this->get($spaceId, $memberId);
	}

	/** An existing Nextcloud account id, as stored by Nextcloud; null or empty means none. */
	private function account(?string $userId): ?string {
		if ($userId === null || trim($userId) === '') {
			return null;
		}
		$user = ($this->users ?? Server::get(IUserManager::class))->get($userId);
		if ($user === null) {
			throw new DomainException('user_not_found');
		}
		return $user->getUID();
	}

	/** Whether another member of the space is linked to the account. */
	private function userTaken(int $spaceId, string $userId, ?int $exceptMemberId): bool {
		$q = $this->db->getQueryBuilder();
		$q->select('id')->from(self::MEMBERS)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('user_id', $q->createNamedParameter($userId)));
		foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
			if ((int)$row['id'] !== $exceptMemberId) {
				return true;
			}
		}
		return false;
	}

	private function lockingReads(): bool {
		return $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE;
	}

	private function insertVersion(int $spaceId, int $memberId, MemberTerms $terms, string $uid, int $now): int {
		$q = $this->db->getQueryBuilder();
		$q->insert(self::VERSIONS)->values([
			'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
			'member_id' => $q->createNamedParameter($memberId, IQueryBuilder::PARAM_INT),
			'effective_from' => $q->createNamedParameter($terms->effectiveFrom),
			'dependents' => $q->createNamedParameter($terms->dependents, IQueryBuilder::PARAM_INT),
			'weight' => $q->createNamedParameter($terms->weight),
			'contracted_hours' => $q->createNamedParameter($terms->contractedHours, IQueryBuilder::PARAM_INT),
			'active_from' => $q->createNamedParameter($terms->activeFrom),
			'active_through' => $q->createNamedParameter($terms->activeThrough,
				$terms->activeThrough === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
			'capital_deduction_minor' => $q->createNamedParameter($terms->capitalDeductionMinor, IQueryBuilder::PARAM_INT),
			'created_by' => $q->createNamedParameter($uid),
			'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		return $q->getLastInsertId();
	}

	/** @return array<string, mixed> */
	private function memberRow(int $spaceId, int $memberId): array {
		$rows = $this->memberRows($spaceId, $memberId);
		if ($rows === []) {
			throw new DomainException('member_not_found');
		}
		return $rows[0];
	}

	/** @return list<array<string, mixed>> */
	private function memberRows(int $spaceId, ?int $memberId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::MEMBERS)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		if ($memberId !== null) {
			$q->andWhere($q->expr()->eq('id', $q->createNamedParameter($memberId, IQueryBuilder::PARAM_INT)));
		}
		return $q->executeQuery()->fetchAllAssociative();
	}

	/** @return list<array<string, mixed>> Ordered by member, then competence */
	private function versionRows(int $spaceId, ?int $memberId, bool $forUpdate = false): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::VERSIONS)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->orderBy('member_id', 'ASC')
			->addOrderBy('effective_from', 'ASC');
		if ($memberId !== null) {
			$q->andWhere($q->expr()->eq('member_id', $q->createNamedParameter($memberId, IQueryBuilder::PARAM_INT)));
		}
		if ($forUpdate) {
			$q->forUpdate();
		}
		return $q->executeQuery()->fetchAllAssociative();
	}

	/**
	 * Whether the membership period of a version covers the competence, or the
	 * current competence (month of the injectable clock) when none is given.
	 *
	 * @param LibreFinanceCooperativeProductionMemberVersion $version
	 */
	private function active(array $version, ?string $competence): bool {
		return MemberHistory::covers($version['activeFrom'], $version['activeThrough'],
			$competence ?? Competence::of($this->time->getDateTime()));
	}

	/**
	 * @param array<string, mixed> $row
	 * @return LibreFinanceCooperativeProductionMember
	 */
	private static function member(array $row): array {
		$taxId = (string)$row['tax_id'];
		return [
			'id' => (int)$row['id'],
			'contactId' => (int)$row['contact_id'],
			'taxId' => $taxId,
			'taxIdKind' => strlen($taxId) === 11 ? 'cpf' : 'cnpj',
			'userId' => ($row['user_id'] ?? null) === null ? null : (string)$row['user_id'],
			'createdBy' => (string)$row['created_by'],
			'createdAt' => (int)$row['created_at'],
		];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return LibreFinanceCooperativeProductionMemberVersion
	 */
	private static function version(array $row): array {
		return [
			'id' => (int)$row['id'],
			'memberId' => (int)$row['member_id'],
			'effectiveFrom' => (string)$row['effective_from'],
			'dependents' => (int)$row['dependents'],
			'weight' => (string)$row['weight'],
			'contractedHours' => (int)$row['contracted_hours'],
			'activeFrom' => (string)$row['active_from'],
			'activeThrough' => $row['active_through'] === null ? null : (string)$row['active_through'],
			'capitalDeductionMinor' => (int)$row['capital_deduction_minor'],
			'createdBy' => (string)$row['created_by'],
			'createdAt' => (int)$row['created_at'],
		];
	}
}
