<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Production;

use Composer\InstalledVersions;
use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Application;
use OCA\LibreFinanceCooperativeProduction\Domain\Calendar\BusinessCalendar;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\CompetenceInput;
use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\ModuleSettings;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\Competence;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\TaxId;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\Formulas;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\InputClassifier;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\LegacyFields;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\MemberDeductions;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\AnnualFrra;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\SectorContactService;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;

/**
 * Builds the kernel input of one worked competence of a workspace from the
 * LibreFinance core (read-only FinanceApi readers), the module overrides, the
 * member terms valid in the competence and the imported hours, and hashes
 * everything that can change the result. Never writes.
 *
 * The revenue month is the month after the worked one. Cash events are read
 * from WINDOW_MONTHS before to WINDOW_MONTHS after it, so an override may move
 * an entry by up to that many months; an override for the month whose entry
 * was not read blocks the run (override_outside_window).
 *
 * The entry adjustments an import keeps in core custom fields (LegacyFields)
 * are read for the documents and journals of the window and applied as
 * default overrides, below the explicit module overrides (a document's
 * fields also to its payments, below the payment journal's own fields; a
 * payment without a competence of its own counts in its document's
 * explicit competence). A custom field competence, or a document competence
 * a payment counts in, more than WINDOW_MONTHS from the entry's own month
 * would never be read by the runs of that month: it blocks every run that
 * reads the entry (competence_out_of_window). The returned
 * 'overrides' are the explicit ones only (the approval compares them again
 * under the workspace lock); the applied adjustments, with their source, are
 * part of the lines and so of the hash. A customer tax id with a sector
 * resolves through the workspace's sector contacts (SectorContactService);
 * the sector contacts the read entries name are part of the hash too.
 */
final class InputAssembler {
	public const WINDOW_MONTHS = 3;
	/** Ids per FinanceApi read (its DOCUMENTS_MAX_IDS). */
	private const READ_CHUNK = 500;
	/** Drafts and cancelled documents are read only to show them as excluded lines. */
	private const DUE_STATUSES = ['draft', 'issued', 'partially_paid', 'paid', 'cancelled'];

	public function __construct(
		private FinanceApi $finance,
		private SettingsService $settings,
		private OverrideService $overrides,
		private MemberService $members,
		private HoursService $hours,
		private RunRepository $runs,
		private ProductionEntryService $entries,
		private SectorContactService $sectors,
		private InputClassifier $classifier = new InputClassifier(),
		private MemberDeductions $deductions = new MemberDeductions(),
	) {
	}

	/**
	 * With the production model valued_entries the competence is assembled
	 * from its valued production entries instead ({@see assembleValued()}).
	 * 'model' names the model; 'valued' (member → cents) and 'entriesDigest'
	 * are set in that model only, 'overrides' in the revenue model only.
	 *
	 * @return array{competence: string, revenueCompetence: string, input: ?CompetenceInput, model: string,
	 *     valued: ?array<int, int>, entriesDigest: ?string,
	 *     lines: list<array<string, mixed>>, blockers: list<array{code: string, reference: string}>,
	 *     warnings: list<array{code: string, reference: string}>,
	 *     members: array<int, array{taxId: string, dependents: int, weight: string, capitalDeductionMinor: int}>,
	 *     deductions: array<int, array{liquidDiscountCents: int, advancesCents: list<int>}>,
	 *     policy: array{frraDivisor: int, allowancePercent: string}, hash: string,
	 *     overrides: ?array<string, array{competence: ?string, discountPercent: ?string, treatment: ?string, customerContactId: ?int}>,
	 *     annualFrra: ?array<string, mixed>}
	 */
	public function assemble(int $spaceId, string $competence): array {
		$competence = Competence::parse($competence);
		if ($this->settings->settings($spaceId)->valuedEntries()) {
			return $this->assembleValued($spaceId, $competence);
		}
		if (!method_exists($this->finance, 'cashEvents')) {
			throw new DomainException('core_read_api_unavailable');
		}
		$revenue = self::shift($competence, 1);
		$from = self::shift($revenue, -self::WINDOW_MONTHS) . '-01';
		$through = (new DateTimeImmutable(self::shift($revenue, self::WINDOW_MONTHS) . '-01'))->format('Y-m-t');
		$settings = $this->settings->settings($spaceId);
		$roles = $this->settings->roles($spaceId);
		$blockers = [];
		$warnings = [];

		$categories = [];
		$after = 0;
		do {
			$page = $this->finance->categoryTree($spaceId, Application::APP_ID, $after);
			foreach ($page['categories'] as $c) {
				$categories[(int)$c['id']] = ['kind' => (string)$c['kind'],
					'parentId' => $c['parentId'] === null ? null : (int)$c['parentId']];
			}
			$after = $page['nextAfterId'];
		} while ($after !== null);

		$events = [];
		$foreign = [];
		$cursor = null;
		$precisionChecked = false;
		do {
			$page = $this->finance->cashEvents($spaceId, Application::APP_ID, $from, $through, $cursor);
			array_push($events, ...$page['events']);
			foreach ($page['skippedForeignCurrencyKeys'] ?? [] as $key) {
				$foreign[(string)$key] = true;
			}
			if (($page['skippedForeignCurrency'] ?? 0) > count($page['skippedForeignCurrencyKeys'] ?? [])) {
				// More skipped rows than keys listed: some cannot be overridden.
				$blockers[] = ['code' => 'foreign_currency_event', 'reference' => 'unlisted'];
			}
			if (!$precisionChecked && ($page['currencyPrecision'] ?? null) !== 2) {
				// Money is integer cents: an unknown (null) or other precision never passes.
				$blockers[] = ['code' => 'unsupported_currency_precision',
					'reference' => (string)($page['currency'] ?? '')];
				$precisionChecked = true;
			}
			$cursor = $page['nextCursor'];
		} while ($cursor !== null);
		$overrides = $this->overrides->forClassifier($spaceId);
		foreach (array_keys($foreign) as $key) {
			// The skipped event's date is unknown: it blocks unless an override
			// ignores it or moves it out of the revenue month.
			$override = $overrides['event:' . $key] ?? null;
			if (($override['treatment'] ?? null) === 'ignore'
				|| (($override['competence'] ?? null) !== null && $override['competence'] !== $revenue)) {
				$warnings[] = ['code' => 'foreign_currency_event_overridden', 'reference' => (string)$key];
				continue;
			}
			$blockers[] = ['code' => 'foreign_currency_event', 'reference' => (string)$key];
		}

		$documentIds = [];
		foreach ($events as $e) {
			if ($e['documentId'] !== null) {
				$documentIds[(int)$e['documentId']] = true;
			}
		}
		$documents = [];
		foreach (array_chunk(array_keys($documentIds), 500) as $chunk) {
			foreach ($this->finance->documents($spaceId, Application::APP_ID, $chunk)['documents'] as $d) {
				$documents[(int)$d['id']] = $d;
			}
		}
		$due = [];
		$after = 0;
		do {
			$page = $this->finance->documents($spaceId, Application::APP_ID, [], null, $from, $through,
				self::DUE_STATUSES, $after);
			array_push($due, ...$page['documents']);
			$after = $page['nextAfterId'];
		} while ($after !== null);

		$sectorContacts = [];
		$effective = $this->withCustomFields($spaceId, $overrides, $events, $documents, $due,
			InputClassifier::withRole($categories, $roles->surplusCategoryIds), $blockers, $warnings, $sectorContacts);

		$classified = $this->classifier->classify($revenue, $events, $documents, $due, $categories, [
			'production' => $settings->productionCategoryIds,
			'customerCost' => $roles->customerCostCategoryIds,
			'internalExpense' => $roles->internalExpenseCategoryIds,
			'surplus' => $roles->surplusCategoryIds,
			'capital' => $roles->capitalCategoryIds,
			'liquidDiscount' => $roles->liquidDiscountCategoryIds,
			'memberAdvance' => $roles->memberAdvanceCategoryIds,
		], $effective, $this->runs->appropriated($spaceId, $competence));
		array_push($blockers, ...$classified['blockers']);
		array_push($warnings, ...$classified['warnings']);
		$lines = $classified['lines'];

		// Legacy revenue filter (clientesContabilizaveis): external customers
		// count hours only when they have a customer receipt in the month.
		$internal = array_fill_keys($settings->internalContactIds, true);
		$countable = [];
		foreach ($lines as $line) {
			if ($line['kind'] === InputClassifier::KIND_RECEIPT && $line['amountCents'] > 0) {
				$countable[(int)$line['contactId']] = true;
			}
		}
		$terms = [];
		foreach ($this->members->list($spaceId, $competence)['members'] as $entry) {
			$terms[$entry['member']['id']] = $entry;
		}
		$work = [];
		$internalMembers = [];
		$members = [];
		foreach ($this->hours->kernelWork($spaceId, $competence) as $row) {
			$contact = (int)$row['customer'];
			$memberId = (int)$row['member'];
			$detail = ['seconds' => $row['seconds'], 'weight' => $row['weight'],
				'contractedSeconds' => $row['contractedSeconds'], 'internal' => isset($internal[$contact])];
			$workLine = ['kind' => 'work', 'key' => 'work:' . $contact . ':' . $memberId, 'identity' => null,
				'eventKeys' => [], 'documentId' => null, 'journalId' => null, 'categoryId' => null,
				'contactId' => $contact, 'memberId' => $memberId, 'bookedOn' => null, 'amountCents' => 0,
				'fixedDiscountPercent' => null, 'reason' => null, 'detail' => $detail];
			if (!isset($internal[$contact]) && !isset($countable[$contact])) {
				$workLine['kind'] = InputClassifier::KIND_EXCLUDED;
				$workLine['reason'] = 'no_countable_income';
				$lines[] = $workLine;
				continue;
			}
			$lines[] = $workLine;
			$work[] = $row;
			if (isset($internal[$contact])) {
				$internalMembers[(string)$memberId] = true;
			}
			$entry = $terms[$memberId] ?? null;
			if ($entry === null || $entry['version'] === null) {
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
		ksort($members);

		// Member deductions (legacy atualizaDescontosLiquido / atualizaAdiantamentos): liquid
		// discounts and advances of the revenue month, deducted from the net of the members settled.
		$memberOfContact = [];
		$memberOfTaxId = [];
		foreach ($terms as $memberId => $entry) {
			$memberOfContact[(int)$entry['member']['contactId']] = (int)$memberId;
			$memberOfTaxId[TaxId::parse($entry['member']['taxId'])->digits] = (int)$memberId;
		}
		$deductions = $this->deductions->select($revenue, $events, [...array_values($documents), ...$due], $categories,
			['liquidDiscount' => $roles->liquidDiscountCategoryIds, 'memberAdvance' => $roles->memberAdvanceCategoryIds],
			$effective, $memberOfContact, $memberOfTaxId, $members);
		array_push($lines, ...$deductions['lines']);
		array_push($blockers, ...$deductions['blockers']);
		array_push($warnings, ...$deductions['warnings']);

		$internalMembers = array_keys($internalMembers);
		sort($internalMembers, SORT_STRING);
		$internalMembers = array_map('strval', $internalMembers);

		// Tax period boundary (legacy docs/tax-period-boundary.md): the taxes use
		// the tables of the worked month; publication must be reviewed when the
		// expected payment (two months later) falls in another year.
		$natural = array_filter($members, static fn (array $m): bool => strlen($m['taxId']) === 11);
		if ($natural !== [] && substr(self::shift($competence, 2), 0, 4) !== substr($competence, 0, 4)) {
			$warnings[] = ['code' => 'tax_year_boundary', 'reference' => self::shift($competence, 2)];
		}
		$annual = $this->frraSettlement($spaceId, $competence);
		self::frraReleases($annual, $members, $competence, $lines, $warnings);

		$input = null;
		if ($blockers === []) {
			$input = new CompetenceInput(
				competence: $revenue,
				receipts: $classified['receipts'],
				customerCosts: $classified['customerCosts'],
				internalExpenses: $classified['internalExpenses'],
				work: $work,
				internalMembers: $internalMembers,
				surplusDistributed: $classified['surplus'],
				referencePercent: $settings->referencePercent,
				capMultiplier: $settings->capMultiplier,
				businessDays: self::businessDays($competence),
				hoursPerDay: $settings->hoursPerDay,
			);
		}
		$policy = ['frraDivisor' => $settings->frraDivisor, 'allowancePercent' => $settings->allowancePercent];
		$hash = hash('sha256', json_encode([
			'kernel' => Formulas::KERNEL_VERSION,
			'impostos' => self::impostosReference(),
			'competence' => $competence,
			'revenueCompetence' => $revenue,
			// The model is implied by the kernel: runs calculated before it existed keep their hash.
			'settings' => array_diff_key($settings->toArray(), ['productionModel' => true]),
			// The member deduction roles only when configured: other runs keep their hash.
			'roles' => $roles->hashArray(),
			'receipts' => $classified['receipts'],
			'customerCosts' => $classified['customerCosts'],
			'internalExpenses' => $classified['internalExpenses'],
			'surplus' => $classified['surplus'],
			'work' => $work,
			'internalMembers' => $internalMembers,
			'members' => $members,
			'lines' => $lines,
			'blockers' => $blockers,
			'warnings' => $warnings,
			// Only when an entry names one: runs without sector customers keep their hash.
		] + ($sectorContacts === [] ? [] : ['sectorContacts' => $sectorContacts])
			// Only in the FRRA settlement month: the other months keep their hash.
			+ ($annual === null ? [] : ['annualFrra' => $annual]),
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

		return [
			'competence' => $competence,
			'revenueCompetence' => $revenue,
			'input' => $input,
			'model' => ModuleSettings::REVENUE_DISTRIBUTION,
			'valued' => null,
			'entriesDigest' => null,
			'lines' => $lines,
			'blockers' => $blockers,
			'warnings' => $warnings,
			'members' => $members,
			'deductions' => $deductions['members'],
			'policy' => $policy,
			'hash' => $hash,
			'overrides' => $overrides,
			'annualFrra' => $annual,
		];
	}

	/**
	 * Valued production entries model: each member's production is the sum
	 * of the competence's valued entries (all sources). No receipt, cost or
	 * override is read and no distribution kernel runs. One line per entry
	 * (kind valued_entry, amount = the entry's value); the imported hours are
	 * shown as work_info lines (amount 0), information only. Blockers: no
	 * entry (no_valued_entries), an entry's member unknown
	 * (entry_member_not_found), without terms valid in the competence
	 * (member_terms_missing) or inactive (member_inactive), an entry's
	 * contact unknown to LibreFinance (entry_contact_not_found).
	 *
	 * @return array<string, mixed> same shape as assemble()
	 */
	private function assembleValued(int $spaceId, string $competence): array {
		$revenue = self::shift($competence, 1);
		$settings = $this->settings->settings($spaceId);
		$entries = $this->entries->forCompetence($spaceId, $competence);
		$blockers = [];
		$warnings = [];
		if ($entries === []) {
			$blockers[] = ['code' => 'no_valued_entries', 'reference' => $competence];
		}
		$terms = [];
		foreach ($this->members->list($spaceId, $competence)['members'] as $entry) {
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
		foreach ($this->hours->kernelWork($spaceId, $competence) as $row) {
			$lines[] = ['kind' => 'work_info', 'key' => 'work:' . $row['customer'] . ':' . $row['member'], 'identity' => null,
				'eventKeys' => [], 'documentId' => null, 'journalId' => null, 'categoryId' => null,
				'contactId' => (int)$row['customer'], 'memberId' => (int)$row['member'], 'bookedOn' => null,
				'amountCents' => 0, 'fixedDiscountPercent' => null, 'reason' => null,
				'detail' => ['seconds' => $row['seconds'], 'informational' => true]];
		}

		$natural = array_filter($members, static fn (array $m): bool => strlen($m['taxId']) === 11);
		if ($natural !== [] && substr(self::shift($competence, 2), 0, 4) !== substr($competence, 0, 4)) {
			$warnings[] = ['code' => 'tax_year_boundary', 'reference' => self::shift($competence, 2)];
		}
		$annual = $this->frraSettlement($spaceId, $competence);
		self::frraReleases($annual, $members, $competence, $lines, $warnings);
		$digest = ProductionEntryService::digestOf($entries);
		$hash = hash('sha256', json_encode([
			'kernel' => Formulas::VALUED_KERNEL_VERSION,
			'impostos' => self::impostosReference(),
			'competence' => $competence,
			'revenueCompetence' => $revenue,
			'settings' => $settings->toArray(),
			'entries' => $digest,
			'members' => $members,
			'lines' => $lines,
			'blockers' => $blockers,
			'warnings' => $warnings,
		] + ($annual === null ? [] : ['annualFrra' => $annual]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

		return [
			'competence' => $competence,
			'revenueCompetence' => $revenue,
			'input' => null,
			'model' => ModuleSettings::VALUED_ENTRIES,
			'valued' => $blockers === [] ? $valued : null,
			'entriesDigest' => $digest,
			'lines' => $lines,
			'blockers' => $blockers,
			'warnings' => $warnings,
			'members' => $members,
			'deductions' => [],
			'policy' => ['frraDivisor' => $settings->frraDivisor, 'allowancePercent' => $settings->allowancePercent],
			'hash' => $hash,
			'overrides' => null,
			'annualFrra' => $annual,
		];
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

	/** Digest of the competence's valued entries, read again by the approval under its lock. */
	public function entriesDigest(int $spaceId, string $competence): string {
		return $this->entries->digest($spaceId, $competence);
	}

	/**
	 * Explicit overrides merged with the defaults read from the core custom
	 * fields of the window's documents (by their kind; applied to the document
	 * and inherited by each of its cash events, except the fields the
	 * document's explicit override sets) and journals (applied to every
	 * cash event of the journal, above the inherited document values),
	 * customer tax ids resolved to contacts (with a sector: through the sector
	 * contacts, those named returned in $sectorContacts as
	 * 'taxId|sector' → contact id). A custom field competence, or the
	 * document competence a payment without one of its own counts in, more
	 * than WINDOW_MONTHS from the entry's own month (booking month of an
	 * event, due month of a document) adds the blocker
	 * competence_out_of_window for every entry read (LegacyFields::outOfWindow).
	 * A core without the read API adds the warning custom_fields_unavailable
	 * and uses the explicit overrides only (the payment check still applies).
	 *
	 * @param array<string, array{competence: ?string, discountPercent: ?string, treatment: ?string, customerContactId: ?int}> $overrides
	 * @param list<array<string, mixed>> $events
	 * @param array<int, array<string, mixed>> $documents
	 * @param list<array<string, mixed>> $due
	 * @param array<int, true> $surplusCategories categories of the surplus role (InputClassifier::withRole)
	 * @param list<array{code: string, reference: string}> $blockers
	 * @param list<array{code: string, reference: string}> $warnings
	 * @param array<string, int> $sectorContacts
	 * @return array<string, array<string, mixed>>
	 */
	private function withCustomFields(int $spaceId, array $overrides, array $events, array $documents, array $due,
		array $surplusCategories, array &$blockers, array &$warnings, array &$sectorContacts): array {
		$ids = ['invoice' => [], 'bill' => [], 'journal' => []];
		$ownMonths = [];
		$kindOf = [];
		$byId = [];
		foreach ([...array_values($documents), ...$due] as $document) {
			$kind = (string)$document['kind'];
			$kindOf[(int)$document['id']] = $kind;
			$byId[(int)$document['id']] = $document;
			if (isset($ids[$kind])) {
				$ids[$kind][(int)$document['id']] = true;
			}
			if (($document['dueOn'] ?? null) !== null) {
				$ownMonths['document:' . (int)$document['id']] = substr((string)$document['dueOn'], 0, 7);
			}
		}
		$eventsOfJournal = [];
		$eventsOfDocument = [];
		$documentOf = [];
		foreach ($events as $event) {
			$key = (string)$event['eventKey'];
			$ownMonths['event:' . $key] = substr((string)$event['bookedOn'], 0, 7);
			if ($event['journalId'] !== null) {
				$ids['journal'][(int)$event['journalId']] = true;
				$eventsOfJournal[(int)$event['journalId']][] = $key;
			}
			if ($event['documentId'] !== null) {
				$eventsOfDocument[(int)$event['documentId']][] = $key;
				$documentOf['event:' . $key] = 'document:' . (int)$event['documentId'];
			}
		}
		if (!method_exists($this->finance, 'customFieldValues') || !method_exists($this->finance, 'contactsByTaxIds')) {
			$warnings[] = ['code' => 'custom_fields_unavailable', 'reference' => 'core'];
			$merged = LegacyFields::merge($overrides, [], []);
			$ownMonths = self::withoutPaymentsOnly($ownMonths, $merged, $byId, $surplusCategories);
			array_push($blockers, ...LegacyFields::outOfWindow($merged, $ownMonths, self::WINDOW_MONTHS, $documentOf));
			return $merged;
		}
		$defaults = [];
		$inherited = [];
		$taxIds = [];
		foreach ($ids as $kind => $set) {
			$list = array_keys($set);
			sort($list);
			foreach (array_chunk($list, self::READ_CHUNK) as $chunk) {
				$values = $this->finance->customFieldValues($spaceId, Application::APP_ID, $kind, $chunk, LegacyFields::KEYS);
				foreach ($chunk as $id) {
					if (!isset($values[$id])) {
						continue;
					}
					$default = ['entity' => $kind . ':' . $id] + LegacyFields::defaults($kind . ':' . $id, $values[$id]);
					if ($default['customerTaxId'] !== null) {
						$taxIds[$default['customerTaxId']] = true;
					}
					if ($kind === 'journal') {
						foreach ($eventsOfJournal[$id] ?? [] as $eventKey) {
							$defaults['event:' . $eventKey] = $default;
						}
						continue;
					}
					$defaults['document:' . $id] = $default;
					if (($kindOf[$id] ?? null) === $kind && isset($eventsOfDocument[$id])) {
						// Legacy: a document's payments count by the document's values; a field the
						// document's explicit override sets is not inherited from its custom field.
						$inherit = self::withoutExplicit($default, $overrides['document:' . $id] ?? null);
						foreach ($eventsOfDocument[$id] as $eventKey) {
							$inherited['event:' . $eventKey] = $inherit;
						}
					}
				}
			}
		}
		$contacts = [];
		$list = array_keys($taxIds);
		sort($list, SORT_STRING);
		foreach (array_chunk(array_map('strval', $list), self::READ_CHUNK) as $chunk) {
			foreach ($this->finance->contactsByTaxIds($spaceId, Application::APP_ID, $chunk)['contacts'] ?? [] as $contact) {
				$contacts[(string)$contact['normalizedTaxId']][] = (int)$contact['id'];
			}
		}
		$named = [...array_values($defaults), ...array_values($inherited)];
		$sectors = [];
		foreach ($named as $default) {
			if ($default['customerTaxId'] !== null && $default['customerSector'] !== null) {
				$sectors = $this->sectors->lookup($spaceId);
				break;
			}
		}
		$sectorContacts = LegacyFields::sectorContactsUsed($named, $sectors);
		$merged = LegacyFields::merge($overrides, $defaults, $contacts, $inherited, $sectors);
		$ownMonths = self::withoutPaymentsOnly($ownMonths, $merged, $byId, $surplusCategories);
		array_push($blockers, ...LegacyFields::outOfWindow($merged, $ownMonths, self::WINDOW_MONTHS, $documentOf));
		return $merged;
	}

	/**
	 * The entries whose own competence can count money: a document's
	 * competence is not checked against the window when its money counts only
	 * through its payments (they are checked by their own months). A document
	 * counts by its competence (InputClassifier::dueDocument) only when it
	 * has no payment at all (paidMinor + historicalPaymentsMinor = 0: paid at
	 * face value, an unpaid bill), is include_pending (its unpaid remainder)
	 * or is a surplus invoice (face value). Whether a payment is read in the
	 * window does not matter: a paid document whose payments fall outside
	 * the window still counts only through them.
	 *
	 * @param array<string, string> $ownMonths override key → entry's own month
	 * @param array<string, array<string, mixed>> $merged merged overrides
	 * @param array<int, array<string, mixed>> $documents by id
	 * @param array<int, true> $surplusCategories
	 * @return array<string, string>
	 */
	private static function withoutPaymentsOnly(array $ownMonths, array $merged, array $documents,
		array $surplusCategories): array {
		foreach ($documents as $id => $document) {
			$byCompetence = (int)$document['paidMinor'] + (int)$document['historicalPaymentsMinor'] === 0
				|| ($merged['document:' . $id]['treatment'] ?? null) === 'include_pending'
				|| ($document['kind'] === 'invoice' && $document['categoryId'] !== null
					&& isset($surplusCategories[(int)$document['categoryId']]));
			if (!$byCompetence) {
				unset($ownMonths['document:' . $id]);
			}
		}
		return $ownMonths;
	}

	/**
	 * A document's custom field defaults without the fields its explicit
	 * override sets (the person superseded them for the document and so for
	 * what its payments inherit).
	 *
	 * @param array<string, mixed> $default
	 * @param array<string, mixed>|null $explicit
	 * @return array<string, mixed>
	 */
	public static function withoutExplicit(array $default, ?array $explicit): array {
		if ($explicit === null) {
			return $default;
		}
		foreach (['competence', 'discountPercent'] as $field) {
			if (($explicit[$field] ?? null) !== null) {
				$default[$field] = null;
			}
		}
		// "distinct" only acknowledges a duplicate pairing: a custom field treatment stays.
		if (!in_array($explicit['treatment'] ?? null, [null, 'distinct'], true)) {
			$default['treatment'] = null;
		}
		if (($explicit['customerContactId'] ?? null) !== null) {
			$default['customerTaxId'] = null;
			$default['customerSector'] = null;
		}
		return $default;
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
