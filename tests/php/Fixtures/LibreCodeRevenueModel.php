<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// A revenue_distribution model declared in the LibreCode app's namespace (test double).
namespace OCA\LibreFinanceCoopLibreCode\Tests\Fixtures;

use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionContext;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionInput;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionModel;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionOutcome;

final class LibreCodeRevenueModel implements ProductionModel {
	public function id(): string {
		return 'revenue_distribution';
	}

	public function contractVersion(): int {
		return ProductionModel::CONTRACT_VERSION;
	}

	public function kernelVersion(): string {
		return 'lfcp-kernel-1';
	}

	public function assemble(ProductionContext $context, string $competence): ProductionInput {
		return new ProductionInput('2026-04', [], [], [], [], []);
	}

	public function calculate(ProductionContext $context, ProductionInput $input): ProductionOutcome {
		return new ProductionOutcome([]);
	}

	public function approvalDigest(ProductionContext $context, string $competence): ?string {
		return null;
	}

	public function assertApprovable(ProductionContext $context, int $runId): void {
	}
}
