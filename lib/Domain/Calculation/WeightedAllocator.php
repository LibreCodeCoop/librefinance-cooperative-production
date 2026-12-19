<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Calculation;

use DomainException;

/**
 * Allocation of an eligible amount by weighted work (seconds x member weight).
 *
 * The caller decides the eligible amount from classified competence income.
 * This class never reads balances or accounts.
 */
final class WeightedAllocator {
	public function __construct(private CentAllocator $cents = new CentAllocator()) {
	}

	/**
	 * @param list<array{member?: mixed, seconds?: mixed, weight?: mixed}> $rows
	 * @return array<string, string> weighted seconds per member
	 */
	public function weightsFromRows(array $rows, string $context): array {
		$weights = [];
		foreach ($rows as $row) {
			$member = trim((string)($row['member'] ?? ''));
			if ($member === '') {
				throw new DomainException(sprintf('%s: apontamento sem identificação do cooperado.', $context));
			}
			$seconds = $row['seconds'] ?? null;
			$weight = $row['weight'] ?? 1;
			if (!self::isDecimal($seconds) || Decimal::isNegative(Decimal::of($seconds))) {
				throw new DomainException(sprintf('%s: duração inválida para o cooperado %s.', $context, $member));
			}
			if (!self::isDecimal($weight) || !Decimal::isPositive(Decimal::of($weight))) {
				throw new DomainException(sprintf('%s: peso inválido para o cooperado %s.', $context, $member));
			}
			$weighted = Decimal::mul(Decimal::of($seconds), Decimal::of($weight));
			$weights[$member] = Decimal::add($weights[$member] ?? '0', $weighted);
		}
		return $weights;
	}

	/**
	 * @param array<string, string> $weights aggregated nonnegative weights
	 * @return array<string, int> cents per member; the sum equals the eligible cents
	 */
	public function allocate(string $eligible, array $weights, string $context): array {
		$eligibleCents = Decimal::cents($eligible);
		if ($eligibleCents < 0) {
			throw new DomainException(sprintf('%s: capital elegível para distribuição inválido.', $context));
		}
		$total = '0';
		foreach ($weights as $member => $weight) {
			if (Decimal::isNegative(Decimal::of($weight))) {
				throw new DomainException(sprintf('%s: peso acumulado inválido para %s.', $context, $member));
			}
			$total = Decimal::add($total, Decimal::of($weight));
		}
		if ($eligibleCents > 0 && !Decimal::isPositive($total)) {
			throw new DomainException(sprintf(
				'%s: existem valores elegíveis, mas não há horas ponderadas para distribuí-los.',
				$context,
			));
		}
		return $this->cents->allocateCents($eligibleCents, $weights);
	}

	public static function isDecimal(mixed $value): bool {
		if (is_int($value)) {
			return true;
		}
		if (is_float($value)) {
			return is_finite($value);
		}
		return is_string($value) && preg_match('/^[+-]?[0-9]+(?:\.[0-9]+)?$/D', trim($value)) === 1;
	}
}
