<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Publication;

use DomainException;

/**
 * How an approved run is published as LibreFinance bills: the government
 * contacts that receive the withheld INSS and IRPF, the leaf expense
 * categories of the production, FRRA and tax bills, the payment calendar and
 * the number prefixes. The defaults are those of the legacy publisher
 * (PDC_/FRRA_ numbers, payment on the 5th business day after the first day of
 * the payment month, FRRA paid in December, Brazil); see docs/PUBLICATION.md.
 */
final readonly class PublicationSettings {
	/** Number prefixes become part of a native bill number: `[A-Z0-9_./:-]`, upper-cased. */
	private const PREFIX = '/^[A-Z0-9_.\/:-]{1,20}$/D';

	public string $country;
	public string $productionPrefix;
	public string $frraPrefix;
	public string $inssPrefix;
	public string $irpfPrefix;

	/**
	 * @param ?int $inssContactId Government contact that receives the INSS withheld from members
	 * @param ?int $irpfContactId Government contact that receives the IRPF withheld from members
	 * @param ?int $productionCategoryId Leaf expense category of the members' production bills
	 * @param ?int $frraCategoryId Leaf expense category of the FRRA bills
	 * @param ?int $taxCategoryId Leaf expense category of the INSS and IRPF bills
	 * @param int $paymentBusinessDays Business days (Mon-Fri except national holidays) after the first day of the payment month
	 * @param int $frraPaymentMonth Month (1..12) in which the FRRA is paid
	 * @throws DomainException with a stable error code
	 */
	public function __construct(
		public ?int $inssContactId = null,
		public ?int $irpfContactId = null,
		public ?int $productionCategoryId = null,
		public ?int $frraCategoryId = null,
		public ?int $taxCategoryId = null,
		public int $paymentBusinessDays = 5,
		public int $frraPaymentMonth = 12,
		string $country = 'BR',
		string $productionPrefix = 'PDC_',
		string $frraPrefix = 'FRRA_',
		string $inssPrefix = 'INSS_',
		string $irpfPrefix = 'IRRF_',
	) {
		foreach ([$inssContactId, $irpfContactId] as $id) {
			if ($id !== null && $id < 1) {
				throw new DomainException('invalid_publication_contact');
			}
		}
		foreach ([$productionCategoryId, $frraCategoryId, $taxCategoryId] as $id) {
			if ($id !== null && $id < 1) {
				throw new DomainException('invalid_publication_category');
			}
		}
		if ($paymentBusinessDays < 0 || $paymentBusinessDays > 22) {
			throw new DomainException('invalid_payment_business_days');
		}
		if ($frraPaymentMonth < 1 || $frraPaymentMonth > 12) {
			throw new DomainException('invalid_frra_payment_month');
		}
		$country = strtoupper(trim($country));
		if (preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
			throw new DomainException('invalid_country');
		}
		$this->country = $country;
		$prefixes = [];
		foreach ([$productionPrefix, $frraPrefix, $inssPrefix, $irpfPrefix] as $prefix) {
			$prefix = strtoupper(trim($prefix));
			if (preg_match(self::PREFIX, $prefix) !== 1) {
				throw new DomainException('invalid_bill_prefix');
			}
			$prefixes[] = $prefix;
		}
		// Distinct prefixes keep each kind of bill in its own number space.
		if (count(array_unique($prefixes)) !== 4) {
			throw new DomainException('invalid_bill_prefix');
		}
		[$this->productionPrefix, $this->frraPrefix, $this->inssPrefix, $this->irpfPrefix] = $prefixes;
	}

	/**
	 * @return array{inssContactId: ?int, irpfContactId: ?int, productionCategoryId: ?int, frraCategoryId: ?int,
	 *     taxCategoryId: ?int, paymentBusinessDays: int, frraPaymentMonth: int, country: string,
	 *     productionPrefix: string, frraPrefix: string, inssPrefix: string, irpfPrefix: string}
	 */
	public function toArray(): array {
		return [
			'inssContactId' => $this->inssContactId,
			'irpfContactId' => $this->irpfContactId,
			'productionCategoryId' => $this->productionCategoryId,
			'frraCategoryId' => $this->frraCategoryId,
			'taxCategoryId' => $this->taxCategoryId,
			'paymentBusinessDays' => $this->paymentBusinessDays,
			'frraPaymentMonth' => $this->frraPaymentMonth,
			'country' => $this->country,
			'productionPrefix' => $this->productionPrefix,
			'frraPrefix' => $this->frraPrefix,
			'inssPrefix' => $this->inssPrefix,
			'irpfPrefix' => $this->irpfPrefix,
		];
	}
}
