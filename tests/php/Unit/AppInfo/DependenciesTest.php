<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\AppInfo;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Dependencies;
use PHPUnit\Framework\TestCase;

/** A package without vendor/ fails with a clear domain error, never a fatal class-not-found. */
final class DependenciesTest extends TestCase {
	public function testTheInstalledPackagesAreFound(): void {
		self::assertSame([], Dependencies::missing());
		Dependencies::require();
		$this->addToAssertionCount(1);
	}

	public function testAMissingPackageIsTheDomainError(): void {
		$absent = ['Impostos\Service\INSS', 'Synthetic\Missing\Package'];
		self::assertSame(['Synthetic\Missing\Package'], Dependencies::missing($absent));
		try {
			Dependencies::require($absent);
			self::fail('expected module_dependencies_missing');
		} catch (DomainException $e) {
			self::assertSame('module_dependencies_missing', $e->getMessage());
		}
		self::assertStringContainsString('composer install --no-dev', Dependencies::MESSAGE);
	}
}
