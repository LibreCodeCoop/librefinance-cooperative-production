<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Production\Model;

use DateTimeImmutable;
use DomainException;
use LogicException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Application;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\CompetenceCalculator;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\CompetenceInput;
use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\ModuleSettings;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\TaxId;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\Formulas;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\InputClassifier;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\LegacyFields;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\MemberDeductions;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionContext;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionInput;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionModel;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionOutcome;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\InputAssembler;
use OCA\LibreFinanceCooperativeProduction\Service\Production\OverrideService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCA\LibreFinanceCooperativeProduction\Service\SectorContactService;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;

/**
 * Revenue distribution model (the LibreCode kernel): the competence's
 * receipts, customer costs, internal expenses and surplus are read from the
 * LibreFinance core (read-only FinanceApi readers) with the module
 * overrides and the core custom fields, the imported hours weight the
 * members, and the distribution kernel (CompetenceCalculator) gives each
 * member's production base and surplus share. Never writes. Registered by
 * this app's own listener.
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
 * reads the entry (competence_out_of_window). The approval digest covers the
 * explicit overrides only (read again under the workspace lock); the applied
 * adjustments, with their source, are part of the lines and so of the
 * hash. A customer tax id with a sector resolves through the workspace's
 * sector contacts (SectorContactService); the sector contacts the read
 * entries name are part of the hash too.
 */
final class RevenueDistributionModel implements ProductionModel {
	public const WINDOW_MONTHS = 3;
	/** Ids per FinanceApi read (its DOCUMENTS_MAX_IDS). */
	private const READ_CHUNK = 500;
	/** Drafts and cancelled documents are read only to show them as excluded lines. */
	private const DUE_STATUSES = ['draft', 'issued', 'partially_paid', 'paid', 'cancelled'];
	private const UNITS = ['reference_percent' => 'percent', 'effective_percent' => 'percent',
		'worked_seconds' => 'seconds', 'member_count' => 'count', 'business_days' => 'count', 'possible_hours' => 'hours'];

	public function __construct(
		private FinanceApi $finance,
		private SettingsService $settings,
		private OverrideService $overrides,
		private MemberService $members,
		private HoursService $hours,
		private RunRepository $runs,
		private SectorContactService $sectors,
		private InputClassifier $classifier = new InputClassifier(),
		private MemberDeductions $deductions = new MemberDeductions(),
		private CompetenceCalculator $calculator = new CompetenceCalculator(),
	) {
	}

	public function id(): string {
		return ModuleSettings::REVENUE_DISTRIBUTION;
	}

	public function contractVersion(): int {
		return ProductionModel::CONTRACT_VERSION;
	}

	public function kernelVersion(): string {
		return Formulas::KERNEL_VERSION;
	}

	/**
	 * The kernel input of the worked competence (payload: the
	 * CompetenceInput, null when blocked) with its lines, blockers and
	 * warnings, the member terms and deductions, and the hashed parts.
	 */
	public function assemble(ProductionContext $context, string $competence): ProductionInput {
		$spaceId = $context->spaceId;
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
				businessDays: InputAssembler::businessDays($competence),
				hoursPerDay: $settings->hoursPerDay,
			);
		}
		return new ProductionInput(
			revenueCompetence: $revenue,
			lines: $lines,
			blockers: $blockers,
			warnings: $warnings,
			members: $members,
			hashHead: [
				'kernel' => Formulas::KERNEL_VERSION,
				'impostos' => InputAssembler::impostosReference(),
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
			],
			deductions: $deductions['members'],
			// Only when an entry names one: runs without sector customers keep their hash.
			hashTail: $sectorContacts === [] ? [] : ['sectorContacts' => $sectorContacts],
			approvalDigest: self::digestOf($overrides),
			payload: $input,
		);
	}

	/**
	 * The distribution kernel: each member with hours or a base, in member
	 * id order, with the production base, surplus share and counted
	 * seconds. Memory: the kernel indicators before the module's totals
	 * (liquid discount and advance totals always listed) and the kernel
	 * values after them; the receipt lines get the kernel's allocated
	 * cost, discount and base.
	 */
	public function calculate(ProductionContext $context, ProductionInput $input): ProductionOutcome {
		$kernelInput = $input->payload;
		if (!$kernelInput instanceof CompetenceInput) {
			throw new LogicException('The revenue distribution input has no kernel input.');
		}
		$result = $this->calculator->calculate($kernelInput);
		$seconds = [];
		foreach ($kernelInput->work as $row) {
			$seconds[(int)$row['member']] = ($seconds[(int)$row['member']] ?? 0) + (int)$row['seconds'];
		}
		$ids = array_unique(array_merge(array_keys($seconds), array_map('intval', array_keys($result->memberBasesCents))));
		sort($ids);
		$members = [];
		foreach ($ids as $memberId) {
			$members[] = ['memberId' => $memberId,
				'productionCents' => (int)($result->memberBasesCents[(string)$memberId] ?? 0),
				'surplusCents' => (int)($result->surplusSharesCents[(string)$memberId] ?? 0),
				'seconds' => $seconds[$memberId] ?? 0];
		}
		$memory = [];
		foreach ($result->indicators as $key => $cents) {
			$memory[] = ['indicator' => $key, 'value' => (string)$cents, 'unit' => 'cents'];
		}
		$after = [];
		$values = [
			'reference_percent' => $result->referencePercent,
			'effective_percent' => $result->effectivePercent,
			'worked_seconds' => $result->workedSeconds,
			'member_count' => (string)$result->memberCount,
			'business_days' => (string)$result->businessDays,
			'possible_hours' => (string)$result->possibleHours,
		];
		foreach ($values as $key => $value) {
			$after[] = ['indicator' => $key, 'value' => self::trim((string)$value), 'unit' => self::UNITS[$key]];
		}
		$details = [];
		foreach ($input->lines as $i => $line) {
			$base = $result->receiptBases[$line['key']] ?? null;
			if ($base !== null && in_array($line['kind'], ['receipt', 'general_income'], true)) {
				$details[$i] = [
					'allocatedCostCents' => $base['allocatedCostCents'],
					'discountPercent' => self::trim((string)$base['discountPercent']),
					'base' => self::trim((string)$base['base']),
					'baseCents' => $base['baseCents'],
				];
			}
		}
		return new ProductionOutcome($members, $memory, $after, true, $details);
	}

	/** Digest of the explicit overrides: one saved after the calculation changes the inputs. */
	public function approvalDigest(ProductionContext $context, string $competence): ?string {
		return self::digestOf($this->overrides->forClassifier($context->spaceId));
	}

	public function assertApprovable(ProductionContext $context, int $runId): void {
	}

	/** @param array<string, array<string, mixed>> $overrides OverrideService::forClassifier() */
	public static function digestOf(array $overrides): string {
		return hash('sha256', json_encode($overrides, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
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

	/** Exact decimal without trailing zeros. */
	private static function trim(string $value): string {
		if (!str_contains($value, '.')) {
			return $value;
		}
		$value = rtrim(rtrim($value, '0'), '.');
		return $value === '-0' || $value === '' ? '0' : $value;
	}

	/** YYYY-MM shifted by a number of months. */
	private static function shift(string $competence, int $months): string {
		return InputAssembler::shift($competence, $months);
	}
}
