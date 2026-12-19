<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Member;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\Decimal;

/**
 * The versioned terms of a cooperative member, valid from one competence on
 * until the next version. Validation only; nothing here touches storage.
 */
final readonly class MemberTerms {
	public const MAX_DEPENDENTS = 99;
	/** 31 days × 24 hours. */
	public const MAX_CONTRACTED_HOURS = 744;

	public string $effectiveFrom;
	public string $weight;
	public string $activeFrom;
	public ?string $activeThrough;

	/**
	 * @param string $weight Positive decimal string, up to 6 integer and 6 fraction digits once
	 *        canonical (see Decimal::canonical(): "01.50" is stored as "1.5")
	 * @throws DomainException with a stable error code
	 */
	public function __construct(
		string $effectiveFrom,
		public int $dependents,
		string $weight,
		public int $contractedHours,
		string $activeFrom,
		?string $activeThrough,
		public int $capitalDeductionMinor,
	) {
		$this->effectiveFrom = Competence::parse($effectiveFrom);
		if ($dependents < 0 || $dependents > self::MAX_DEPENDENTS) {
			throw new DomainException('invalid_dependents');
		}
		$weight = Decimal::canonical(trim($weight));
		if ($weight === null || !preg_match('/^[0-9]{1,6}(\.[0-9]{1,6})?$/D', $weight) || bccomp($weight, '0', 6) <= 0) {
			throw new DomainException('invalid_weight');
		}
		$this->weight = $weight;
		if ($contractedHours < 0 || $contractedHours > self::MAX_CONTRACTED_HOURS) {
			throw new DomainException('invalid_contracted_hours');
		}
		$this->activeFrom = Competence::parse($activeFrom);
		if ($activeThrough !== null) {
			$activeThrough = Competence::parse($activeThrough);
			if ($activeThrough < $this->activeFrom) {
				throw new DomainException('invalid_active_period');
			}
		}
		$this->activeThrough = $activeThrough;
		if ($capitalDeductionMinor < 0) {
			throw new DomainException('invalid_capital_deduction');
		}
	}

	/**
	 * The first version of a member must already apply when the membership
	 * starts: otherwise the competences from activeFrom up to effectiveFrom
	 * would be active without any terms.
	 *
	 * @throws DomainException invalid_effective_from
	 */
	public function requireFirstVersion(): void {
		if ($this->effectiveFrom > $this->activeFrom) {
			throw new DomainException('invalid_effective_from');
		}
	}

	/** Whether the membership period covers the competence. */
	public function isActiveIn(string $competence): bool {
		return MemberHistory::covers($this->activeFrom, $this->activeThrough, $competence);
	}
}
