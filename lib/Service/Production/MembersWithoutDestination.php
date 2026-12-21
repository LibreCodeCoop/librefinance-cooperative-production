<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Production;

use DomainException;

/**
 * A payment batch refused because members with an open production bill have
 * no active payment destination (Pix key or bank account) in LibreFinance.
 */
final class MembersWithoutDestination extends DomainException {
	public const CODE = 'members_without_destination';

	/** @param list<array{memberId: int, contactId: int, name: ?string}> $members */
	public function __construct(public readonly array $members) {
		parent::__construct(self::CODE);
	}
}
