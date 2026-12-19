<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Member;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\TaxId;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Synthetic identifiers only: bodies are random, check digits computed. */
final class TaxIdTest extends TestCase {
	public static function syntheticCpf(int $seed): string {
		$body = str_pad((string)(($seed * 7919 + 123456) % 1000000000), 9, '0', STR_PAD_LEFT);
		return $body . TaxId::checkDigits($body, TaxId::CPF);
	}

	public static function syntheticCnpj(int $seed): string {
		$body = str_pad((string)(($seed * 104729 + 98765) % 100000000), 8, '0', STR_PAD_LEFT) . '0001';
		return $body . TaxId::checkDigits($body, TaxId::CNPJ);
	}

	public function testKnownCheckDigitAlgorithm(): void {
		// Textbook examples of the modulus-11 rules (not real people or companies).
		self::assertSame('09', TaxId::checkDigits('123456789', TaxId::CPF));
		self::assertSame('35', TaxId::checkDigits('111444777', TaxId::CPF));
		self::assertSame('81', TaxId::checkDigits('112223330001', TaxId::CNPJ));
	}

	public function testGeneratedCpfAndCnpjAreAccepted(): void {
		for ($seed = 0; $seed < 200; $seed++) {
			$cpf = TaxId::parse(self::syntheticCpf($seed));
			self::assertSame(TaxId::CPF, $cpf->kind);
			$cnpj = TaxId::parse(self::syntheticCnpj($seed));
			self::assertSame(TaxId::CNPJ, $cnpj->kind);
			self::assertSame(14, strlen($cnpj->digits));
		}
	}

	public function testPunctuationIsIgnored(): void {
		$cpf = self::syntheticCpf(5);
		$formatted = substr($cpf, 0, 3) . '.' . substr($cpf, 3, 3) . '.' . substr($cpf, 6, 3) . '-' . substr($cpf, 9);
		self::assertSame($cpf, TaxId::parse($formatted)->digits);
		$cnpj = self::syntheticCnpj(5);
		$formatted = substr($cnpj, 0, 2) . '.' . substr($cnpj, 2, 3) . '.' . substr($cnpj, 5, 3) . '/'
			. substr($cnpj, 8, 4) . '-' . substr($cnpj, 12);
		self::assertSame($cnpj, TaxId::parse($formatted)->digits);
	}

	public function testEveryWrongCheckDigitIsRejected(): void {
		foreach ([self::syntheticCpf(9), self::syntheticCnpj(9)] as $valid) {
			for ($position = strlen($valid) - 2; $position < strlen($valid); $position++) {
				for ($digit = 0; $digit <= 9; $digit++) {
					$candidate = substr_replace($valid, (string)$digit, $position, 1);
					self::assertSame($candidate === $valid, TaxId::isValid($candidate), $candidate);
				}
			}
		}
	}

	#[TestWith([''])]
	#[TestWith(['1234567890'])]
	#[TestWith(['123456789012'])]
	#[TestWith(['11111111111'])]
	#[TestWith(['00000000000000'])]
	#[TestWith(['1234567890a'])]
	#[TestWith(['123456789_09'])]
	public function testMalformedIsRejected(string $value): void {
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage('invalid_tax_id');
		TaxId::parse($value);
	}
}
