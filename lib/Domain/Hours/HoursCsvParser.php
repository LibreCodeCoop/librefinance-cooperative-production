<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Hours;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\TaxId;

/**
 * Strict parser of a worked-hours CSV for one competence. No database access:
 * members and customers are only syntactically checked here and resolved by
 * the service.
 *
 * The first record is the header; the delimiter (`,`, `;` or tab) is detected
 * from it and a UTF-8 BOM is ignored. Columns, case-insensitive, each pair
 * exactly one of:
 *
 * - `member_id` (module member ID) or `member_tax_id` (CPF/CNPJ);
 * - `customer_contact_id` (LibreFinance contact ID) or `customer_ref`
 *   (external customer reference, resolved through the CSV customer mapping);
 * - `date` (YYYY-MM-DD) or `competence` (YYYY-MM), inside the competence;
 * - `seconds` (positive integer) or `duration` (`h:mm` or `h:mm:ss`).
 *
 * Unknown or repeated columns are refused; blank lines are skipped. Any
 * error rejects the whole file, with each bad record numbered (header = 1).
 */
final class HoursCsvParser {
	public const MAX_BYTES = 5 * 1024 * 1024;
	public const MAX_ROWS = 50000;

	private const PAIRS = [
		'member' => ['member_id', 'member_tax_id'],
		'customer' => ['customer_contact_id', 'customer_ref'],
		'when' => ['date', 'competence'],
		'amount' => ['seconds', 'duration'],
	];

	/**
	 * @return list<array{row: int, memberId: ?int, memberTaxId: ?string, contactId: ?int, customerRef: ?string, seconds: int}>
	 * @throws ImportErrors
	 */
	public static function parse(string $csv, string $competence): array {
		if (strlen($csv) > self::MAX_BYTES) {
			throw new ImportErrors([['row' => 0, 'column' => null, 'code' => 'file_too_large']]);
		}
		if (str_starts_with($csv, "\xEF\xBB\xBF")) {
			$csv = substr($csv, 3);
		}
		if (!mb_check_encoding($csv, 'UTF-8')) {
			throw new ImportErrors([['row' => 0, 'column' => null, 'code' => 'invalid_encoding']]);
		}
		$firstLine = strtok($csv, "\r\n");
		if ($firstLine === false || trim($firstLine) === '') {
			throw new ImportErrors([['row' => 1, 'column' => null, 'code' => 'missing_header']]);
		}
		$delimiter = self::delimiter($firstLine);
		$stream = fopen('php://temp', 'r+');
		if ($stream === false) {
			throw new DomainException('csv_unavailable');
		}
		fwrite($stream, $csv);
		rewind($stream);

		$record = 0;
		$columns = null;
		$entries = [];
		$errors = [];
		while (($fields = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
			$record++;
			if ($fields === [null] || (count($fields) === 1 && trim((string)$fields[0]) === '')) {
				continue;
			}
			/** @var list<string> $fields */
			if ($columns === null) {
				$columns = self::header($fields, $record);
				continue;
			}
			if (count($entries) + count($errors) >= self::MAX_ROWS) {
				fclose($stream);
				throw new ImportErrors([['row' => $record, 'column' => null, 'code' => 'too_many_rows']]);
			}
			if (count($fields) !== count($columns)) {
				$errors[] = ['row' => $record, 'column' => null, 'code' => 'column_count'];
				continue;
			}
			$row = array_combine($columns, array_map('trim', $fields));
			$rowErrors = [];
			$entry = self::entry($row, $record, $competence, $rowErrors);
			if ($rowErrors !== []) {
				array_push($errors, ...$rowErrors);
			} elseif ($entry !== null) {
				$entries[] = $entry;
			}
			if (count($errors) >= ImportErrors::MAX) {
				break;
			}
		}
		fclose($stream);
		if ($columns === null) {
			$errors[] = ['row' => 1, 'column' => null, 'code' => 'missing_header'];
		}
		ImportErrors::throwIfAny($errors);
		return $entries;
	}

	private static function delimiter(string $headerLine): string {
		$best = ',';
		$count = -1;
		foreach ([',', ';', "\t"] as $candidate) {
			$n = substr_count($headerLine, $candidate);
			if ($n > $count) {
				[$best, $count] = [$candidate, $n];
			}
		}
		return $best;
	}

	/**
	 * @param list<string> $fields
	 * @return list<string>
	 * @throws ImportErrors
	 */
	private static function header(array $fields, int $record): array {
		$columns = array_map(static fn (string $f): string => strtolower(trim($f)), $fields);
		$errors = [];
		$known = array_merge(...array_values(self::PAIRS));
		foreach (array_count_values($columns) as $name => $n) {
			if (!in_array((string)$name, $known, true)) {
				$errors[] = ['row' => $record, 'column' => (string)$name, 'code' => 'unknown_column'];
			} elseif ($n > 1) {
				$errors[] = ['row' => $record, 'column' => (string)$name, 'code' => 'duplicate_column'];
			}
		}
		foreach (self::PAIRS as [$a, $b]) {
			$present = array_values(array_intersect([$a, $b], $columns));
			if ($present === []) {
				$errors[] = ['row' => $record, 'column' => $a, 'code' => 'missing_column'];
			} elseif (count($present) === 2) {
				$errors[] = ['row' => $record, 'column' => $b, 'code' => 'ambiguous_column'];
			}
		}
		ImportErrors::throwIfAny($errors);
		return $columns;
	}

	/**
	 * @param array<string, string> $row
	 * @param list<array{row: int, column: ?string, code: string}> $errors
	 * @return array{row: int, memberId: ?int, memberTaxId: ?string, contactId: ?int, customerRef: ?string, seconds: int}|null
	 */
	private static function entry(array $row, int $record, string $competence, array &$errors): ?array {
		$fail = static function (string $column, string $code) use (&$errors, $record): void {
			$errors[] = ['row' => $record, 'column' => $column, 'code' => $code];
		};
		$memberId = $memberTaxId = $contactId = $customerRef = null;
		$seconds = 0;
		if (array_key_exists('member_id', $row)) {
			$memberId = self::id($row['member_id']);
			if ($memberId === null) {
				$fail('member_id', 'invalid_member_id');
			}
		} else {
			try {
				$memberTaxId = TaxId::parse($row['member_tax_id'])->digits;
			} catch (DomainException) {
				$fail('member_tax_id', 'invalid_tax_id');
			}
		}
		if (array_key_exists('customer_contact_id', $row)) {
			$contactId = self::id($row['customer_contact_id']);
			if ($contactId === null) {
				$fail('customer_contact_id', 'invalid_contact_id');
			}
		} else {
			$customerRef = $row['customer_ref'];
			if ($customerRef === '' || mb_strlen($customerRef) > 64) {
				$fail('customer_ref', 'invalid_customer_ref');
			}
		}
		if (array_key_exists('date', $row)) {
			$date = DateTimeImmutable::createFromFormat('!Y-m-d', $row['date']);
			if ($date === false || $date->format('Y-m-d') !== $row['date']) {
				$fail('date', 'invalid_date');
			} elseif ($date->format('Y-m') !== $competence) {
				$fail('date', 'outside_competence');
			}
		} elseif ($row['competence'] !== $competence) {
			$fail('competence', preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $row['competence'])
				? 'outside_competence' : 'invalid_competence');
		}
		try {
			$seconds = array_key_exists('seconds', $row)
				? Duration::seconds($row['seconds']) : Duration::clock($row['duration']);
		} catch (DomainException $e) {
			$fail(array_key_exists('seconds', $row) ? 'seconds' : 'duration', $e->getMessage());
		}
		if ($errors !== []) {
			return null;
		}
		return ['row' => $record, 'memberId' => $memberId, 'memberTaxId' => $memberTaxId,
			'contactId' => $contactId, 'customerRef' => $customerRef, 'seconds' => $seconds];
	}

	private static function id(string $value): ?int {
		return preg_match('/^[1-9][0-9]{0,17}$/D', $value) ? (int)$value : null;
	}
}
