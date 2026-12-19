<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Settlement;

use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\MemberSettlement;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\SettlementInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 400 synthetic members computed by the legacy `Values` class (see
 * tools/generate-legacy-settlement-vectors.php). The module must give the same
 * FRRA, allowance, gross, INSS, IRPF base, IRPF and net, cent by cent.
 */
final class LegacySettlementParityTest extends TestCase {
	private const FIXTURE = __DIR__ . '/../../../../fixtures/settlement-legacy-v1.json';

	/** @return iterable<string, array{0: array<string, mixed>, 1: array<string, int>}> */
	public static function cases(): iterable {
		$manifest = json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
		foreach ($manifest['cases'] as $i => $case) {
			yield 'case-' . $i => [$case['input'], $case['expected']];
		}
	}

	/**
	 * @param array<string, mixed> $in
	 * @param array<string, int> $expected
	 */
	#[DataProvider('cases')]
	public function testMatchesLegacyValues(array $in, array $expected): void {
		$result = (new MemberSettlement())->settle(new SettlementInput(
			taxId: $in['tax'],
			baseCents: $in['base'],
			workYear: $in['year'],
			workMonth: $in['month'],
			dependents: $in['deps'],
			liquidDiscountCents: $in['discount'],
			advancesCents: $in['advances'],
			annualFrraPaymentCents: $in['annual'],
			capitalDeductionCents: $in['capital'],
			taxYear: $in['payYear'],
			taxMonth: $in['payMonth'],
		));
		self::assertSame($expected, [
			'frra' => $result->frraCents,
			'allowance' => $result->allowanceCents,
			'gross' => $result->grossCents,
			'inss' => $result->inssCents,
			'irpf_base' => $result->irpfBaseCents,
			'irpf' => $result->irpfCents,
			'net' => $result->netCents,
		]);
	}

	public function testFixtureHasFourHundredCases(): void {
		self::assertCount(400, iterator_to_array(self::cases()));
	}
}
