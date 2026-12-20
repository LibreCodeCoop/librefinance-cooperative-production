<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

use OCA\LibreFinanceCooperativeProduction\Service\Production\InputAssembler;

/**
 * The ProductionContext of a workspace outside a run, for the screens of a
 * model's app (its own inputs, such as overrides, are checked against the
 * core with the module's id). Callers pass the module gate
 * (ProductionGate) first.
 */
final class ProductionContexts {
	public function __construct(
		private InputAssembler $assembler,
	) {
	}

	public function of(int $spaceId): ProductionContext {
		return $this->assembler->context($spaceId);
	}
}
