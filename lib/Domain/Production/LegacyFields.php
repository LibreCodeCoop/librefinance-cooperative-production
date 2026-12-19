<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Production;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\Decimal;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\Competence;

/**
 * Entry adjustments of the legacy ETL kept in LibreFinance core custom fields
 * (written there by the data import; read through FinanceApi::customFieldValues)
 * and turned into default overrides of the classifier. The field keys are the
 * ones the import creates; see docs/CALCULATION.md, "Adjustments kept in core
 * custom fields".
 *
 * Precedence, per field: an explicit module override (lfcp_overrides) wins;
 * else the custom field value; else nothing. Every applied adjustment carries
 * its source (SOURCE_OVERRIDE or SOURCE_CUSTOM_FIELD), so the calculation
 * memory shows where it came from.
 *
 * Values that cannot be read safely are issues: they block the month only
 * when the entry is read for it (an invalid month, discount or treatment) or
 * when its customer is needed (an unknown, ambiguous or sector-qualified
 * customer tax id), never silently ignored.
 */
final class LegacyFields {
	/** Financial competence 'YYYY-MM' of the entry (invoice, bill, journal). */
	public const COMPETENCE = 'transaction_of_month';
	/** Fixed administrative discount percent of a customer receipt (invoice). */
	public const DISCOUNT = 'discount_percentage';
	/** Production treatment select (invoice, bill, journal); see TREATMENTS. */
	public const TREATMENT = 'production_treatment';
	/** Tax id (CNPJ or CPF) of the contract customer of the entry (invoice, bill, journal). */
	public const CUSTOMER = 'customer_cnpj';
	/** Legacy sector of the customer: with a customer it named another customer identity. */
	public const SECTOR = 'sector';
	/** Legacy "archived" flag, superseded by the treatment selector when that is filled. */
	public const ARCHIVE = 'archive';
	public const KEYS = [self::COMPETENCE, self::DISCOUNT, self::TREATMENT, self::CUSTOMER, self::SECTOR, self::ARCHIVE];
	/** Core entity kinds whose fields are read: documents by their kind, journals for their cash events. */
	public const ENTITY_KINDS = ['invoice', 'bill', 'journal'];

	public const SOURCE_OVERRIDE = 'override';
	public const SOURCE_CUSTOM_FIELD = 'custom_field';
	/** Classifier override fields, in the order the memory lists them. */
	public const FIELDS = ['competence', 'discountPercent', 'treatment', 'customerContactId'];

	/** Option label (lower case, trimmed) → treatment (null: automatic, when received). */
	private const TREATMENTS = [
		'automático (quando recebido)' => null,
		'incluir mesmo sem pagamento' => 'include_pending',
		'ignorar na produção' => 'ignore',
	];

	/**
	 * The default override of one core entity from its custom field values.
	 *
	 * @param string $entity reference of the entity, e.g. 'invoice:12' or 'journal:7'
	 * @param array<string, mixed> $values field key → value
	 * @return array{competence: ?string, discountPercent: ?string, treatment: ?string, customerTaxId: ?string,
	 *     customerSector: ?string, issues: list<array{code: string, reference: string}>}
	 */
	public static function defaults(string $entity, array $values): array {
		$out = ['competence' => null, 'discountPercent' => null, 'treatment' => null, 'customerTaxId' => null,
			'customerSector' => null, 'issues' => []];
		$month = self::text($values[self::COMPETENCE] ?? null);
		if ($month !== null) {
			try {
				$out['competence'] = Competence::parse($month);
			} catch (DomainException) {
				$out['issues'][] = ['code' => 'invalid_custom_field_value', 'reference' => $entity . '|' . self::COMPETENCE];
			}
		}
		$discount = $values[self::DISCOUNT] ?? null;
		if ($discount !== null && $discount !== '') {
			$percent = self::percent($discount);
			if ($percent === false) {
				$out['issues'][] = ['code' => 'invalid_custom_field_value', 'reference' => $entity . '|' . self::DISCOUNT];
			} else {
				$out['discountPercent'] = $percent;
			}
		}
		$label = self::text($values[self::TREATMENT] ?? null);
		if ($label !== null) {
			$key = mb_strtolower($label);
			if (array_key_exists($key, self::TREATMENTS)) {
				$out['treatment'] = self::TREATMENTS[$key];
			} else {
				$out['issues'][] = ['code' => 'unknown_production_treatment', 'reference' => $entity];
			}
		} elseif (in_array($values[self::ARCHIVE] ?? null, [true, 1, '1', 'sim', 'Sim'], true)) {
			// Legacy: without a treatment, an archived entry never counts.
			$out['treatment'] = 'ignore';
		}
		$customer = self::text($values[self::CUSTOMER] ?? null);
		if ($customer !== null) {
			$normalized = self::taxId($customer);
			if ($normalized === null) {
				$out['issues'][] = ['code' => 'invalid_custom_field_value', 'reference' => $entity . '|' . self::CUSTOMER];
			} else {
				$out['customerTaxId'] = $normalized;
				$out['customerSector'] = self::text($values[self::SECTOR] ?? null);
			}
		}
		return $out;
	}

	/**
	 * Merge the explicit overrides with the custom field defaults, field by
	 * field (explicit first), resolving the customer tax id to a contact.
	 *
	 * @param array<string, array{competence: ?string, discountPercent: ?string, treatment: ?string, customerContactId: ?int}> $explicit
	 * @param array<string, array{entity: string, competence: ?string, discountPercent: ?string, treatment: ?string,
	 *     customerTaxId: ?string, customerSector: ?string, issues: list<array{code: string, reference: string}>}> $defaults
	 * @param array<string, list<int>> $contacts normalized tax id → contact ids
	 * @return array<string, array<string, mixed>> classifier overrides with 'sources', 'values', 'issues'
	 *     and 'customerIssue'
	 */
	public static function merge(array $explicit, array $defaults, array $contacts): array {
		$merged = [];
		foreach ($explicit as $key => $override) {
			$merged[$key] = $override;
			$merged[$key]['sources'] = [];
			foreach (self::FIELDS as $field) {
				if (($override[$field] ?? null) !== null) {
					$merged[$key]['sources'][$field] = self::SOURCE_OVERRIDE;
				}
			}
		}
		foreach ($defaults as $key => $default) {
			$entry = $merged[$key] ?? ['competence' => null, 'discountPercent' => null, 'treatment' => null,
				'customerContactId' => null, 'sources' => []];
			$customer = null;
			$customerIssue = null;
			if ($default['customerTaxId'] !== null) {
				$reference = $default['entity'] . '|' . $default['customerTaxId'];
				$ids = $contacts[$default['customerTaxId']] ?? [];
				if ($default['customerSector'] !== null) {
					$customerIssue = ['code' => 'customer_sector_unresolved', 'reference' => $reference . '|' . $default['customerSector']];
				} elseif ($ids === []) {
					$customerIssue = ['code' => 'customer_cnpj_unknown', 'reference' => $reference];
				} elseif (count($ids) > 1) {
					$customerIssue = ['code' => 'customer_cnpj_ambiguous', 'reference' => $reference];
				} else {
					$customer = $ids[0];
				}
			}
			foreach (['competence' => $default['competence'], 'discountPercent' => $default['discountPercent'],
				'treatment' => $default['treatment'], 'customerContactId' => $customer] as $field => $value) {
				if ($entry[$field] === null && $value !== null) {
					$entry[$field] = $value;
					$entry['sources'][$field] = self::SOURCE_CUSTOM_FIELD;
				}
			}
			if ($customerIssue !== null && $entry['customerContactId'] === null) {
				$entry['customerIssue'] = $customerIssue;
			}
			if ($default['issues'] !== []) {
				$entry['issues'] = $default['issues'];
			}
			if (!isset($merged[$key]) && $entry['sources'] === [] && !isset($entry['customerIssue'])
				&& !isset($entry['issues'])) {
				continue;
			}
			$merged[$key] = $entry;
		}
		ksort($merged, SORT_STRING);
		return $merged;
	}

	/**
	 * Adjustments applied to a line: each override field of its entities, with
	 * source and value, entities in the order given.
	 *
	 * @param list<string> $keys override keys of the line's entities
	 * @param array<string, array<string, mixed>> $overrides merged overrides
	 * @return list<array{entity: string, field: string, source: string, value: string|int}>
	 */
	public static function adjustments(array $keys, array $overrides): array {
		$out = [];
		foreach ($keys as $key) {
			$override = $overrides[$key] ?? null;
			if ($override === null) {
				continue;
			}
			foreach (self::FIELDS as $field) {
				$source = $override['sources'][$field] ?? null;
				if ($source !== null && $override[$field] !== null) {
					$out[] = ['entity' => $key, 'field' => $field, 'source' => $source, 'value' => $override[$field]];
				}
			}
		}
		return $out;
	}

	/** Tax id with punctuation and spaces removed, upper case; null when not [0-9A-Z]{11,14}. */
	public static function taxId(string $value): ?string {
		$normalized = strtoupper(preg_replace('/[\s.\-\/]/', '', $value) ?? '');
		return preg_match('/^[0-9A-Z]{11,14}$/D', $normalized) ? $normalized : null;
	}

	private static function text(mixed $value): ?string {
		if (!is_string($value)) {
			return null;
		}
		$value = trim($value);
		return $value === '' ? null : $value;
	}

	/** Canonical percent in (0, 100], null for zero (no discount), false when invalid. */
	private static function percent(mixed $value): string|false|null {
		if (is_int($value)) {
			$value = (string)$value;
		}
		if (!is_string($value)) {
			return false;
		}
		$canonical = Decimal::canonical(str_replace(',', '.', trim($value)));
		if ($canonical === null || !preg_match('/^[0-9]{1,3}(\.[0-9]{1,6})?$/D', $canonical)
			|| bccomp($canonical, '100', 6) > 0) {
			return false;
		}
		return bccomp($canonical, '0', 6) === 0 ? null : $canonical;
	}
}
