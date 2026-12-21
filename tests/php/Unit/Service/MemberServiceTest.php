<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The optional link of a member to a Nextcloud account: an existing
 * account, stored by its canonical id, at most one member per account in a
 * space, removable. Synthetic accounts and members only.
 */
final class MemberServiceTest extends DatabaseTestCase {
	private const SPACE = 7;

	protected function setUp(): void {
		$member = static fn (int $id, ?string $userId): array => ['id' => $id, 'space_id' => self::SPACE,
			'contact_id' => 500 + $id, 'tax_id' => '1234567890' . $id, 'user_id' => $userId,
			'created_by' => 'synthetic-manager', 'created_at' => 1767225600];
		$this->tables = [
			'lfcp_members' => [$member(1, null), $member(2, 'synth-taken'),
				['space_id' => self::SPACE + 1] + $member(3, 'synth-other-space')],
			'lfcp_member_versions' => [],
		];
	}

	private function service(): MemberService {
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): ?IUser {
			$canonical = ['Synth-User' => 'synth-user', 'synth-user' => 'synth-user', 'synth-taken' => 'synth-taken',
				'synth-other-space' => 'synth-other-space'][$uid] ?? null;
			if ($canonical === null) {
				return null;
			}
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($canonical);
			return $user;
		});
		return new MemberService($this->db(), $this->createStub(FinanceApi::class),
			$this->createStub(ITimeFactory::class), $users);
	}

	private function userOf(int $memberId): ?string {
		foreach ($this->tables['lfcp_members'] as $row) {
			if ($row['id'] === $memberId) {
				return $row['user_id'];
			}
		}
		throw new \LogicException('no member ' . $memberId);
	}

	public function testAMemberIsLinkedToAnExistingAccountByItsCanonicalId(): void {
		$detail = $this->service()->linkUser(self::SPACE, 1, 'Synth-User');
		self::assertSame('synth-user', $detail['member']['userId']);
		self::assertSame('synth-user', $this->userOf(1));
		// Linking again to the same account is not a conflict with itself.
		self::assertSame('synth-user', $this->service()->linkUser(self::SPACE, 1, 'synth-user')['member']['userId']);
		// An account linked in another space does not count here.
		self::assertSame('synth-other-space',
			$this->service()->linkUser(self::SPACE, 1, 'synth-other-space')['member']['userId']);
	}

	public function testTheLinkIsOptionalAndRemovable(): void {
		foreach ([null, '', '  '] as $none) {
			$this->tables['lfcp_members'][1]['user_id'] = 'synth-taken';
			self::assertNull($this->service()->linkUser(self::SPACE, 2, $none)['member']['userId']);
			self::assertNull($this->userOf(2));
		}
	}

	/** @return array<string, array{int, string, string}> */
	public static function refusals(): array {
		return [
			'unknown account' => [1, 'synth-nobody', 'user_not_found'],
			'account of another member' => [1, 'synth-taken', 'member_user_conflict'],
			'unknown member' => [99, 'synth-user', 'member_not_found'],
		];
	}

	#[DataProvider('refusals')]
	public function testRefusalsChangeNothing(int $memberId, string $userId, string $code): void {
		$before = $this->tables;
		try {
			$this->service()->linkUser(self::SPACE, $memberId, $userId);
			self::fail('expected ' . $code);
		} catch (DomainException $e) {
			self::assertSame($code, $e->getMessage());
		}
		self::assertSame($before, $this->tables);
		self::assertSame([], $this->writesTo('lfcp_members'));
	}
}
