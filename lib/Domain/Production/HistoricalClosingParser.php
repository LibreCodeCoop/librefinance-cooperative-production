<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Production;

use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\Competence;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\TaxId;

/**
 * Strict parser of already-closed competences from another system (format in
 * docs/HISTORICAL-CLOSINGS.md), as JSON closings or as a CSV with one row per
 * member and competence. No database access: members are resolved by the
 * service. Any error refuses the whole request; errors carry the row (CSV
 * record, header = 1; JSON member position from 1, 0 for the closing itself),
 * the column and the competence as reference.
 */
final class HistoricalClosingParser {
	public const MAX_BYTES = 5 * 1024 * 1024;
	public const MAX_CLOSINGS = 120;
	public const MAX_MEMBERS = 2000;
	private const MONEY = ['production', 'discounts', 'net', 'transfer', 'inss', 'irpf', 'capital', 'frra'];

	/** Normalized CSV header (lowercase, no accents, no spaces) → field. */
	private const COLUMNS = [
		'competencia' => 'competence', 'competence' => 'competence',
		'cooperado' => 'member', 'member' => 'member', 'memberid' => 'member', 'member_id' => 'member',
		'cpf' => 'member', 'taxid' => 'member', 'tax_id' => 'member',
		'plantoes' => 'shifts', 'shifts' => 'shifts',
		'horas' => 'hours', 'hours' => 'hours',
		'producao' => 'production', 'production' => 'production',
		'descontos' => 'discounts', 'discounts' => 'discounts',
		'liquido' => 'net', 'net' => 'net',
		'repasse' => 'transfer', 'transfer' => 'transfer',
		'inss' => 'inss', 'irpf' => 'irpf',
		'cotaparte' => 'capital', 'cota_parte' => 'capital', 'capital' => 'capital',
		'frra' => 'frra',
	];

	/**
	 * @param array<mixed> $closings JSON closings
	 * @return list<array{competence: string, externalKey: string, members: list<array<string, mixed>>, totals: array<string, int>, appropriations: list<array{identity: string, documentId: ?int, cents: int}>}>
	 * @throws ImportErrors
	 */
	public static function fromJson(array $closings): array {
		$errors = [];
		if (!array_is_list($closings) || $closings === [] || count($closings) > self::MAX_CLOSINGS) {
			throw new ImportErrors([['row' => 0, 'column' => 'closings', 'code' => 'invalid_closings']]);
		}
		$out = [];
		foreach ($closings as $closing) {
			if (!is_array($closing)) {
				throw new ImportErrors([['row' => 0, 'column' => 'closings', 'code' => 'invalid_closings']]);
			}
			$competence = self::competence($closing['competence'] ?? null);
			$reference = $competence ?? (is_string($closing['competence'] ?? null) ? $closing['competence'] : '');
			if ($competence === null) {
				$errors[] = ['row' => 0, 'column' => 'competence', 'code' => 'invalid_competence', 'reference' => $reference];
			}
			$key = $closing['externalKey'] ?? $competence;
			if (!is_string($key) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,63}$/D', $key)) {
				$errors[] = ['row' => 0, 'column' => 'externalKey', 'code' => 'invalid_external_key', 'reference' => $reference];
				$key = '';
			}
			$members = $closing['members'] ?? null;
			if (!is_array($members) || !array_is_list($members) || $members === [] || count($members) > self::MAX_MEMBERS) {
				$errors[] = ['row' => 0, 'column' => 'members', 'code' => 'invalid_members', 'reference' => $reference];
				continue;
			}
			$rows = [];
			foreach ($members as $i => $m) {
				$row = $i + 1;
				if (!is_array($m)) {
					$errors[] = ['row' => $row, 'column' => null, 'code' => 'invalid_member_row', 'reference' => $reference];
					continue;
				}
				$fields = [
					'member' => isset($m['memberId']) ? (is_int($m['memberId']) ? (string)$m['memberId'] : '-')
						: (is_string($m['taxId'] ?? null) ? $m['taxId'] : (isset($m['taxId']) ? '-' : null)),
					'memberKind' => isset($m['memberId']) ? 'id' : 'tax',
				];
				foreach (['hours', 'shifts', ...self::MONEY] as $f) {
					$fields[$f] = isset($m[$f]) ? self::scalar($m[$f]) : null;
				}
				$rows[] = self::row($row, $fields, $reference, $errors);
			}
			$totals = [];
			if (isset($closing['totals'])) {
				if (!is_array($closing['totals'])) {
					$errors[] = ['row' => 0, 'column' => 'totals', 'code' => 'invalid_totals', 'reference' => $reference];
				} else {
					foreach ($closing['totals'] as $field => $value) {
						$parsed = in_array($field, self::MONEY, true) ? self::money(self::scalar($value)) : null;
						if ($parsed === null) {
							$errors[] = ['row' => 0, 'column' => 'totals.' . (string)$field, 'code' => 'invalid_total', 'reference' => $reference];
							continue;
						}
						$totals[(string)$field] = $parsed;
					}
				}
			}
			$out[] = ['competence' => (string)$competence, 'externalKey' => $key, 'members' => $rows, 'totals' => $totals,
				'appropriations' => self::appropriations($closing['appropriations'] ?? [], $reference, $errors)];
		}
		return self::finish($out, $errors);
	}

	/**
	 * Optional receipts the closing already distributed, so later calculated
	 * runs never distribute them again: [{documentId: int, cents: int}] or
	 * [{eventKey: 'journal:<id>', cents: int}] (a standalone income journal:
	 * only those have an event identity in calculated runs),
	 * each identity at most once, cents a positive integer.
	 *
	 * @param list<array<string, mixed>> $errors
	 * @return list<array{identity: string, documentId: ?int, cents: int}>
	 */
	private static function appropriations(mixed $value, string $reference, array &$errors): array {
		if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_MEMBERS) {
			$errors[] = ['row' => 0, 'column' => 'appropriations', 'code' => 'invalid_appropriations', 'reference' => $reference];
			return [];
		}
		$out = [];
		foreach ($value as $i => $a) {
			$row = $i + 1;
			$documentId = is_array($a) ? ($a['documentId'] ?? null) : null;
			$eventKey = is_array($a) ? ($a['eventKey'] ?? null) : null;
			$identity = null;
			if (is_int($documentId) && $documentId > 0 && $eventKey === null) {
				$identity = 'document:' . $documentId;
			} elseif ($documentId === null && is_string($eventKey) && preg_match('/^journal:[1-9][0-9]{0,18}$/D', $eventKey)) {
				$identity = 'event:' . $eventKey;
			}
			if ($identity === null) {
				$errors[] = ['row' => $row, 'column' => 'appropriations', 'code' => 'invalid_appropriation', 'reference' => $reference];
				continue;
			}
			$cents = $a['cents'] ?? null;
			if (!is_int($cents) || $cents <= 0) {
				$errors[] = ['row' => $row, 'column' => 'appropriations.cents', 'code' => 'invalid_amount', 'reference' => $reference];
				continue;
			}
			if (isset($out[$identity])) {
				$errors[] = ['row' => $row, 'column' => 'appropriations', 'code' => 'duplicate_appropriation', 'reference' => $reference];
				continue;
			}
			$out[$identity] = ['identity' => $identity, 'documentId' => $identity === 'document:' . $documentId ? $documentId : null,
				'cents' => $cents];
		}
		ksort($out, SORT_STRING);
		return array_values($out);
	}

	/** JSON money and hours: integers, floats or strings only (never booleans); "\0" never parses. */
	private static function scalar(mixed $value): string {
		return is_int($value) || is_float($value) || is_string($value) ? (string)$value : "\0";
	}

	/**
	 * @param ?string $competence the competence of every row when the file has no competence column
	 * @return list<array{competence: string, externalKey: string, members: list<array<string, mixed>>, totals: array<string, int>, appropriations: list<array{identity: string, documentId: ?int, cents: int}>}>
	 * @throws ImportErrors
	 */
	public static function fromCsv(string $csv, ?string $competence, ?string $externalKey): array {
		if (strlen($csv) > self::MAX_BYTES) {
			throw new ImportErrors([['row' => 0, 'column' => null, 'code' => 'file_too_large']]);
		}
		if (str_starts_with($csv, "\xEF\xBB\xBF")) {
			$csv = substr($csv, 3);
		}
		if (!mb_check_encoding($csv, 'UTF-8')) {
			throw new ImportErrors([['row' => 0, 'column' => null, 'code' => 'invalid_encoding']]);
		}
		$records = preg_split('/\r\n|\n|\r/', $csv) ?: [];
		$header = $records[0] ?? '';
		if (trim($header) === '') {
			throw new ImportErrors([['row' => 1, 'column' => null, 'code' => 'missing_header']]);
		}
		$delimiter = substr_count($header, ';') > 0 ? ';' : (substr_count($header, "\t") > 0 ? "\t" : ',');
		$columns = [];
		foreach (str_getcsv($header, $delimiter, '"', '') as $index => $name) {
			$field = self::COLUMNS[self::normalize($name)] ?? null;
			if ($field === null || in_array($field, $columns, true)) {
				throw new ImportErrors([['row' => 1, 'column' => trim($name), 'code' => $field === null ? 'unknown_column' : 'duplicate_column']]);
			}
			$columns[$index] = $field;
		}
		$fixed = null;
		if (!in_array('competence', $columns, true)) {
			$fixed = self::competence($competence);
			if ($fixed === null) {
				throw new ImportErrors([['row' => 1, 'column' => 'competence', 'code' => 'missing_column']]);
			}
		}
		foreach (['member', 'hours', 'production', 'net'] as $required) {
			if (!in_array($required, $columns, true)) {
				throw new ImportErrors([['row' => 1, 'column' => $required, 'code' => 'missing_column']]);
			}
		}
		if ($externalKey !== null && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,63}$/D', $externalKey)) {
			throw new ImportErrors([['row' => 0, 'column' => 'externalKey', 'code' => 'invalid_external_key']]);
		}
		$errors = [];
		$byCompetence = [];
		$count = 0;
		foreach ($records as $i => $record) {
			if ($i === 0 || trim($record) === '') {
				continue;
			}
			$row = $i + 1;
			if (++$count > self::MAX_CLOSINGS * self::MAX_MEMBERS) {
				throw new ImportErrors([['row' => $row, 'column' => null, 'code' => 'too_many_rows']]);
			}
			$cells = str_getcsv($record, $delimiter, '"', '');
			if (count($cells) !== count($columns)) {
				$errors[] = ['row' => $row, 'column' => null, 'code' => 'column_count'];
				continue;
			}
			$fields = ['memberKind' => 'auto'];
			foreach ($columns as $index => $field) {
				$value = trim($cells[$index]);
				$fields[$field] = $value === '' ? null : $value;
			}
			$rowCompetence = $fixed ?? self::competence($fields['competence'] ?? null);
			if ($rowCompetence === null) {
				$errors[] = ['row' => $row, 'column' => 'competence', 'code' => 'invalid_competence'];
				continue;
			}
			$byCompetence[$rowCompetence][] = self::row($row, $fields, $rowCompetence, $errors);
		}
		if ($byCompetence === [] && $errors === []) {
			throw new ImportErrors([['row' => 2, 'column' => null, 'code' => 'no_rows']]);
		}
		if (count($byCompetence) > self::MAX_CLOSINGS) {
			throw new ImportErrors([['row' => 0, 'column' => 'competence', 'code' => 'invalid_closings']]);
		}
		ksort($byCompetence);
		$out = [];
		foreach ($byCompetence as $c => $rows) {
			if (count($rows) > self::MAX_MEMBERS) {
				$errors[] = ['row' => 0, 'column' => 'member', 'code' => 'invalid_members', 'reference' => $c];
			}
			$out[] = ['competence' => $c, 'externalKey' => $externalKey ?? $c, 'members' => $rows, 'totals' => [],
				'appropriations' => []];
		}
		return self::finish($out, $errors);
	}

	/**
	 * Money as integer cents: optional minus, digits with an optional decimal
	 * separator ('.' or ',') and at most two decimals; thousands separators
	 * only together with the other decimal separator (1.234,56 or 1,234.56).
	 * A single separator followed by three digits (1.234) is ambiguous.
	 */
	public static function money(string $value): ?int {
		$value = trim($value);
		if (!preg_match('/^(-?)([0-9][0-9.,]*)$/D', $value, $m)) {
			return null;
		}
		$number = $m[2];
		$dot = strrpos($number, '.');
		$comma = strrpos($number, ',');
		if ($dot !== false && $comma !== false) {
			$decimal = $dot > $comma ? '.' : ',';
			$thousands = $decimal === '.' ? ',' : '.';
			[$whole, $fraction] = explode($decimal, $number, 2) + [1 => ''];
			if (str_contains($fraction, $thousands) || str_contains($fraction, $decimal)
				|| !preg_match('/^[0-9]{1,3}(' . preg_quote($thousands, '/') . '[0-9]{3})+$/D', $whole)) {
				return null;
			}
			$whole = str_replace($thousands, '', $whole);
		} elseif ($dot !== false || $comma !== false) {
			$decimal = $dot !== false ? '.' : ',';
			if (substr_count($number, $decimal) > 1) {
				return null;
			}
			[$whole, $fraction] = explode($decimal, $number, 2);
		} else {
			$whole = $number;
			$fraction = '';
		}
		if (!preg_match('/^[0-9]+$/D', $whole) || !preg_match('/^[0-9]{0,2}$/D', $fraction)
			|| ($fraction === '' && ($dot !== false || $comma !== false)) || strlen($whole) > 15) {
			return null;
		}
		$cents = (int)$whole * 100 + (int)str_pad($fraction, 2, '0');
		return $m[1] === '-' ? -$cents : $cents;
	}

	/** Hours as seconds: decimal hours (160, 160.5, 160,5) or h:mm[:ss]. */
	public static function seconds(string $value): ?int {
		$value = trim($value);
		if (preg_match('/^([0-9]{1,6}):([0-5][0-9])(?::([0-5][0-9]))?$/D', $value, $m)) {
			return (int)$m[1] * 3600 + (int)$m[2] * 60 + (int)($m[3] ?? 0);
		}
		if (!preg_match('/^([0-9]{1,6})(?:[.,]([0-9]{1,6}))?$/D', $value, $m)) {
			return null;
		}
		$fraction = str_pad($m[2] ?? '', 6, '0');
		// 3600 × fraction / 10^6, rounded half up.
		return (int)$m[1] * 3600 + intdiv((int)$fraction * 3600 + 500000, 1000000);
	}

	/**
	 * @param array<string, ?string> $f
	 * @param list<array<string, mixed>> $errors
	 * @return array<string, mixed>
	 */
	private static function row(int $row, array $f, string $reference, array &$errors): array {
		$error = static function (string $column, string $code) use ($row, $reference, &$errors): void {
			$errors[] = ['row' => $row, 'column' => $column, 'code' => $code, 'reference' => $reference];
		};
		$memberId = null;
		$taxId = null;
		$member = $f['member'] ?? null;
		if ($member === null || $member === '') {
			$error('member', 'missing_member');
		} elseif ($f['memberKind'] === 'id' || ($f['memberKind'] === 'auto' && preg_match('/^[1-9][0-9]{0,9}$/D', $member))) {
			if (preg_match('/^[1-9][0-9]{0,17}$/D', $member)) {
				$memberId = (int)$member;
			} else {
				$error('member', 'invalid_member');
			}
		} elseif (TaxId::isValid($member)) {
			$taxId = TaxId::parse($member)->digits;
		} else {
			$error('member', 'invalid_tax_id');
		}
		$seconds = $f['hours'] === null ? null : self::seconds($f['hours']);
		if ($seconds === null) {
			$error('hours', $f['hours'] === null ? 'missing_hours' : 'invalid_hours');
		}
		$shifts = null;
		if (($f['shifts'] ?? null) !== null) {
			if (preg_match('/^[0-9]{1,6}$/D', $f['shifts'])) {
				$shifts = (int)$f['shifts'];
			} else {
				$error('shifts', 'invalid_shifts');
			}
		}
		$money = [];
		foreach (self::MONEY as $field) {
			$value = $f[$field] ?? null;
			if ($value === null) {
				$money[$field] = null;
				continue;
			}
			$money[$field] = self::money($value);
			if ($money[$field] === null) {
				$error($field, 'invalid_amount');
			}
		}
		foreach (['production', 'net'] as $required) {
			if (($f[$required] ?? null) === null) {
				$error($required, 'missing_amount');
			}
		}
		if ($money['production'] !== null && $money['production'] < 0) {
			$error('production', 'negative_production');
		}
		if ($money['production'] !== null && $money['net'] !== null) {
			if ($money['discounts'] === null) {
				$money['discounts'] = $money['production'] - $money['net'];
			} elseif ($money['production'] - $money['discounts'] !== $money['net']) {
				$error('net', 'inconsistent_net');
			}
		}
		// The part of the discounts retained as capital (cota parte) integralization.
		if ($money['capital'] !== null && $money['capital'] < 0) {
			$error('capital', 'negative_capital');
		} elseif ($money['capital'] !== null && $money['discounts'] !== null && $money['capital'] > $money['discounts']) {
			$error('capital', 'capital_above_discounts');
		}
		// The FRRA reserve the closing retained (released by the annual settlement month).
		if ($money['frra'] !== null && $money['frra'] < 0) {
			$error('frra', 'negative_frra');
		} elseif ($money['frra'] !== null && $money['discounts'] !== null && $money['frra'] > $money['discounts']) {
			$error('frra', 'frra_above_discounts');
		}
		return ['row' => $row, 'memberId' => $memberId, 'taxId' => $taxId, 'seconds' => $seconds ?? 0,
			'shifts' => $shifts] + array_map(static fn (?int $v): ?int => $v, $money);
	}

	/**
	 * @param list<array{competence: string, externalKey: string, members: list<array<string, mixed>>, totals: array<string, int>, appropriations: list<array{identity: string, documentId: ?int, cents: int}>}> $closings
	 * @param list<array<string, mixed>> $errors
	 * @return list<array{competence: string, externalKey: string, members: list<array<string, mixed>>, totals: array<string, int>, appropriations: list<array{identity: string, documentId: ?int, cents: int}>}>
	 * @throws ImportErrors
	 */
	private static function finish(array $closings, array $errors): array {
		$seen = [];
		foreach ($closings as $c) {
			if ($c['competence'] !== '' && isset($seen[$c['competence']])) {
				$errors[] = ['row' => 0, 'column' => 'competence', 'code' => 'duplicate_competence', 'reference' => $c['competence']];
			}
			$seen[$c['competence']] = true;
			foreach ($c['totals'] as $field => $total) {
				$sum = array_sum(array_map(static fn (array $m): int => (int)($m[$field] ?? 0), $c['members']));
				if ($sum !== $total) {
					$errors[] = ['row' => 0, 'column' => 'totals.' . $field, 'code' => 'total_mismatch', 'reference' => $c['competence']];
				}
			}
		}
		ImportErrors::throwIfAny($errors);
		return $closings;
	}

	private static function competence(mixed $value): ?string {
		if (!is_string($value)) {
			return null;
		}
		try {
			return Competence::parse(trim($value));
		} catch (\DomainException) {
			return null;
		}
	}

	private static function normalize(string $name): string {
		$name = mb_strtolower(trim($name));
		$name = strtr($name, ['ã' => 'a', 'á' => 'a', 'â' => 'a', 'à' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i',
			'ó' => 'o', 'õ' => 'o', 'ô' => 'o', 'ú' => 'u', 'ç' => 'c']);
		return str_replace([' ', '-'], ['', '_'], $name);
	}
}
