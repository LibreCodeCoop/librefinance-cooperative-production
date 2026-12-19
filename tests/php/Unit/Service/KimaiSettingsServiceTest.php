<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Service\Kimai\KimaiClient;
use OCA\LibreFinanceCooperativeProduction\Service\KimaiSettingsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\ICredentialsManager;
use ReflectionMethod;
use SensitiveParameter;

/** Kimai connection storage against an in-memory database; synthetic URLs and tokens only. */
final class KimaiSettingsServiceTest extends DatabaseTestCase {
	private const SPACE = 7;
	private const BASE = 'https://kimai.example.invalid';
	private const TOKEN = 'synthetic-token-old';

	/** @var array<string, string> credential identifier → stored token */
	private array $credentials = [];

	private function service(): KimaiSettingsService {
		$credentials = $this->createStub(ICredentialsManager::class);
		$credentials->method('retrieve')->willReturnCallback(fn (string $uid, string $id): ?string => $this->credentials[$id] ?? null);
		$credentials->method('store')->willReturnCallback(function (string $uid, string $id, mixed $token): void {
			$this->credentials[$id] = $token;
		});
		$credentials->method('delete')->willReturnCallback(function (string $uid, string $id): int {
			$had = isset($this->credentials[$id]);
			unset($this->credentials[$id]);
			return $had ? 1 : 0;
		});
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1767225600);
		return new KimaiSettingsService($this->db(), $credentials, $time);
	}

	private function configured(): KimaiSettingsService {
		$service = $this->service();
		$service->save(self::SPACE, self::BASE, 'id', self::TOKEN, 'synthetic-manager');
		$this->writes = [];
		return $service;
	}

	private function storedToken(): ?string {
		return $this->credentials['librefinance_coop_production/kimai/' . self::SPACE] ?? null;
	}

	public function testChangingTheBaseUrlWithoutATokenIsRefusedAndChangesNothing(): void {
		$service = $this->configured();
		foreach (['https://attacker.example.invalid', 'https://kimai.example.invalid/other', 'https://kimai.example.invalid:8443'] as $url) {
			try {
				$service->save(self::SPACE, $url, 'username', null, 'synthetic-manager');
				self::fail('expected kimai_token_required for ' . $url);
			} catch (DomainException $e) {
				self::assertSame('kimai_token_required', $e->getMessage());
			}
		}
		self::assertSame([], $this->writes);
		self::assertSame(self::TOKEN, $this->storedToken());
		$settings = $service->get(self::SPACE);
		self::assertSame(self::BASE, $settings['baseUrl']);
		self::assertSame('id', $settings['userField']);
		self::assertSame(self::BASE, $service->connection(self::SPACE)['baseUrl']);
	}

	public function testSameNormalizedBaseUrlKeepsTheStoredToken(): void {
		$service = $this->configured();
		$settings = $service->save(self::SPACE, ' ' . self::BASE . '/api/ ', 'username', null, 'synthetic-manager');
		self::assertTrue($settings['tokenSet']);
		self::assertSame('username', $settings['userField']);
		self::assertSame(['baseUrl' => self::BASE, 'userField' => 'username', 'token' => self::TOKEN],
			$service->connection(self::SPACE));
	}

	public function testNewBaseUrlWithNewTokenReplacesBoth(): void {
		$service = $this->configured();
		$service->save(self::SPACE, 'https://kimai2.example.invalid', 'id', 'synthetic-token-new', 'synthetic-manager');
		self::assertSame(['baseUrl' => 'https://kimai2.example.invalid', 'userField' => 'id', 'token' => 'synthetic-token-new'],
			$service->connection(self::SPACE));
	}

	public function testNewBaseUrlWithEmptyTokenRemovesIt(): void {
		$service = $this->configured();
		$settings = $service->save(self::SPACE, 'https://kimai2.example.invalid', 'id', '', 'synthetic-manager');
		self::assertFalse($settings['tokenSet']);
		self::assertSame('https://kimai2.example.invalid', $settings['baseUrl']);
		self::assertNull($this->storedToken());
		// Without a stored token there is nothing to leak: the address may change again without one.
		$settings = $service->save(self::SPACE, 'https://kimai3.example.invalid', 'id', null, 'synthetic-manager');
		self::assertSame('https://kimai3.example.invalid', $settings['baseUrl']);
		self::assertFalse($settings['tokenSet']);
	}

	public function testFirstSaveWithoutTokenIsAllowed(): void {
		$settings = $this->service()->save(self::SPACE, self::BASE, 'id', null, 'synthetic-manager');
		self::assertTrue($settings['configured']);
		self::assertFalse($settings['tokenSet']);
	}

	public function testTokenRequiredRule(): void {
		self::assertTrue(KimaiSettingsService::tokenRequired(self::BASE, true, 'https://other.example.invalid', null));
		self::assertFalse(KimaiSettingsService::tokenRequired(self::BASE, true, self::BASE, null));
		self::assertFalse(KimaiSettingsService::tokenRequired(self::BASE, true, 'https://other.example.invalid', 'synthetic'));
		self::assertFalse(KimaiSettingsService::tokenRequired(self::BASE, true, 'https://other.example.invalid', ''));
		self::assertFalse(KimaiSettingsService::tokenRequired(self::BASE, false, 'https://other.example.invalid', null));
		self::assertFalse(KimaiSettingsService::tokenRequired(null, true, self::BASE, null));
	}

	public function testTokenParametersAreSensitive(): void {
		$methods = [[KimaiSettingsService::class, 'save'], [KimaiSettingsService::class, 'tokenRequired'],
			[KimaiClient::class, 'timesheets'], [KimaiClient::class, 'customer'], [KimaiClient::class, 'project'],
			[KimaiClient::class, 'collection'], [KimaiClient::class, 'detail'], [KimaiClient::class, 'get']];
		foreach ($methods as [$class, $method]) {
			$tokens = array_values(array_filter((new ReflectionMethod($class, $method))->getParameters(),
				static fn (\ReflectionParameter $p): bool => $p->getName() === 'token'));
			self::assertCount(1, $tokens, $class . '::' . $method);
			self::assertCount(1, $tokens[0]->getAttributes(SensitiveParameter::class), $class . '::' . $method);
		}
	}
}
