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
 * CNPJ (14 characters, legal person), with both check digits verified.
 * Punctuation (".", "-", "/", spaces) is accepted on input and never stored.
 *
 * The CNPJ may be alphanumeric (IN RFB 2.229/2024): 12 characters [0-9A-Z]
 * followed by 2 numeric check digits. Each character is worth its ASCII code
 * minus 48 (so digits keep their value and A = 17 … Z = 42) and the modulus-11
 * weights are those of the numeric CNPJ, which therefore stays valid as is.
 * Letters are normalized to uppercase. A CPF is always numeric.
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
		$digits = strtoupper(preg_replace('/[\s.\-\/]/', '', $value) ?? '');
		$kind = match (true) {
			(bool)preg_match('/^[0-9]{11}$/D', $digits) => self::CPF,
			(bool)preg_match('/^[0-9A-Z]{12}[0-9]{2}$/D', $digits) => self::CNPJ,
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

	/**
	 * The two check digits for a 9-digit CPF body or a 12-character CNPJ body
	 * ([0-9A-Z], uppercase).
	 */
	public static function checkDigits(string $body, string $kind): string {
		$pattern = $kind === self::CPF ? '/^[0-9]{9}$/D' : '/^[0-9A-Z]{12}$/D';
		if (!preg_match($pattern, $body)) {
			throw new DomainException('invalid_tax_id');
		}
		for ($round = 0; $round < 2; $round++) {
			$sum = 0;
			$length = strlen($body);
			for ($i = 0; $i < $length; $i++) {
				$weight = $kind === self::CPF
					? $length + 1 - $i
					: (($length - 1 - $i) % 8) + 2;
				// ASCII code − 48: the digit's value for 0-9, 17..42 for A-Z.
				$sum += (ord($body[$i]) - 48) * $weight;
			}
			$rest = $sum % 11;
			$body .= (string)($rest < 2 ? 0 : 11 - $rest);
		}
		return substr($body, -2);
	}
}
