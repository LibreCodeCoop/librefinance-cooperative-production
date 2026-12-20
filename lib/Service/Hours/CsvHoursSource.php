<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Hours;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\HoursCsvParser;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\WorkHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\CustomerMappingService;

/**
 * Hours from an uploaded CSV (option csv: the file's text). Members by ID or
 * tax ID, customers by contact ID or by the csv customer mappings
 * ({@see HoursCsvParser} for the columns).
 */
final class CsvHoursSource implements WorkHoursSource {
	public const ID = 'csv';

	public function __construct(
		private ActiveMembers $members,
		private CustomerMappingService $mappings,
	) {
	}

	public function id(): string {
		return self::ID;
	}

	public function fetch(int $spaceId, string $competence, array $options): array {
		$csv = $options['csv'] ?? null;
		if (!is_string($csv)) {
			throw new DomainException('csv_required');
		}
		$entries = HoursCsvParser::parse($csv, $competence);
		$members = $this->members->of($spaceId, $competence);
		$byTax = [];
		foreach ($members as $id => $m) {
			$byTax[$m['taxId']] = $id;
		}
		$customerRefs = $this->mappings->contactsByExternal($spaceId, 'csv');
		$errors = [];
		$resolved = [];
		foreach ($entries as $e) {
			$memberId = $e['memberId'] ?? ($e['memberTaxId'] !== null ? ($byTax[$e['memberTaxId']] ?? null) : null);
			$column = $e['memberId'] !== null ? 'member_id' : 'member_tax_id';
			if ($memberId === null || !isset($members[$memberId])) {
				$errors[] = ['row' => $e['row'], 'column' => $column, 'code' => 'member_not_found'];
			} elseif (!$members[$memberId]['active']) {
				$errors[] = ['row' => $e['row'], 'column' => $column, 'code' => 'member_inactive'];
			}
			$contactId = $e['contactId'] ?? ($e['customerRef'] !== null ? ($customerRefs[$e['customerRef']] ?? null) : null);
			if ($contactId === null) {
				$errors[] = ['row' => $e['row'], 'column' => 'customer_ref', 'code' => 'customer_not_mapped'];
			}
			$resolved[] = ['row' => $e['row'], 'memberId' => (int)$memberId, 'contactId' => (int)$contactId,
				'seconds' => $e['seconds'], 'contactColumn' => $e['contactId'] !== null ? 'customer_contact_id' : 'customer_ref'];
		}
		return ['hours' => $resolved, 'skipped' => 0, 'contracts' => null, 'errors' => $errors];
	}
}
