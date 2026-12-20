<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

/**
 * A connector that reads the hours worked by members per client in a
 * worked competence (an uploaded file, a time tracker). Registered on
 * RegisterProductionProvidersEvent.
 *
 * An import of a source replaces, atomically, the competence's hours and
 * contracts of that source; the other sources' rows stay. The module
 * refuses the import while the competence is closed (before calling
 * fetch()), refuses it whole on any error, checks that every member is an
 * active member of the competence and every contact an active LibreFinance
 * contact, and stores the hours under the source's id.
 */
interface WorkHoursSource {
	/** Stable id stored with the hours, 1..8 characters [a-z0-9_] (others are not offered). */
	public function id(): string;

	/**
	 * The hours of the competence (YYYY-MM). Rows that cannot be mapped to a
	 * member or a LibreFinance contact go to errors, never guessed.
	 *
	 * @param string $competence the worked competence, already validated
	 * @param array<string, mixed> $options what the import request carries for this source
	 * @return array{hours: list<array{row: int, memberId: int, contactId: int, seconds: int, contactColumn: string}>,
	 *     skipped: int, contracts: ?array<int, int>,
	 *     errors: list<array{row: int, column: ?string, code: string, reference?: string}>}
	 *     row: the source's reference of the entry (a file line, a timesheet ID); several entries of
	 *     one member and contact are added up. skipped: entries read but not counted. contracts:
	 *     contact ID → contracted seconds derived by the source (replacing that source's contracts of
	 *     the competence), or null to keep them. contactColumn: the column named by a contact error.
	 */
	public function fetch(int $spaceId, string $competence, array $options): array;
}
