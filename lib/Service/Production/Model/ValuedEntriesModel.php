<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Production\Model;

use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\ModuleSettings;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\TaxId;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\Formulas;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionContext;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionInput;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionModel;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionOutcome;
use OCA\LibreFinanceCooperativeProduction\Service\Production\InputAssembler;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProductionEntryService;

/**
 * Valued production entries model: each member's production is the sum
 * of the competence's valued entries (all sources, posted through the
 * production-entries API). No receipt, cost or override is read and no
 * distribution kernel runs. One line per entry (kind valued_entry, amount =
 * the entry's value); the imported hours are shown as work_info lines
 * (amount 0), information only. Blockers: no entry (no_valued_entries), an
 * entry's member unknown (entry_member_not_found), without terms valid in
 * the competence (member_terms_missing) or inactive (member_inactive), an
 * entry's contact unknown to LibreFinance (entry_contact_not_found).
 * Registered by this app's own listener.
 */
final class ValuedEntriesModel implements ProductionModel {
	public function __construct(
		private ProductionEntryService $entries,
	) {
	}

	public function id(): string {
		return ModuleSettings::VALUED_ENTRIES;
	}

	public function contractVersion(): int {
		return ProductionModel::CONTRACT_VERSION;
	}

	public function kernelVersion(): string {
		return Formulas::VALUED_KERNEL_VERSION;
	}

	public function assemble(ProductionContext $context, string $competence): ProductionInput {
		$spaceId = $context->spaceId;
		$revenue = InputAssembler::shift($competence, 1);
		$settings = $context->settings();
		$entries = $this->entries->forCompetence($spaceId, $competence);
		$blockers = [];
		$warnings = [];
		if ($entries === []) {
			$blockers[] = ['code' => 'no_valued_entries', 'reference' => $competence];
		}
		$terms = [];
		foreach ($context->members($competence) as $entry) {
			$terms[$entry['member']['id']] = $entry;
		}
		$memberIds = array_values(array_unique(array_column($entries, 'memberId')));
		sort($memberIds);
		$members = [];
		foreach ($memberIds as $memberId) {
			$entry = $terms[$memberId] ?? null;
			if ($entry === null) {
				$blockers[] = ['code' => 'entry_member_not_found', 'reference' => (string)$memberId];
				continue;
			}
			if ($entry['version'] === null) {
				$blockers[] = ['code' => 'member_terms_missing', 'reference' => (string)$memberId];
				continue;
			}
			if (!$entry['active']) {
				$blockers[] = ['code' => 'member_inactive', 'reference' => (string)$memberId];
			}
			$members[$memberId] = ['taxId' => TaxId::parse($entry['member']['taxId'])->digits,
				'dependents' => $entry['version']['dependents'], 'weight' => $entry['version']['weight'],
				'capitalDeductionMinor' => $entry['version']['capitalDeductionMinor']];
		}
		$contactIds = array_values(array_unique(array_column($entries, 'contactId')));
		sort($contactIds);
		$known = $contactIds === [] ? [] : $this->entries->existingContacts($spaceId, $contactIds);
		foreach ($contactIds as $contactId) {
			if (!isset($known[$contactId])) {
				$blockers[] = ['code' => 'entry_contact_not_found', 'reference' => (string)$contactId];
			}
		}

		$lines = [];
		$valued = [];
		foreach ($entries as $e) {
			$valued[$e['memberId']] = ($valued[$e['memberId']] ?? 0) + $e['amountCents'];
			$lines[] = ['kind' => 'valued_entry', 'key' => 'entry:' . sha1($e['source'] . "\0" . $e['externalKey']),
				'identity' => null, 'eventKeys' => [], 'documentId' => null, 'journalId' => null, 'categoryId' => null,
				'contactId' => $e['contactId'], 'memberId' => $e['memberId'], 'bookedOn' => null,
				'amountCents' => $e['amountCents'], 'fixedDiscountPercent' => null, 'reason' => null,
				'detail' => array_filter(['source' => $e['source'], 'externalKey' => $e['externalKey'],
					'contractRef' => $e['contractRef'], 'units' => $e['units'], 'unitsKind' => $e['unitsKind'],
					'evidenceRef' => $e['evidenceRef']], static fn (?string $v): bool => $v !== null)];
		}
		ksort($valued);
		foreach ($context->workedHours($competence) as $row) {
			$lines[] = ['kind' => 'work_info', 'key' => 'work:' . $row['customer'] . ':' . $row['member'], 'identity' => null,
				'eventKeys' => [], 'documentId' => null, 'journalId' => null, 'categoryId' => null,
				'contactId' => (int)$row['customer'], 'memberId' => (int)$row['member'], 'bookedOn' => null,
				'amountCents' => 0, 'fixedDiscountPercent' => null, 'reason' => null,
				'detail' => ['seconds' => $row['seconds'], 'informational' => true]];
		}

		$natural = array_filter($members, static fn (array $m): bool => strlen($m['taxId']) === 11);
		if ($natural !== [] && substr(InputAssembler::shift($competence, 2), 0, 4) !== substr($competence, 0, 4)) {
			$warnings[] = ['code' => 'tax_year_boundary', 'reference' => InputAssembler::shift($competence, 2)];
		}
		$digest = ProductionEntryService::digestOf($entries);
		return new ProductionInput(
			revenueCompetence: $revenue,
			lines: $lines,
			blockers: $blockers,
			warnings: $warnings,
			members: $members,
			hashHead: [
				'kernel' => Formulas::VALUED_KERNEL_VERSION,
				'impostos' => InputAssembler::impostosReference(),
				'competence' => $competence,
				'revenueCompetence' => $revenue,
				'settings' => $settings->toArray(),
				'entries' => $digest,
				'members' => $members,
			],
			approvalDigest: $digest,
			payload: $valued,
		);
	}

	/**
	 * Each member's production is the sum of its valued entries. Hours are
	 * information only; shifts count the units of the member's entries in
	 * shifts when they are whole. Memory: total valued production, entry
	 * and member counts, the total per source and the informational worked
	 * seconds.
	 */
	public function calculate(ProductionContext $context, ProductionInput $input): ProductionOutcome {
		/** @var array<int, int> $valued */
		$valued = $input->payload;
		$seconds = [];
		$shifts = [];
		$total = 0;
		$count = 0;
		$sources = [];
		foreach ($input->lines as $line) {
			$memberId = (int)$line['memberId'];
			if ($line['kind'] === 'work_info') {
				$seconds[$memberId] = ($seconds[$memberId] ?? 0) + (int)$line['detail']['seconds'];
			} elseif ($line['kind'] === 'valued_entry') {
				if ($line['detail']['unitsKind'] === 'shifts') {
					$shifts[$memberId] = bcadd($shifts[$memberId] ?? '0', (string)$line['detail']['units'], 6);
				}
				$total += (int)$line['amountCents'];
				$count++;
				$source = (string)$line['detail']['source'];
				$sources[$source] = ($sources[$source] ?? 0) + (int)$line['amountCents'];
			}
		}
		$members = [];
		foreach ($valued as $memberId => $cents) {
			$whole = isset($shifts[$memberId]) && bccomp($shifts[$memberId], bcadd($shifts[$memberId], '0', 0), 6) === 0
				? (int)bcadd($shifts[$memberId], '0', 0) : null;
			$members[] = ['memberId' => (int)$memberId, 'productionCents' => (int)$cents, 'surplusCents' => 0,
				'seconds' => $seconds[$memberId] ?? 0, 'shifts' => $whole];
		}
		ksort($sources, SORT_STRING);
		$memory = [
			['indicator' => 'valued_production_total', 'value' => (string)$total, 'unit' => 'cents'],
			['indicator' => 'valued_entry_count', 'value' => (string)$count, 'unit' => 'count'],
			['indicator' => 'valued_member_count', 'value' => (string)count($members), 'unit' => 'count'],
		];
		foreach ($sources as $source => $cents) {
			$memory[] = ['indicator' => Formulas::VALUED_SOURCE_PREFIX . $source, 'value' => (string)$cents, 'unit' => 'cents'];
		}
		$memory[] = ['indicator' => 'worked_seconds', 'value' => (string)array_sum($seconds), 'unit' => 'seconds'];
		return new ProductionOutcome($members, $memory);
	}

	/** Digest of the competence's valued entries: entries posted after the calculation change the inputs. */
	public function approvalDigest(ProductionContext $context, string $competence): ?string {
		return $this->entries->digest($context->spaceId, $competence);
	}

	public function assertApprovable(ProductionContext $context, int $runId): void {
	}
}
