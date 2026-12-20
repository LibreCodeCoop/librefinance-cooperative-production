<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Hours;

use OCA\LibreFinanceCooperativeProduction\Domain\Hours\KimaiTimesheetMapper;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\TimeTrackerRules;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\WorkHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\CustomerMappingService;
use OCA\LibreFinanceCooperativeProduction\Service\Kimai\KimaiClient;
use OCA\LibreFinanceCooperativeProduction\Service\KimaiSettingsService;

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
		private TimeTrackerRules $rules,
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
		// Which entries count and the contracts: the workspace's time tracker rules (LegacyHoursRules).
		$base = $connection['baseUrl'];
		$token = $connection['token'];
		$counted = $this->rules->apply($spaceId, $competence, array_map(static function (array $e): array {
			$e['customerId'] = $e['kimaiCustomerId'];
			unset($e['kimaiCustomerId']);
			return $e;
		}, $mapped['entries']),
			fn (int $id): array => $this->client->project($base, $token, $id),
			fn (int $id): array => $this->client->customer($base, $token, $id), $contracted);
		$hours = array_map(static fn (array $e): array => [
			'row' => $e['row'], 'memberId' => $e['memberId'], 'contactId' => $e['contactId'], 'seconds' => $e['seconds'],
			'contactColumn' => 'customer'], $counted['entries']);
		$contracts = $counted['contracts'];
		return ['hours' => $hours, 'skipped' => $mapped['skipped'] + $counted['dropped'], 'contracts' => $contracts,
			'errors' => []];
	}
}
