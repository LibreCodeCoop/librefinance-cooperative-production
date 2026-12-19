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

	public function testAlphanumericCnpjCheckDigits(): void {
		// Official example of the alphanumeric CNPJ (IN RFB 2.229/2024): 12.ABC.345/01DE-35.
		self::assertSame('35', TaxId::checkDigits('12ABC34501DE', TaxId::CNPJ));
		// Computed here: A=17, B=18, C=19, D=20; first digit 8 (rest 3), second 4 (rest 7).
		self::assertSame('84', TaxId::checkDigits('AB12CD340001', TaxId::CNPJ));
		$official = TaxId::parse('12.ABC.345/01DE-35');
		self::assertSame('12ABC34501DE35', $official->digits);
		self::assertSame(TaxId::CNPJ, $official->kind);
		self::assertSame('AB12CD34000184', TaxId::parse('ab.12c.d34/0001-84')->digits);
	}

	public function testAlphanumericCnpjWrongCheckDigitsAreRejected(): void {
		for ($digit = 0; $digit <= 9; $digit++) {
			$candidate = 'AB12CD3400018' . $digit;
			self::assertSame($digit === 4, TaxId::isValid($candidate), $candidate);
		}
		// A changed letter changes the check digits.
		self::assertFalse(TaxId::isValid('AC12CD34000184'));
	}

	#[TestWith(['AB12CD340001A4'])]
	#[TestWith(['AB12CD3400018A'])]
	#[TestWith(['1234567890A'])]
	#[TestWith(['AB12CD34000'])]
	#[TestWith(['AB12CD34ÇÇ0184'])]
	public function testAlphanumericOnlyInCnpjBody(string $value): void {
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage('invalid_tax_id');
		TaxId::parse($value);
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
