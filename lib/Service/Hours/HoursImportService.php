<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Hours;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\Duration;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\Competence;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProviderRegistry;

/**
 * Imports the hours of a competence from a registered WorkHoursSource
 * (the module's own csv, or another app's such as the Kimai connector's
 * kimai: hours_source_unavailable when that app is not installed) and replaces that
 * source's rows of the competence. Callers pass the module gate first.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionHoursImport from ResponseDefinitions
 */
final class HoursImportService {
	/** Id of the hours source of the Kimai connector app. */
	public const KIMAI = 'kimai';

	public function __construct(
		private HoursService $hours,
		private ProviderRegistry $providers,
		private ActiveMembers $members,
	) {
	}

	/** @return LibreFinanceCooperativeProductionHoursImport */
	public function importCsv(int $spaceId, string $competence, string $csv, string $uid): array {
		return $this->import($spaceId, $competence, CsvHoursSource::ID, ['csv' => $csv], $uid);
	}

	/** @return LibreFinanceCooperativeProductionHoursImport */
	public function importKimai(int $spaceId, string $competence, bool $contracted, string $uid): array {
		return $this->import($spaceId, $competence, self::KIMAI, ['contracted' => $contracted], $uid);
	}

	/**
	 * @param array<string, mixed> $options passed to the source
	 * @return LibreFinanceCooperativeProductionHoursImport
	 * @throws DomainException hours_source_unavailable, competence_closed, ImportErrors, or the source's own errors
	 */
	public function import(int $spaceId, string $competence, string $sourceId, array $options, string $uid): array {
		$competence = Competence::parse($competence);
		$this->hours->requireOpen($spaceId, $competence);
		$source = $this->providers->hoursSource($sourceId);
		if ($source === null) {
			throw new DomainException('hours_source_unavailable');
		}
		$result = $source->fetch($spaceId, $competence, $options);
		ImportErrors::throwIfAny($result['errors']);
		// Whatever the source checked: only active members of the competence get hours, and each
		// entry stays within the bound of one entry of the module's own sources.
		$members = $this->members->of($spaceId, $competence);
		$errors = [];
		foreach ($result['hours'] as $h) {
			if (!isset($members[$h['memberId']])) {
				$errors[] = ['row' => $h['row'], 'column' => 'member', 'code' => 'member_not_found', 'reference' => (string)$h['memberId']];
			} elseif (!$members[$h['memberId']]['active']) {
				$errors[] = ['row' => $h['row'], 'column' => 'member', 'code' => 'member_inactive', 'reference' => (string)$h['memberId']];
			} elseif ($h['seconds'] < 0 || $h['seconds'] > Duration::MAX_SECONDS) {
				$errors[] = ['row' => $h['row'], 'column' => 'seconds', 'code' => 'invalid_seconds'];
			}
		}
		ImportErrors::throwIfAny($errors);
		return $this->hours->replaceSource($spaceId, $competence, $source->id(), $result['hours'], $result['skipped'],
			$result['contracts'], $uid);
	}
}
