<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Hours;

use OCA\LibreFinanceCooperativeProduction\Domain\Member\TaxId;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;

/** The members of a workspace with their terms valid in a competence, as the hour imports read them. */
final class ActiveMembers {
	public function __construct(
		private MemberService $members,
	) {
	}

	/** @return array<int, array{taxId: string, active: bool, weight: string}> member ID → terms */
	public function of(int $spaceId, string $competence): array {
		$members = [];
		foreach ($this->members->list($spaceId, $competence)['members'] as $entry) {
			$members[$entry['member']['id']] = [
				'taxId' => TaxId::parse($entry['member']['taxId'])->digits,
				'active' => $entry['active'],
				'weight' => $entry['version']['weight'] ?? '1',
			];
		}
		return $members;
	}
}
