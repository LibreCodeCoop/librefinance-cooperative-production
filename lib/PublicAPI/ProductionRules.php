<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

use OCA\LibreFinanceCooperativeProduction\Domain\Member\TaxId;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\MemberDeductions;
use OCA\LibreFinanceCooperativeProduction\Service\Production\InputAssembler;

/**
 * Rules of the module a production model reuses so its results and hashes
 * match the module's: the business days of a month, the reference of the
 * installed tax tables, competence arithmetic, tax id digits and the member
 * deductions (liquid discounts and advances) of a revenue month.
 */
final class ProductionRules {
	public function __construct(
		private MemberDeductions $deductions = new MemberDeductions(),
	) {
	}

	/** Monday to Friday except the national holidays the legacy system skipped. */
	public static function businessDays(string $competence): int {
		return InputAssembler::businessDays($competence);
	}

	/** Reference of the installed INSS/IRPF tables (part of every run hash). */
	public static function taxTablesReference(): string {
		return InputAssembler::impostosReference();
	}

	/** YYYY-MM shifted by a number of months. */
	public static function shift(string $competence, int $months): string {
		return InputAssembler::shift($competence, $months);
	}

	/**
	 * Digits of a CPF or CNPJ.
	 *
	 * @throws \DomainException invalid_tax_id
	 */
	public static function taxIdDigits(string $taxId): string {
		return TaxId::parse($taxId)->digits;
	}

	/**
	 * The member deductions of a revenue month (MemberDeductions::select):
	 * lines, blockers, warnings and the cents per member.
	 *
	 * @param list<array<string, mixed>> $events
	 * @param list<array<string, mixed>> $documents
	 * @param array<int, array{kind: string, parentId: ?int}> $categories
	 * @param array{liquidDiscount: list<int>, memberAdvance: list<int>} $roots
	 * @param array<string, array<string, mixed>> $overrides
	 * @param array<int, int> $memberOfContact
	 * @param array<string, int> $memberOfTaxId
	 * @param array<int, mixed> $settled
	 * @return array{lines: list<array<string, mixed>>, blockers: list<array{code: string, reference: string}>,
	 *     warnings: list<array{code: string, reference: string}>,
	 *     members: array<int, array{liquidDiscountCents: int, advancesCents: list<int>}>}
	 */
	public function memberDeductions(string $competence, array $events, array $documents, array $categories,
		array $roots, array $overrides, array $memberOfContact, array $memberOfTaxId, array $settled): array {
		return $this->deductions->select($competence, $events, $documents, $categories, $roots, $overrides,
			$memberOfContact, $memberOfTaxId, $settled);
	}
}
