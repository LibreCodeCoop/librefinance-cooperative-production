<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Hours;

use OCA\LibreFinanceCooperativeProduction\Domain\Hours\KimaiTimesheetMapper;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\LegacyHoursRules;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\WorkHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\CustomerMappingService;
use OCA\LibreFinanceCooperativeProduction\Service\Kimai\KimaiClient;
use OCA\LibreFinanceCooperativeProduction\Service\KimaiSettingsService;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;

/**
 * Hours from the competence's Kimai timesheets (option contracted, default
 * true: also derive the contracted hours). As the legacy ETL, entries of
 * external customers on projects without a time budget or inactive in the
 * month are skipped. With contracted, the contracted hours of the imported
 * external customers are derived per project from the Kimai time budgets and
 * worked time ({@see LegacyHoursRules::contracts}); a manual contract of the
 * same customer takes precedence. Kimai's budgetType is ignored, as in the
 * legacy.
 */
final class KimaiHoursSource implements WorkHoursSource {
	public const ID = 'kimai';

	public function __construct(
		private ActiveMembers $members,
		private CustomerMappingService $mappings,
		private KimaiSettingsService $kimai,
		private KimaiClient $client,
		private SettingsService $settings,
	) {
	}

	public function id(): string {
		return self::ID;
	}

	public function fetch(int $spaceId, string $competence, array $options): array {
		$contracted = ($options['contracted'] ?? true) !== false;
		$connection = $this->kimai->connection($spaceId);
		$members = $this->members->of($spaceId, $competence);
		$timesheets = $this->client->timesheets($connection['baseUrl'], $connection['token'], $competence);
		$mapped = KimaiTimesheetMapper::map($timesheets, $competence, $connection['userField'],
			$this->kimai->memberByKimaiUser($spaceId), $this->mappings->contactsByExternal($spaceId, 'kimai'));
		$errors = [];
		foreach ($mapped['entries'] as $e) {
			if (!isset($members[$e['memberId']])) {
				$errors[] = ['row' => $e['row'], 'column' => 'user', 'code' => 'member_not_found', 'reference' => (string)$e['memberId']];
			} elseif (!$members[$e['memberId']]['active']) {
				$errors[] = ['row' => $e['row'], 'column' => 'user', 'code' => 'member_inactive', 'reference' => (string)$e['memberId']];
			}
		}
		$errors = array_values(array_intersect_key($errors,
			array_unique(array_map(static fn (array $e): string => $e['code'] . $e['reference'], $errors))));
		if ($errors !== []) {
			return ['hours' => [], 'skipped' => 0, 'contracts' => null, 'errors' => $errors];
		}
		// Legacy parity (LegacyHoursRules): external customers count only the
		// hours of budgeted projects active in the month; internal ones all.
		$internal = array_fill_keys($this->settings->settings($spaceId)->internalContactIds, true);
		$projects = [];
		foreach ($mapped['entries'] as $e) {
			if (!isset($internal[$e['contactId']]) && !isset($projects[$e['projectId']])) {
				$projects[$e['projectId']] = $this->client->project($connection['baseUrl'], $connection['token'], $e['projectId']);
			}
		}
		$countable = LegacyHoursRules::countable($mapped['entries'], $internal, $projects, $competence);
		$hours = array_map(static fn (array $e): array => [
			'row' => $e['row'], 'memberId' => $e['memberId'], 'contactId' => $e['contactId'], 'seconds' => $e['seconds'],
			'contactColumn' => 'customer'], $countable['entries']);
		$contracts = null;
		if ($contracted) {
			$projectBudgets = array_map(static fn (array $p): int => LegacyHoursRules::budget($p['timeBudget'] ?? null), $projects);
			$customerBudgets = [];
			foreach ($countable['entries'] as $e) {
				if (!isset($internal[$e['contactId']]) && !isset($customerBudgets[$e['kimaiCustomerId']])) {
					$customer = $this->client->customer($connection['baseUrl'], $connection['token'], $e['kimaiCustomerId']);
					$customerBudgets[$e['kimaiCustomerId']] = LegacyHoursRules::budget($customer['timeBudget'] ?? null);
				}
			}
			$contracts = array_filter(LegacyHoursRules::contracts($countable['entries'], $internal, $projectBudgets, $customerBudgets),
				static fn (int $seconds): bool => $seconds > 0);
		}
		return ['hours' => $hours, 'skipped' => $mapped['skipped'] + $countable['dropped'], 'contracts' => $contracts,
			'errors' => []];
	}
}
