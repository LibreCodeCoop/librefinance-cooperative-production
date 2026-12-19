<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

/**
 * What a ProductionModel read for a worked competence.
 *
 * The module adds the annual FRRA release lines and warnings, then hashes
 * $hashHead, the lines, blockers and warnings, $hashTail and, in the FRRA
 * settlement month, the annual FRRA sources (in that order, JSON with
 * unescaped slashes and unicode): that is the run's input hash.
 *
 * A line is the stored input line of the run: kind, key, identity,
 * eventKeys, documentId, journalId, categoryId, contactId, memberId,
 * bookedOn, amountCents, fixedDiscountPercent, reason, detail.
 */
final class ProductionInput {
	/**
	 * @param string $revenueCompetence Revenue month of the worked competence (YYYY-MM)
	 * @param list<array<string, mixed>> $lines Input lines shown in the calculation memory
	 * @param list<array{code: string, reference: string}> $blockers
	 * @param list<array{code: string, reference: string}> $warnings
	 * @param array<int, array{taxId: string, dependents: int, weight: string, capitalDeductionMinor: int}> $members
	 *     Terms of the members the model pays, valid in the competence
	 * @param array<string, mixed> $hashHead Hashed before the lines
	 * @param array<int, array{liquidDiscountCents: int, advancesCents: list<int>}> $deductions
	 *     Liquid discounts and advances per member (reduce the net only)
	 * @param array<string, mixed> $hashTail Hashed after the warnings
	 * @param ?string $approvalDigest ProductionModel::approvalDigest() at assembly time
	 * @param mixed $payload Model data passed back to ProductionModel::calculate(), not stored
	 */
	public function __construct(
		public readonly string $revenueCompetence,
		public readonly array $lines,
		public readonly array $blockers,
		public readonly array $warnings,
		public readonly array $members,
		public readonly array $hashHead,
		public readonly array $deductions = [],
		public readonly array $hashTail = [],
		public readonly ?string $approvalDigest = null,
		public readonly mixed $payload = null,
	) {
	}
}
