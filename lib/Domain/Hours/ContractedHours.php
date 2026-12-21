<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Hours;

/**
 * Precedence of the contracted hours stored per competence and customer
 * (lfcp_contracted_hours). No I/O.
 *
 * A customer can have one contract per source: `manual` (entered by a
 * manager) and one per hours source that derives contracts, such as `kimai`
 * (derived by the workspace's time tracker policy, {@see \OCA\LibreFinanceCooperativeProduction\PublicAPI\TimeTrackerPolicy}). The manual one takes precedence (then
 * the source with the lowest id); the others are kept underneath, so
 * clearing the manual contract brings the Kimai one back without a new import.
 */
final class ContractedHours {
	public const MANUAL = 'manual';
	public const KIMAI = 'kimai';
	/**
	 * Upper bound of a customer's contracted seconds in a competence:
	 * 100,000 hours. A contract covers every member working for the customer,
	 * so it is not bounded by one entry or one member's month
	 * ({@see Duration::MAX_SECONDS}); the bound only rejects typing errors.
	 */
	public const MAX_SECONDS = 100_000 * 3600;

	/**
	 * Effective contract per contact.
	 *
	 * @param list<array<string, mixed>> $rows stored rows with contact_id, source and seconds
	 * @return array<int, array{seconds: int, source: string}> contact ID → contract, ordered by contact ID
	 */
	public static function effective(array $rows): array {
		$effective = [];
		foreach ($rows as $row) {
			$contactId = (int)$row['contact_id'];
			$source = (string)$row['source'];
			$current = $effective[$contactId]['source'] ?? null;
			if ($current !== null && ($current === self::MANUAL
				|| ($source !== self::MANUAL && strcmp($source, $current) >= 0))) {
				continue;
			}
			$effective[$contactId] = ['seconds' => (int)$row['seconds'], 'source' => $source];
		}
		ksort($effective);
		return $effective;
	}

	/**
	 * Contracted seconds per contact for the calculation kernel: the effective
	 * contracts, and for an internal contact with hours but no stored contract
	 * its own worked seconds, so the internal work is contracted once
	 * (legacy parity: each internal contact's worked time is its contract).
	 *
	 * @param array<int, array{seconds: int, source: string}> $effective from {@see self::effective}
	 * @param array<int, int> $secondsByContact contact ID → worked seconds of the competence
	 * @param array<int, true> $internal internal contact IDs
	 * @return array<int, int> contact ID → contracted seconds
	 */
	public static function forKernel(array $effective, array $secondsByContact, array $internal): array {
		$contracts = array_map(static fn (array $c): int => $c['seconds'], $effective);
		return $contracts + array_filter(array_intersect_key($secondsByContact, $internal), static fn (int $s): bool => $s > 0);
	}
}
