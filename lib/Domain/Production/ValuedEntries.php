<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Production;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\Decimal;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;

/**
 * Validation of a batch of valued production entries posted by a source app
 * (see docs/PRODUCTION-ENTRIES.md). Pure: no database, no LibreFinance reads.
 * Every entry is checked before anything is returned; any invalid entry
 * refuses the whole batch with the list of errors (row = position of the
 * entry in the list, from 1; column = field name).
 *
 * Normalized entry: externalKey, memberId, contactId, contractRef (null when
 * absent), units (canonical decimal string), unitsKind, amountCents,
 * evidenceRef (null when absent).
 */
final class ValuedEntries {
	public const MAX_ENTRIES = 20000;
	/** Size of the JSON entries, as a guard against oversized bodies. */
	public const MAX_BYTES = 5 * 1024 * 1024;
	public const UNITS_KINDS = ['hours', 'shifts', 'units'];
	/** 10^12 cents per entry: far above any real shift and below the bigint limits of every database. */
	public const MAX_AMOUNT_CENTS = 1000000000000;
	private const FIELDS = ['externalKey', 'memberId', 'contactId', 'contractRef', 'units', 'unitsKind', 'amountCents',
		'evidenceRef'];

	/**
	 * @param mixed $source short lowercase name of the source app
	 * @param mixed $entries list of entry objects
	 * @return array{source: string, entries: list<array{externalKey: string, memberId: int, contactId: int,
	 *     contractRef: ?string, units: string, unitsKind: string, amountCents: int, evidenceRef: ?string}>}
	 * @throws DomainException invalid_source, entries_required, too_many_entries, payload_too_large
	 * @throws ImportErrors invalid_import with the rejected entries
	 */
	public static function parse(mixed $source, mixed $entries): array {
		if (!is_string($source) || !preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/D', $source)) {
			throw new DomainException('invalid_source');
		}
		if (!is_array($entries) || $entries === [] || !array_is_list($entries)) {
			throw new DomainException('entries_required');
		}
		if (count($entries) > self::MAX_ENTRIES) {
			throw new DomainException('too_many_entries');
		}
		if (strlen(json_encode($entries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '') > self::MAX_BYTES) {
			throw new DomainException('payload_too_large');
		}
		$errors = [];
		$out = [];
		$seen = [];
		foreach ($entries as $i => $entry) {
			$row = $i + 1;
			if (!is_array($entry) || ($entry !== [] && array_is_list($entry))) {
				$errors[] = ['row' => $row, 'column' => null, 'code' => 'invalid_entry'];
				continue;
			}
			$rowErrors = [];
			foreach (array_keys($entry) as $field) {
				if (!in_array($field, self::FIELDS, true)) {
					$rowErrors[] = ['row' => $row, 'column' => (string)$field, 'code' => 'unknown_field'];
				}
			}
			$key = $entry['externalKey'] ?? null;
			if (!is_string($key) || !preg_match('/^[\x21-\x7E]{1,128}$/D', $key)) {
				$rowErrors[] = ['row' => $row, 'column' => 'externalKey', 'code' => 'invalid_external_key'];
				$key = null;
			} elseif (isset($seen[$key])) {
				$rowErrors[] = ['row' => $row, 'column' => 'externalKey', 'code' => 'duplicate_external_key',
					'reference' => (string)$seen[$key]];
			} else {
				$seen[$key] = $row;
			}
			foreach (['memberId' => 'invalid_member_id', 'contactId' => 'invalid_contact_id'] as $field => $code) {
				if (!is_int($entry[$field] ?? null) || $entry[$field] < 1) {
					$rowErrors[] = ['row' => $row, 'column' => $field, 'code' => $code];
				}
			}
			$contractRef = self::reference($entry['contractRef'] ?? null, 80);
			if ($contractRef === false) {
				$rowErrors[] = ['row' => $row, 'column' => 'contractRef', 'code' => 'invalid_contract_ref'];
			}
			$evidenceRef = self::reference($entry['evidenceRef'] ?? null, 120);
			if ($evidenceRef === false) {
				$rowErrors[] = ['row' => $row, 'column' => 'evidenceRef', 'code' => 'invalid_evidence_ref'];
			}
			$units = is_string($entry['units'] ?? null) ? Decimal::canonical($entry['units']) : null;
			if ($units === null || !preg_match('/^[0-9]{1,9}(\.[0-9]{1,6})?$/D', $units)) {
				$rowErrors[] = ['row' => $row, 'column' => 'units', 'code' => 'invalid_units'];
			}
			if (!in_array($entry['unitsKind'] ?? null, self::UNITS_KINDS, true)) {
				$rowErrors[] = ['row' => $row, 'column' => 'unitsKind', 'code' => 'invalid_units_kind'];
			}
			$amount = $entry['amountCents'] ?? null;
			if (!is_int($amount) || $amount < 0 || $amount > self::MAX_AMOUNT_CENTS) {
				$rowErrors[] = ['row' => $row, 'column' => 'amountCents', 'code' => 'invalid_amount'];
			}
			if ($rowErrors !== []) {
				array_push($errors, ...$rowErrors);
				continue;
			}
			$out[] = [
				'externalKey' => (string)$key,
				'memberId' => (int)$entry['memberId'],
				'contactId' => (int)$entry['contactId'],
				'contractRef' => $contractRef === false ? null : $contractRef,
				'units' => (string)$units,
				'unitsKind' => (string)$entry['unitsKind'],
				'amountCents' => (int)$amount,
				'evidenceRef' => $evidenceRef === false ? null : $evidenceRef,
			];
		}
		ImportErrors::throwIfAny($errors);
		return ['source' => $source, 'entries' => $out];
	}

	/**
	 * The fields that make an entry's content (what an identical replay must
	 * repeat), in a fixed order.
	 *
	 * @param array{memberId: int, contactId: int, contractRef: ?string, units: string, unitsKind: string,
	 *     amountCents: int, evidenceRef: ?string} $entry
	 * @return list<mixed>
	 */
	public static function content(array $entry): array {
		return [$entry['memberId'], $entry['contactId'], $entry['contractRef'], $entry['units'], $entry['unitsKind'],
			$entry['amountCents'], $entry['evidenceRef']];
	}

	/**
	 * Optional opaque reference: absent (null), or 1..$max characters of valid
	 * UTF-8 without control characters, kept as given. False when invalid.
	 */
	private static function reference(mixed $value, int $max): string|null|false {
		if ($value === null) {
			return null;
		}
		if (!is_string($value) || $value === '' || !mb_check_encoding($value, 'UTF-8')
			|| mb_strlen($value, 'UTF-8') > $max || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
			return false;
		}
		return $value;
	}
}
