<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Member;

use DomainException;

/**
 * Append-only history of a member's terms. A version is valid from its
 * competence until the competence before the next version.
 */
final class MemberHistory {
	/**
	 * The version valid in a competence: the one with the latest
	 * effectiveFrom not after it, or null before the first version.
	 *
	 * @template T of array{effectiveFrom: string, ...}
	 * @param list<T> $versions
	 * @return T|null
	 */
	public static function validFor(array $versions, string $competence): ?array {
		$competence = Competence::parse($competence);
		$found = null;
		foreach ($versions as $version) {
			if ($version['effectiveFrom'] <= $competence
				&& ($found === null || $version['effectiveFrom'] > $found['effectiveFrom'])) {
				$found = $version;
			}
		}
		return $found;
	}

	/** Whether a membership period (last competence inclusive, null = open) covers a competence. */
	public static function covers(string $activeFrom, ?string $activeThrough, string $competence): bool {
		return $activeFrom <= $competence && ($activeThrough === null || $competence <= $activeThrough);
	}

	/**
	 * A new version must start after every existing one: the history is
	 * never rewritten, so an earlier competence keeps its values.
	 *
	 * @param list<string> $existing effectiveFrom of the stored versions
	 * @throws DomainException version_not_after_latest
	 */
	public static function requireAppendable(array $existing, string $effectiveFrom): void {
		foreach ($existing as $from) {
			if ($from >= $effectiveFrom) {
				throw new DomainException('version_not_after_latest');
			}
		}
	}
}
