<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Application;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\KimaiTimesheetMapper;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Security\ICredentialsManager;

/**
 * Kimai connection of a workspace (lfcp_kimai) and the link of each member to
 * a Kimai user (lfcp_member_links). The API token is kept only in the
 * Nextcloud credentials manager (encrypted with the instance secret), under a
 * system-wide identifier per workspace; it is never returned, only whether
 * one is set. Callers pass the FinanceApi module gate first.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionKimaiSettings from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionKimaiLink from ResponseDefinitions
 */
final class KimaiSettingsService {
	private const TABLE = 'lfcp_kimai';
	private const LINKS = 'lfcp_member_links';
	private const SOURCE = 'kimai';

	public function __construct(
		private IDBConnection $db,
		private ICredentialsManager $credentials,
		private ITimeFactory $time,
	) {
	}

	/** @return LibreFinanceCooperativeProductionKimaiSettings */
	public function get(int $spaceId): array {
		$row = $this->row($spaceId);
		return [
			'configured' => $row !== null,
			'baseUrl' => $row === null ? null : (string)$row['base_url'],
			'userField' => $row === null ? 'id' : self::userField((string)$row['user_field']),
			'tokenSet' => $this->token($spaceId) !== null,
			'updatedBy' => $row === null ? null : (string)$row['updated_by'],
			'updatedAt' => $row === null ? null : (int)$row['updated_at'],
		];
	}

	/**
	 * Save the connection. A null token keeps the stored one, an empty token
	 * removes it. A stored token is never reused for another address: when
	 * the base URL changes while a token is stored, the same request must send
	 * a new token (or an empty one to remove it), else kimai_token_required.
	 *
	 * @return LibreFinanceCooperativeProductionKimaiSettings
	 * @throws DomainException invalid_base_url, invalid_user_field, invalid_token, kimai_token_required, concurrent_change
	 */
	public function save(int $spaceId, string $baseUrl, string $userField,
		#[\SensitiveParameter] ?string $token, string $uid): array {
		$baseUrl = self::baseUrl($baseUrl);
		if (!in_array($userField, KimaiTimesheetMapper::USER_FIELDS, true)) {
			throw new DomainException('invalid_user_field');
		}
		if ($token !== null && $token !== '' && (strlen($token) > 1024 || !preg_match('/^[\x21-\x7E]+$/D', $token))) {
			throw new DomainException('invalid_token');
		}
		$row = $this->row($spaceId);
		if (self::tokenRequired($row === null ? null : (string)$row['base_url'], $this->token($spaceId) !== null,
			$baseUrl, $token)) {
			throw new DomainException('kimai_token_required');
		}
		$values = [
			'base_url' => [$baseUrl, IQueryBuilder::PARAM_STR],
			'user_field' => [$userField, IQueryBuilder::PARAM_STR],
			'updated_by' => [$uid, IQueryBuilder::PARAM_STR],
			'updated_at' => [$this->time->getTime(), IQueryBuilder::PARAM_INT],
		];
		$update = $this->db->getQueryBuilder();
		$update->update(self::TABLE);
		foreach ($values as $column => [$value, $type]) {
			$update->set($column, $update->createNamedParameter($value, $type));
		}
		$update->where($update->expr()->eq('space_id', $update->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		if ($update->executeStatement() === 0) {
			$insert = $this->db->getQueryBuilder();
			$insert->insert(self::TABLE)
				->setValue('space_id', $insert->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT));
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
		if ($token === '') {
			$this->credentials->delete('', self::credentialId($spaceId));
		} elseif ($token !== null) {
			$this->credentials->store('', self::credentialId($spaceId), $token);
		}
		return $this->get($spaceId);
	}

	/**
	 * Base URL, user field and token for a fetch.
	 *
	 * @return array{baseUrl: string, userField: 'id'|'username'|'accountNumber', token: string}
	 * @throws DomainException kimai_not_configured
	 */
	public function connection(int $spaceId): array {
		$row = $this->row($spaceId);
		$token = $this->token($spaceId);
		if ($row === null || $token === null) {
			throw new DomainException('kimai_not_configured');
		}
		return ['baseUrl' => (string)$row['base_url'], 'userField' => self::userField((string)$row['user_field']),
			'token' => $token];
	}

	/** @return list<LibreFinanceCooperativeProductionKimaiLink> */
	public function links(int $spaceId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('member_id', 'external_id', 'updated_by', 'updated_at')->from(self::LINKS)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('source', $q->createNamedParameter(self::SOURCE)))
			->orderBy('member_id', 'ASC');
		return array_map(static fn (array $r): array => [
			'memberId' => (int)$r['member_id'],
			'kimaiUser' => (string)$r['external_id'],
			'updatedBy' => (string)$r['updated_by'],
			'updatedAt' => (int)$r['updated_at'],
		], $q->executeQuery()->fetchAllAssociative());
	}

	/** @return array<string, int> Kimai user value → member ID */
	public function memberByKimaiUser(int $spaceId): array {
		$map = [];
		foreach ($this->links($spaceId) as $link) {
			$map[$link['kimaiUser']] = $link['memberId'];
		}
		return $map;
	}

	/**
	 * Link a member (already checked to belong to the workspace) to the value
	 * of the configured Kimai user field, or unlink it with null.
	 *
	 * @return array{memberId: int, kimaiUser: ?string}
	 */
	public function link(int $spaceId, int $memberId, ?string $kimaiUser, string $uid): array {
		$delete = $this->db->getQueryBuilder();
		$delete->delete(self::LINKS)
			->where($delete->expr()->eq('space_id', $delete->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($delete->expr()->eq('source', $delete->createNamedParameter(self::SOURCE)))
			->andWhere($delete->expr()->eq('member_id', $delete->createNamedParameter($memberId, IQueryBuilder::PARAM_INT)));
		if ($kimaiUser === null) {
			$delete->executeStatement();
			return ['memberId' => $memberId, 'kimaiUser' => null];
		}
		$kimaiUser = trim($kimaiUser);
		if ($kimaiUser === '' || mb_strlen($kimaiUser) > 190 || preg_match('/[\x00-\x1F\x7F]/', $kimaiUser)) {
			throw new DomainException('invalid_kimai_user');
		}
		$this->db->beginTransaction();
		try {
			$delete->executeStatement();
			$q = $this->db->getQueryBuilder();
			$q->insert(self::LINKS)->values([
				'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
				'source' => $q->createNamedParameter(self::SOURCE),
				'member_id' => $q->createNamedParameter($memberId, IQueryBuilder::PARAM_INT),
				'external_id' => $q->createNamedParameter($kimaiUser),
				'updated_by' => $q->createNamedParameter($uid),
				'updated_at' => $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$this->db->commit();
		} catch (DbException $e) {
			$this->db->rollBack();
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new DomainException('kimai_user_conflict', previous: $e);
			}
			throw $e;
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return ['memberId' => $memberId, 'kimaiUser' => $kimaiUser];
	}

	/**
	 * HTTPS origin with an optional path prefix, no credentials, query or
	 * fragment; a trailing `/api` is dropped since paths are added per call.
	 */
	public static function baseUrl(string $value): string {
		$value = rtrim(trim($value), '/');
		$parts = parse_url($value);
		if ($value === '' || strlen($value) > 255 || $parts === false || ($parts['scheme'] ?? '') !== 'https'
			|| ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])
			|| isset($parts['query']) || isset($parts['fragment']) || preg_match('/[\s\x00-\x1F]/', $value)) {
			throw new DomainException('invalid_base_url');
		}
		return preg_replace('~/api$~D', '', $value) ?? $value;
	}

	/**
	 * Whether a save must carry a token: a token is stored, the request keeps
	 * it (null) and the normalized base URL differs from the stored one. The
	 * stored token was issued for the stored host; sending it to another one
	 * would leak it.
	 *
	 * @param ?string $storedBaseUrl normalized base URL saved before, null when not configured
	 * @param string $baseUrl normalized base URL of the request
	 */
	public static function tokenRequired(?string $storedBaseUrl, bool $tokenStored, string $baseUrl,
		#[\SensitiveParameter] ?string $token): bool {
		return $token === null && $tokenStored && $storedBaseUrl !== null && $storedBaseUrl !== $baseUrl;
	}

	/** @return 'id'|'username'|'accountNumber' */
	private static function userField(string $value): string {
		return match ($value) {
			'username' => 'username',
			'accountNumber' => 'accountNumber',
			default => 'id',
		};
	}

	private function token(int $spaceId): ?string {
		$token = $this->credentials->retrieve('', self::credentialId($spaceId));
		return is_string($token) && $token !== '' ? $token : null;
	}

	private static function credentialId(int $spaceId): string {
		return Application::APP_ID . '/kimai/' . $spaceId;
	}

	/** @return array<string, mixed>|null */
	private function row(int $spaceId): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::TABLE)
			->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
		$row = $q->executeQuery()->fetchAssociative();
		return $row === false ? null : $row;
	}
}
