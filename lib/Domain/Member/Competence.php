<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Member;

use DateTimeInterface;
use DomainException;

/**
 * A competence is a calendar month written YYYY-MM. Its text sorts in
 * chronological order, so competences are compared as strings.
 */
final class Competence {
	/** @throws DomainException invalid_competence */
	public static function parse(string $value): string {
		if (!preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $value) || $value < '1900-01') {
			throw new DomainException('invalid_competence');
		}
		return $value;
	}

	/** The competence (calendar month) of an instant, in the instant's own time zone. */
	public static function of(DateTimeInterface $moment): string {
		return self::parse($moment->format('Y-m'));
	}
}
