<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Production;

/**
 * Synthetic LibreFinance categories, cash events and documents in the shape
 * FinanceApi returns them, for the tests of the member deductions and the
 * settings.
 */
final class InputFixtures {
	public const MONTH = '2026-04';
	public const INCOME_ROOT = 10;
	public const SERVICES = 11;
	public const OTHER_INCOME = 12;
	public const CAPITAL = 13;
	public const SURPLUS = 14;
	public const COSTS = 20;
	public const INTERNAL = 21;
	public const UNCLASSIFIED_EXPENSE = 22;
	public const CUSTOMER = 300;

	/** @return array<int, array{kind: string, parentId: ?int}> */
	public static function categories(): array {
		return [
			self::INCOME_ROOT => ['kind' => 'income', 'parentId' => null],
			self::SERVICES => ['kind' => 'income', 'parentId' => self::INCOME_ROOT],
			self::OTHER_INCOME => ['kind' => 'income', 'parentId' => null],
			self::CAPITAL => ['kind' => 'income', 'parentId' => null],
			self::SURPLUS => ['kind' => 'income', 'parentId' => null],
			self::COSTS => ['kind' => 'expense', 'parentId' => null],
			self::INTERNAL => ['kind' => 'expense', 'parentId' => null],
			self::UNCLASSIFIED_EXPENSE => ['kind' => 'expense', 'parentId' => null],
		];
	}

	/** @return array{production: list<int>, customerCost: list<int>, internalExpense: list<int>, surplus: list<int>, capital: list<int>} */
	public static function roots(): array {
		return ['production' => [self::INCOME_ROOT], 'customerCost' => [self::COSTS], 'internalExpense' => [self::INTERNAL],
			'surplus' => [self::SURPLUS], 'capital' => [self::CAPITAL]];
	}

	/** @return array<string, mixed> */
	public static function event(string $key, string $day, string $direction, int $minor, ?int $document = null,
		?int $category = null, bool $reversed = false): array {
		return ['eventKey' => $key, 'source' => $document === null ? 'journal' : 'allocation', 'bookedOn' => $day,
			'direction' => $direction, 'amountMinor' => $minor, 'currency' => 'BRL', 'documentId' => $document,
			'journalId' => (int)substr($key, strpos($key, ':') + 1), 'bankAccountId' => 1, 'categoryId' => $category,
			'reversed' => $reversed, 'reversalOfJournalId' => null];
	}

	/** @return array<string, mixed> */
	public static function document(int $id, string $kind, int $category, string $due, int $subtotal, int $withheld,
		string $status = 'issued', int $paid = 0, int $historical = 0, ?int $contact = self::CUSTOMER): array {
		return ['id' => $id, 'kind' => $kind, 'number' => 'SYN-' . $id, 'status' => $status,
			'archived' => $status === 'archived', 'historical' => false, 'sourceStatus' => null, 'contactId' => $contact,
			'categoryId' => $category, 'currency' => 'BRL', 'issueOn' => $due, 'dueOn' => $due,
			'subtotalMinor' => $subtotal, 'taxMinor' => 0, 'withheldMinor' => $withheld,
			'totalMinor' => $subtotal - $withheld, 'paidMinor' => $paid, 'evidencePaidMinor' => 0,
			'historicalPaymentsMinor' => $historical, 'lines' => []];
	}

}
