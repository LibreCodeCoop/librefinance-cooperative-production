<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

/**
 * A connector that reads the hours worked by members per client in a
 * worked competence (for example a time tracker). The module stores what
 * it returns as the competence's hours; the production model decides
 * whether hours count. Registered on RegisterProductionProvidersEvent.
 */
interface WorkHoursSource {
	/** Stable id, 1..32 characters [a-z0-9_]. */
	public function id(): string;

	/**
	 * The hours of the competence (YYYY-MM). Rows that cannot be mapped to a
	 * member or a LibreFinance contact go to errors, never guessed.
	 *
	 * @return array{hours: list<array{memberId: int, contactId: int, seconds: int, externalRef: ?string}>,
	 *     errors: list<array{code: string, reference: string}>}
	 */
	public function fetch(int $spaceId, string $competence): array;
}
