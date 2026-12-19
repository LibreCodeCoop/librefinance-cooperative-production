<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Member;

use DomainException;

/**
 * Brazilian tax identifier of a member: CPF (11 digits, natural person) or
 * CNPJ (14 digits, legal person), with both check digits verified.
 * Punctuation (".", "-", "/", spaces) is accepted on input and never stored.
 */
final readonly class TaxId {
	public const CPF = 'cpf';
	public const CNPJ = 'cnpj';

	private function __construct(
		public string $digits,
		public string $kind,
	) {
	}

	/** @throws DomainException invalid_tax_id */
	public static function parse(string $value): self {
		$digits = preg_replace('/[\s.\-\/]/', '', $value) ?? '';
		if (!preg_match('/^[0-9]+$/D', $digits)) {
			throw new DomainException('invalid_tax_id');
		}
		$kind = match (strlen($digits)) {
			11 => self::CPF,
			14 => self::CNPJ,
			default => throw new DomainException('invalid_tax_id'),
		};
		// Repeated digits pass the modulus test but are never issued.
		if (str_repeat($digits[0], strlen($digits)) === $digits) {
			throw new DomainException('invalid_tax_id');
		}
		$body = substr($digits, 0, -2);
		if ($body . self::checkDigits($body, $kind) !== $digits) {
			throw new DomainException('invalid_tax_id');
		}
		return new self($digits, $kind);
	}

	public static function isValid(string $value): bool {
		try {
			self::parse($value);
			return true;
		} catch (DomainException) {
			return false;
		}
	}

	/** The two check digits for a 9-digit CPF body or a 12-digit CNPJ body. */
	public static function checkDigits(string $body, string $kind): string {
		$expected = $kind === self::CPF ? 9 : 12;
		if (strlen($body) !== $expected || !preg_match('/^[0-9]+$/D', $body)) {
			throw new DomainException('invalid_tax_id');
		}
		for ($round = 0; $round < 2; $round++) {
			$sum = 0;
			$length = strlen($body);
			for ($i = 0; $i < $length; $i++) {
				$weight = $kind === self::CPF
					? $length + 1 - $i
					: (($length - 1 - $i) % 8) + 2;
				$sum += (int)$body[$i] * $weight;
			}
			$rest = $sum % 11;
			$body .= (string)($rest < 2 ? 0 : 11 - $rest);
		}
		return substr($body, -2);
	}
}
