<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

/**
 * Each member's production of the month as a ProductionModel calculated it.
 * The module settles every member listed (terms from ProductionInput), in
 * this order, and stores the memory rows followed by its own totals.
 */
final class ProductionOutcome {
	/**
	 * @param list<array{memberId: int, productionCents: int, surplusCents?: int, seconds?: int, shifts?: ?int}> $members
	 *     Production (base of the settlement) per member; surplus share, worked seconds and whole shifts are shown with it
	 * @param list<array{indicator: string, value: string, unit: string}> $memory Indicators of the model
	 */
	public function __construct(
		public readonly array $members,
		public readonly array $memory = [],
	) {
	}
}
