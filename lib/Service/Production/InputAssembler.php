<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Production;

use Composer\InstalledVersions;
use LogicException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Domain\Calendar\BusinessCalendar;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\Competence;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\AnnualFrra;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionContext;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionInput;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionModel;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;

/**
 * Assembles one worked competence of a workspace through the registered
 * provider of its production model (ProductionModel: revenue distribution
 * and valued entries are registered by this app, others by other apps),
 * adds the annual FRRA release of the settlement month and hashes
 * everything that can change the result. Never writes.
 */
final class InputAssembler {
	/** Kernel version of a run blocked because its production model has no provider. */
	public const UNAVAILABLE_KERNEL = 'unavailable';

	public function __construct(
		private FinanceApi $finance,
		private SettingsService $settings,
		private MemberService $members,
		private HoursService $hours,
		private RunRepository $runs,
		private ProviderRegistry $providers,
	) {
	}

	/**
	 * The workspace's production model comes from its registered provider.
	 * The provider's lines and warnings get the annual FRRA release lines and
	 * warnings of the settlement month; the hash is the provider's head, the
	 * lines, blockers and warnings, its tail and the annual FRRA sources
	 * (ProductionInput). Without a provider of the workspace's model (app
	 * missing, disabled or of another contract) the run is blocked:
	 * production_model_unavailable. 'model' names the model and
	 * 'kernelVersion' the kernel stored on the run; 'provider', 'context'
	 * and 'provided' (the provider's input) are null when it is unavailable;
	 * 'approvalDigest' is the provider's digest read again by the approval.
	 *
	 * @return array{competence: string, revenueCompetence: string, model: string,
	 *     kernelVersion: string, provider: ?ProductionModel, context: ?ProductionContext,
	 *     provided: ?ProductionInput, approvalDigest: ?string,
	 *     lines: list<array<string, mixed>>, blockers: list<array{code: string, reference: string}>,
	 *     warnings: list<array{code: string, reference: string}>,
	 *     members: array<int, array{taxId: string, dependents: int, weight: string, capitalDeductionMinor: int}>,
	 *     deductions: array<int, array{liquidDiscountCents: int, advancesCents: list<int>}>,
	 *     policy: array{frraDivisor: int, allowancePercent: string}, hash: string,
	 *     annualFrra: ?array<string, mixed>}
	 */
	public function assemble(int $spaceId, string $competence): array {
		$competence = Competence::parse($competence);
		$settings = $this->settings->settings($spaceId);
		$model = $settings->productionModel;
		$policy = ['frraDivisor' => $settings->frraDivisor, 'allowancePercent' => $settings->allowancePercent];
		$provider = $this->providers->model($model);
		if ($provider === null) {
			$blockers = [['code' => 'production_model_unavailable', 'reference' => $model]];
			return [
				'competence' => $competence,
				'revenueCompetence' => self::shift($competence, 1),
				'model' => $model,
				'kernelVersion' => self::UNAVAILABLE_KERNEL,
				'provider' => null,
				'context' => null,
				'provided' => null,
				'approvalDigest' => null,
				'lines' => [],
				'blockers' => $blockers,
				'warnings' => [],
				'members' => [],
				'deductions' => [],
				'policy' => $policy,
				'hash' => hash('sha256', json_encode(['model' => $model, 'competence' => $competence,
					'blockers' => $blockers], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
				'annualFrra' => null,
			];
		}
		$context = $this->context($spaceId);
		$input = $provider->assemble($context, $competence);
		// The module's own parts of the hash must never be replaced by the model's.
		$reserved = ['lines' => true, 'blockers' => true, 'warnings' => true, 'annualFrra' => true];
		if (array_intersect_key($input->hashHead + $input->hashTail, $reserved) !== []) {
			throw new LogicException('A production model may not hash lines, blockers, warnings or annualFrra itself.');
		}
		$lines = $input->lines;
		$warnings = $input->warnings;
		$annual = $this->frraSettlement($spaceId, $competence);
		self::frraReleases($annual, $input->members, $competence, $lines, $warnings);
		$hash = hash('sha256', json_encode($input->hashHead
			+ ['lines' => $lines, 'blockers' => $input->blockers, 'warnings' => $warnings]
			+ $input->hashTail
			+ ($annual === null ? [] : ['annualFrra' => $annual]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

		return [
			'competence' => $competence,
			'revenueCompetence' => $input->revenueCompetence,
			'model' => $model,
			'kernelVersion' => $provider->kernelVersion(),
			'provider' => $provider,
			'context' => $context,
			'provided' => $input,
			'approvalDigest' => $input->approvalDigest,
			'lines' => $lines,
			'blockers' => $input->blockers,
			'warnings' => $warnings,
			'members' => $input->members,
			'deductions' => $input->deductions,
			'policy' => $policy,
			'hash' => $hash,
			'annualFrra' => $annual,
		];
	}

	/** What a production model may read of the workspace. */
	public function context(int $spaceId): ProductionContext {
		return new ProductionContext($spaceId, $this->finance, $this->settings, $this->members, $this->hours);
	}

	/** The FRRA payment month of the workspace (publication settings, default 12). */
	public function frraPaymentMonth(int $spaceId): int {
		return $this->settings->publication($spaceId)->frraPaymentMonth;
	}

	/**
	 * The annual FRRA settlement of a worked competence, or null when the
	 * competence does not settle (its payment month, worked + 2, is not the
	 * FRRA payment month). The sources are the approved runs (calculated or
	 * imported) of the eleven worked months before it, oldest first, with
	 * the FRRA of each natural person (null when an imported closing carries
	 * none). Read again by the approval under its lock.
	 *
	 * @return ?array{paymentMonth: int, taxYear: int, taxMonth: int,
	 *     sources: list<array{runId: int, competence: string, revenueCompetence: string, source: string, frra: array<int, ?int>}>}
	 */
	public function frraSettlement(int $spaceId, string $competence): ?array {
		$month = $this->frraPaymentMonth($spaceId);
		if (!AnnualFrra::isSettlement($competence, $month)) {
			return null;
		}
		$window = array_flip(AnnualFrra::window($competence));
		$sources = [];
		foreach ($this->runs->runs($spaceId, null, RunRepository::APPROVED) as $run) {
			if (!isset($window[(string)$run['competence']])) {
				continue;
			}
			$frra = [];
			foreach ($this->runs->rows('lfcp_run_members', $spaceId, (int)$run['id']) as $m) {
				if (strlen((string)$m['tax_id']) === 11) {
					$frra[(int)$m['member_id']] = ($m['frra_cents'] ?? null) === null ? null : (int)$m['frra_cents'];
				}
			}
			ksort($frra);
			$sources[] = ['runId' => (int)$run['id'], 'competence' => (string)$run['competence'],
				'revenueCompetence' => (string)$run['revenue_competence'], 'source' => (string)$run['source'],
				'frra' => $frra];
		}
		usort($sources, static fn (array $a, array $b): int => [$a['competence'], $a['runId']] <=> [$b['competence'], $b['runId']]);
		[$taxYear, $taxMonth] = AnnualFrra::taxPeriod($competence);
		return ['paymentMonth' => $month, 'taxYear' => $taxYear, 'taxMonth' => $taxMonth, 'sources' => $sources];
	}

	/**
	 * One frra_release line per natural person of the competence and source
	 * run with a reserve (amount = the source's FRRA). Warnings: a worked
	 * month of the FRRA year without an approved run (frra_source_missing),
	 * an imported closing without the FRRA of its natural persons
	 * (frra_source_without_reserve, nothing released for them), a natural
	 * person with a reserve in the year who is not in the settlement month
	 * (frra_member_not_settled: the reserve is not released by this run).
	 *
	 * @param ?array<string, mixed> $annual frraSettlement()
	 * @param array<int, array{taxId: string, dependents: int, weight: string, capitalDeductionMinor: int}> $members
	 * @param list<array<string, mixed>> $lines
	 * @param list<array{code: string, reference: string}> $warnings
	 */
	private static function frraReleases(?array $annual, array $members, string $competence, array &$lines,
		array &$warnings): void {
		if ($annual === null) {
			return;
		}
		$natural = array_filter($members, static fn (array $m): bool => strlen($m['taxId']) === 11);
		$read = array_flip(array_column($annual['sources'], 'competence'));
		foreach (AnnualFrra::window($competence) as $month) {
			if (!isset($read[$month])) {
				$warnings[] = ['code' => 'frra_source_missing', 'reference' => $month];
			}
		}
		$notSettled = [];
		foreach ($annual['sources'] as $source) {
			if (in_array(null, $source['frra'], true)) {
				$warnings[] = ['code' => 'frra_source_without_reserve', 'reference' => $source['competence']];
			}
			foreach ($source['frra'] as $memberId => $cents) {
				if ($cents === null || $cents <= 0) {
					continue;
				}
				if (!isset($natural[$memberId])) {
					$notSettled[$memberId] = true;
					continue;
				}
				$lines[] = ['kind' => 'frra_release', 'key' => 'frra:' . $source['runId'] . ':' . $memberId,
					'identity' => null, 'eventKeys' => [], 'documentId' => null, 'journalId' => null, 'categoryId' => null,
					'contactId' => null, 'memberId' => $memberId, 'bookedOn' => null, 'amountCents' => $cents,
					'fixedDiscountPercent' => null, 'reason' => null,
					'detail' => ['runId' => $source['runId'], 'competence' => $source['competence'],
						'revenueCompetence' => $source['revenueCompetence'], 'source' => $source['source']]];
			}
		}
		ksort($notSettled);
		foreach (array_keys($notSettled) as $memberId) {
			$warnings[] = ['code' => 'frra_member_not_settled', 'reference' => (string)$memberId];
		}
	}

	/**
	 * Installed librecodecoop/impostos (commit reference, else version): the
	 * INSS/IRPF tables live there, so another release changes the result.
	 * Without Composer's runtime API the app's vendor/composer/installed.json,
	 * then the package's own composer.json version, are read; 'unknown' when
	 * none tells (never null, so the hash always carries the field).
	 */
	public static function impostosReference(): string {
		$package = 'librecodecoop/impostos';
		if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled($package)) {
			$reference = InstalledVersions::getReference($package) ?? InstalledVersions::getPrettyVersion($package);
			if ($reference !== null && $reference !== '') {
				return $reference;
			}
		}
		$vendor = dirname(__DIR__, 3) . '/vendor';
		$installed = self::readJson($vendor . '/composer/installed.json');
		foreach ($installed['packages'] ?? (array_is_list($installed) ? $installed : []) as $p) {
			if (is_array($p) && ($p['name'] ?? null) === $package) {
				$reference = $p['dist']['reference'] ?? $p['source']['reference'] ?? $p['version'] ?? null;
				if (is_string($reference) && $reference !== '') {
					return $reference;
				}
			}
		}
		$version = self::readJson($vendor . '/' . $package . '/composer.json')['version'] ?? null;
		return is_string($version) && $version !== '' ? $version : 'unknown';
	}

	/** @return array<mixed> */
	private static function readJson(string $path): array {
		$raw = is_file($path) ? file_get_contents($path) : false;
		$data = $raw === false ? null : json_decode($raw, true);
		return is_array($data) ? $data : [];
	}

	/** YYYY-MM shifted by a number of months. */
	public static function shift(string $competence, int $months): string {
		[$year, $month] = array_map('intval', explode('-', $competence));
		$index = $year * 12 + ($month - 1) + $months;
		return sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
	}

	/** Business days of the month: Monday to Friday except the legacy's national holidays (BusinessCalendar). */
	public static function businessDays(string $competence): int {
		return BusinessCalendar::businessDaysInMonth($competence);
	}
}
