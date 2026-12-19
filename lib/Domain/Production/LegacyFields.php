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
 * (set by a data import or by hand; journal fields are read when present;
 * read through FinanceApi::customFieldValues)
 * and turned into default overrides of the classifier. The field keys are the
 * ones the legacy uses; see docs/CALCULATION.md, "Adjustments kept in core
 * custom fields".
 *
 * Precedence, per field: an explicit module override (lfcp_overrides) wins;
 * else the entry's own custom field value; else, for a payment of a document,
 * the document's custom field value (a payment inherits its document's
 * fields, as the legacy counts a document's payments by the document's
 * values) unless the document's explicit override sets that field; else
 * nothing. The competence of a payment thus follows: its explicit override,
 * its journal's custom field, its document's explicit override (applied by
 * the classifier), its document's custom field, its booking month. The
 * discount and the customer of a document's money are the document's only
 * (the classifier neither applies nor lists a payment's own). Every
 * applied adjustment carries its source
 * (SOURCE_OVERRIDE, SOURCE_CUSTOM_FIELD or SOURCE_DOCUMENT_CUSTOM_FIELD; a
 * customer resolved through the workspace's sector contacts
 * SOURCE_SECTOR_MAPPING or SOURCE_DOCUMENT_SECTOR_MAPPING), so the
 * calculation memory shows where it came from. A custom field `ignore`
 * is kept even when the explicit override only acknowledges a duplicate
 * (`distinct`): clearing a custom field value is done by editing the core
 * field.
 *
 * Values that cannot be read safely are issues: they block the month only
 * when the entry is read for it (an invalid month, discount or treatment) or
 * when its customer is needed (an unknown, ambiguous or sector-qualified
 * customer tax id), never silently ignored. A tax id with a sector names the
 * legacy customer `<tax id>|<sector>`: it resolves only through the
 * workspace's sector contacts (lfcp_sector_contacts), never through the
 * contacts of the tax id.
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
	/** A document payment's adjustment inherited from the document's custom field. */
	public const SOURCE_DOCUMENT_CUSTOM_FIELD = 'document_custom_field';
	/** The entry's customer_cnpj + sector resolved through the workspace's sector contacts. */
	public const SOURCE_SECTOR_MAPPING = 'sector_mapping';
	/** A document payment's customer inherited from the document's customer_cnpj + sector, through the sector contacts. */
	public const SOURCE_DOCUMENT_SECTOR_MAPPING = 'document_sector_mapping';
	/** Sources of a payment's values inherited from its document. */
	public const INHERITED_SOURCES = [self::SOURCE_DOCUMENT_CUSTOM_FIELD, self::SOURCE_DOCUMENT_SECTOR_MAPPING];
	/** Longest sector of a sector contact, in characters. */
	public const SECTOR_MAX_LENGTH = 120;
	/** Classifier override fields, in the order the memory lists them. */
	public const FIELDS = ['competence', 'discountPercent', 'treatment', 'customerContactId'];

	/** Option label or option key (lower case, trimmed) → treatment (null: automatic, when received). */
	private const TREATMENTS = [
		'automático (quando recebido)' => null,
		'incluir mesmo sem pagamento' => 'include_pending',
		'ignorar na produção' => 'ignore',
		'automatico' => null,
		'incluir_pendente' => 'include_pending',
		'ignorar' => 'ignore',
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
	 * field: explicit first, then the entry's own custom field ($defaults),
	 * then the document's custom field inherited by its payments ($inherited),
	 * resolving the customer tax id to a contact (with a sector: through the
	 * sector contacts $sectors only, source SOURCE_SECTOR_MAPPING or, inherited,
	 * SOURCE_DOCUMENT_SECTOR_MAPPING). The customer comes from the
	 * first layer naming a tax id (an unknown one is an issue, never replaced
	 * by the next layer's). A custom field `ignore` wins over an explicit
	 * `distinct`, which only acknowledges a duplicate pairing.
	 *
	 * @param array<string, array{competence: ?string, discountPercent: ?string, treatment: ?string, customerContactId: ?int}> $explicit
	 * @param array<string, array{entity: string, competence: ?string, discountPercent: ?string, treatment: ?string,
	 *     customerTaxId: ?string, customerSector: ?string, issues: list<array{code: string, reference: string}>}> $defaults
	 * @param array<string, list<int>> $contacts normalized tax id → contact ids
	 * @param array<string, array{entity: string, competence: ?string, discountPercent: ?string, treatment: ?string,
	 *     customerTaxId: ?string, customerSector: ?string, issues: list<array{code: string, reference: string}>}> $inherited
	 *     document defaults of the payments ('event:<eventKey>')
	 * @param array<string, array<string, int>> $sectors sector contacts: normalized tax id → normalized sector → contact id
	 * @return array<string, array<string, mixed>> classifier overrides with 'sources', 'values', 'issues'
	 *     and 'customerIssue'
	 */
	public static function merge(array $explicit, array $defaults, array $contacts, array $inherited = [],
		array $sectors = []): array {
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
		$keys = array_keys($defaults + $inherited);
		foreach ($keys as $key) {
			$layers = [];
			if (isset($defaults[$key])) {
				$layers[] = [$defaults[$key], self::SOURCE_CUSTOM_FIELD];
			}
			if (isset($inherited[$key])) {
				$layers[] = [$inherited[$key], self::SOURCE_DOCUMENT_CUSTOM_FIELD];
			}
			$entry = $merged[$key] ?? ['competence' => null, 'discountPercent' => null, 'treatment' => null,
				'customerContactId' => null, 'sources' => []];
			$values = ['competence' => [], 'discountPercent' => [], 'treatment' => [], 'customerContactId' => []];
			$customerIssue = null;
			$issues = [];
			$customerDecided = false;
			foreach ($layers as [$default, $source]) {
				foreach (['competence', 'discountPercent', 'treatment'] as $field) {
					if ($default[$field] !== null) {
						$values[$field][] = [$default[$field], $source];
					}
				}
				if (!$customerDecided && $default['customerTaxId'] !== null) {
					$customerDecided = true;
					[$customer, $customerIssue, $bySector] = self::customer($default, $contacts, $sectors);
					if ($customer !== null) {
						$values['customerContactId'][] = [$customer, !$bySector ? $source
							: ($source === self::SOURCE_CUSTOM_FIELD ? self::SOURCE_SECTOR_MAPPING : self::SOURCE_DOCUMENT_SECTOR_MAPPING)];
					}
				}
				foreach ($default['issues'] as $issue) {
					$issues[$issue['code'] . '|' . $issue['reference']] = $issue;
				}
			}
			foreach ($values as $field => $candidates) {
				if ($entry[$field] === null && $candidates !== []) {
					[$entry[$field], $entry['sources'][$field]] = $candidates[0];
				}
			}
			if ($entry['treatment'] === 'distinct' && ($values['treatment'][0][0] ?? null) === 'ignore') {
				// "distinct" only acknowledges a duplicate pairing; it never counts an ignored entry.
				[$entry['treatment'], $entry['sources']['treatment']] = $values['treatment'][0];
			}
			if ($customerIssue !== null && $entry['customerContactId'] === null) {
				$entry['customerIssue'] = $customerIssue;
			}
			if ($issues !== []) {
				$entry['issues'] = array_values($issues);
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
	 * Competences too far from the entry's own month to be read by the runs
	 * of that competence (reads are limited to $window months around the
	 * revenue month): blocker competence_out_of_window (reference: the
	 * override key) in every run that reads the entry. Checked: a custom
	 * field competence (own or inherited), until an explicit override of the
	 * entry sets the competence; and, for a payment without a competence of
	 * its own, the competence of its document, explicit or not (the payment
	 * counts in it). An entry's own explicit competence is not checked here:
	 * an override for a month whose entry is not read blocks that month
	 * (override_outside_window).
	 *
	 * @param array<string, array<string, mixed>> $merged merged overrides
	 * @param array<string, string> $ownMonths override key → entry's own month (booking or due month)
	 * @param array<string, string> $documentOf 'event:<eventKey>' of a document payment → 'document:<id>'
	 * @return list<array{code: string, reference: string}>
	 */
	public static function outOfWindow(array $merged, array $ownMonths, int $window, array $documentOf = []): array {
		ksort($ownMonths, SORT_STRING);
		$out = [];
		foreach ($ownMonths as $key => $own) {
			$entry = $merged[$key] ?? null;
			$month = $entry['competence'] ?? null;
			if ($month !== null && ($entry['sources']['competence'] ?? null) === self::SOURCE_OVERRIDE) {
				continue;
			}
			if ($month === null && isset($documentOf[$key])) {
				$month = $merged[$documentOf[$key]]['competence'] ?? null;
			}
			if ($month !== null && abs(self::monthIndex((string)$month) - self::monthIndex($own)) > $window) {
				$out[] = ['code' => 'competence_out_of_window', 'reference' => (string)$key];
			}
		}
		return $out;
	}

	/**
	 * @param array{entity: string, customerTaxId: ?string, customerSector: ?string} $default
	 * @param array<string, list<int>> $contacts
	 * @param array<string, array<string, int>> $sectors
	 * @return array{0: ?int, 1: ?array{code: string, reference: string}, 2: bool} contact id, else the issue;
	 *     whether the sector contacts resolved it
	 */
	private static function customer(array $default, array $contacts, array $sectors): array {
		// The reference names the field, never the tax id itself.
		$taxId = (string)$default['customerTaxId'];
		if ($default['customerSector'] !== null) {
			$sector = self::sector($default['customerSector']);
			$mapped = $sector === null ? null : ($sectors[$taxId][$sector] ?? null);
			if ($mapped !== null) {
				return [$mapped, null, true];
			}
			return [null, ['code' => 'customer_sector_unresolved', 'reference' => $default['entity'] . '|' . self::SECTOR], false];
		}
		$ids = $contacts[$taxId] ?? [];
		if ($ids === []) {
			return [null, ['code' => 'customer_cnpj_unknown', 'reference' => $default['entity'] . '|' . self::CUSTOMER], false];
		}
		if (count($ids) > 1) {
			return [null, ['code' => 'customer_cnpj_ambiguous', 'reference' => $default['entity'] . '|' . self::CUSTOMER], false];
		}
		return [$ids[0], null, false];
	}

	/**
	 * Sector as the legacy keyed it: trimmed, lower case. Null when empty,
	 * longer than $maxLength characters or with control characters.
	 */
	public static function sector(string $value, int $maxLength = self::SECTOR_MAX_LENGTH): ?string {
		$value = mb_strtolower(trim($value), 'UTF-8');
		if ($value === '' || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $maxLength
			|| preg_match('/[\x00-\x1F\x7F]/', $value)) {
			return null;
		}
		return $value;
	}

	/**
	 * The sector contacts an entry read for a run names (customer tax id with a
	 * sector, own or inherited), as 'taxId|sector' → contact id, sorted: part
	 * of the run's input hash, so a changed mapping is seen at approval.
	 *
	 * @param list<array{customerTaxId: ?string, customerSector: ?string}> $defaults
	 * @param array<string, array<string, int>> $sectors
	 * @return array<string, int>
	 */
	public static function sectorContactsUsed(array $defaults, array $sectors): array {
		$used = [];
		foreach ($defaults as $default) {
			if ($default['customerTaxId'] === null || $default['customerSector'] === null) {
				continue;
			}
			$sector = self::sector($default['customerSector']);
			$contact = $sector === null ? null : ($sectors[$default['customerTaxId']][$sector] ?? null);
			if ($contact !== null) {
				$used[$default['customerTaxId'] . '|' . $sector] = $contact;
			}
		}
		ksort($used, SORT_STRING);
		return $used;
	}

	private static function monthIndex(string $month): int {
		[$year, $number] = array_map('intval', explode('-', $month));
		return $year * 12 + $number - 1;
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
