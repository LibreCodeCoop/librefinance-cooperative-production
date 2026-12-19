<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Hours;

use DomainException;

/**
 * Validation failure of an import: every rejected row with a stable code, so
 * the whole competence is refused at once (all-or-nothing).
 *
 * Rows count CSV records from 1 (the header); for Kimai they are timesheet IDs.
 */
final class ImportErrors extends DomainException {
	public const MAX = 100;

	/** @param list<array{row: int, column: ?string, code: string, reference?: string}> $errors */
	public function __construct(public readonly array $errors) {
		parent::__construct('invalid_import');
	}

	/**
	 * @param list<array{row: int, column: ?string, code: string, reference?: string}> $errors
	 * @throws self when there is any error
	 */
	public static function throwIfAny(array $errors): void {
		if ($errors !== []) {
			throw new self(array_slice($errors, 0, self::MAX));
		}
	}
}
