<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\AppInfo;

use DomainException;

/**
 * The PHP packages the app ships in its vendor/ directory (composer install
 * --no-dev, included in release packages). A checkout without them still
 * loads, but every feature that needs them answers the domain error
 * module_dependencies_missing (HTTP 500 with MESSAGE) instead of a fatal
 * class-not-found, and the Nextcloud setup check reports it.
 */
final class Dependencies {
	public const ERROR = 'module_dependencies_missing';
	public const MESSAGE = 'The cooperative production app is installed without its PHP dependencies (librecodecoop/impostos). '
		. 'Install a release package, or run "composer install --no-dev" in the app directory.';
	/** Classes of librecodecoop/impostos used by the payroll taxes. */
	public const CLASSES = ['Impostos\Service\INSS', 'Impostos\Service\IRPF'];

	/**
	 * @param list<string> $classes
	 * @return list<string> the classes that cannot be loaded
	 */
	public static function missing(array $classes = self::CLASSES): array {
		return array_values(array_filter($classes, static fn (string $c): bool => !class_exists($c)));
	}

	/** @param list<string> $classes */
	public static function require(array $classes = self::CLASSES): void {
		if (self::missing($classes) !== []) {
			throw new DomainException(self::ERROR);
		}
	}
}
