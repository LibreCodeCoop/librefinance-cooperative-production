<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Production;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Dependencies;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\CompetenceCalculator;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\CompetenceResult;
use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\ModuleSettings;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\Competence;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\Formulas;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\KernelFailure;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\MemberDeductions;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\AnnualFrra;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\MemberSettlement;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\SettlementInput;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\SettlementPolicy;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use Throwable;

/**
 * Production runs of a worked competence: calculation (idempotent by input
 * hash), approval (immutable afterwards; replacing an approved run needs an
 * explicit supersede), and the calculation memory. A run whose inputs or
 * kernel refuse the month is stored as blocked with its reasons and never
 * holds partial results. Callers pass the FinanceApi module gate first.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionRun from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionRunDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionRunList from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionRunMember from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionRunStatement from ResponseDefinitions
 */
final class RunService {
	private const DEDUCTION_KINDS = [MemberDeductions::KIND_LIQUID_DISCOUNT, MemberDeductions::KIND_ADVANCE];
	private const UNITS = ['reference_percent' => 'percent', 'effective_percent' => 'percent',
		'worked_seconds' => 'seconds', 'member_count' => 'count', 'business_days' => 'count', 'possible_hours' => 'hours'];

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $time,
		private InputAssembler $assembler,
		private RunRepository $runs,
		private OverrideService $overrides,
		private CompetenceCalculator $calculator = new CompetenceCalculator(),
		private MemberSettlement $settlement = new MemberSettlement(),
	) {
	}

	/** @return LibreFinanceCooperativeProductionRunList */
	public function list(int $spaceId, ?string $competence): array {
		if ($competence !== null) {
			$competence = Competence::parse($competence);
		}
		return ['competence' => $competence,
			'runs' => array_map(self::header(...), array_reverse($this->runs->runs($spaceId, $competence)))];
	}

	/**
	 * Calculate the worked competence from the current inputs. With the same
	 * inputs as a run that is not superseded, that run is returned unchanged
	 * (created false). Otherwise a new run is stored, calculated or blocked;
	 * earlier unapproved runs of the competence become superseded, an
	 * approved one stays approved until a new run is approved with supersede.
	 *
	 * @return array{created: bool, run: LibreFinanceCooperativeProductionRunDetail}
	 */
	public function calculate(int $spaceId, string $competence, string $uid): array {
		// The payroll taxes need librecodecoop/impostos: a package without it never records a blocked run.
		Dependencies::require();
		$assembled = $this->assembler->assemble($spaceId, $competence);
		$competence = $assembled['competence'];
		$same = $this->sameInputs($spaceId, $competence, $assembled['hash']);
		if ($same !== null) {
			return ['created' => false, 'run' => $this->get($spaceId, $same)];
		}

		$blockers = array_map(static fn (array $b): array => $b + ['message' => null], $assembled['blockers']);
		$valuedModel = $assembled['model'] === ModuleSettings::VALUED_ENTRIES;
		$result = null;
		$statements = [];
		$memory = null;
		if ($valuedModel && $blockers === [] && $assembled['valued'] !== null) {
			$statements = $this->valuedStatements($competence, $assembled);
			$memory = $this->valuedMemoryRows($assembled, $statements);
		} elseif ($blockers === [] && $assembled['input'] !== null) {
			try {
				$result = $this->calculator->calculate($assembled['input']);
				$statements = $this->statements($competence, $result, $assembled);
				$memory = $this->memoryRows($result, $statements);
			} catch (DomainException $e) {
				$blockers[] = ['code' => KernelFailure::code($e->getMessage()), 'reference' => $competence,
					'message' => $e->getMessage()];
				$result = null;
				$statements = [];
				$memory = null;
			}
		}
		if ($memory !== null && ($assembled['annualFrra'] ?? null) !== null) {
			$memory[] = ['indicator' => 'frra_release_total',
				'value' => (string)array_sum(array_map(static fn (array $m): int => (int)($m['annual_frra_cents'] ?? 0), $statements)),
				'unit' => 'cents'];
		}
		$status = $blockers === [] ? RunRepository::CALCULATED : RunRepository::BLOCKED;
		$now = $this->time->getTime();

		$this->db->beginTransaction();
		try {
			// Serialize the calculations of the competence and look again: a
			// concurrent calculation of the same inputs returns its run.
			$this->runs->lock($spaceId, $competence);
			$same = $this->sameInputs($spaceId, $competence, $assembled['hash']);
			if ($same !== null) {
				$this->db->commit();
				return ['created' => false, 'run' => $this->get($spaceId, $same)];
			}
			$runId = $this->runs->insertRun($spaceId, [
				'competence' => $competence,
				'revenue_competence' => $assembled['revenueCompetence'],
				'source' => RunRepository::SOURCE_CALCULATED,
				'status' => $status,
				'input_hash' => $assembled['hash'],
				'kernel_version' => $valuedModel ? Formulas::VALUED_KERNEL_VERSION : Formulas::KERNEL_VERSION,
				'blockers' => $blockers === [] ? null : json_encode($blockers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
				'warnings' => $assembled['warnings'] === [] ? null : json_encode($assembled['warnings'], JSON_THROW_ON_ERROR),
				'created_by' => $uid,
				'created_at' => $now,
			]);
			foreach ($this->runs->runs($spaceId, $competence) as $run) {
				if ((int)$run['id'] !== $runId && in_array($run['status'], [RunRepository::CALCULATED, RunRepository::BLOCKED], true)) {
					$this->runs->updateRun($spaceId, (int)$run['id'], (string)$run['status'],
						['status' => RunRepository::SUPERSEDED, 'superseded_by' => $runId, 'superseded_at' => $now]);
				}
			}
			$this->runs->insertRows('lfcp_run_lines', $spaceId, $runId, $this->lineRows($assembled['lines'], $result));
			if ($memory !== null) {
				$this->runs->insertRows('lfcp_run_memory', $spaceId, $runId, $memory);
				$this->runs->insertRows('lfcp_run_members', $spaceId, $runId, $statements);
			}
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			$e = self::concurrent($e);
			if ($e->getMessage() === 'concurrent_change') {
				// Lost the race that created the competence's guard row: the winner may hold these inputs.
				$same = $this->sameInputs($spaceId, $competence, $assembled['hash']);
				if ($same !== null) {
					return ['created' => false, 'run' => $this->get($spaceId, $same)];
				}
			}
			throw $e;
		}
		return ['created' => true, 'run' => $this->get($spaceId, $runId)];
	}

	/**
	 * Approve a calculated run. The inputs are assembled again and must still
	 * hash the same (inputs_changed otherwise). When the competence already has
	 * an approved run, approval needs $supersede, and that run becomes
	 * superseded. An approved run is never changed again.
	 *
	 * The approved state is read and changed inside one transaction that holds
	 * the workspace lock and the competence's guard row (lfcp_closings), so two
	 * approvals or imports never close the same competence twice; the
	 * overrides are read again under that lock (inputs_changed when they
	 * differ from the assembled ones); the
	 * appropriation of other competences is read again under that lock and no
	 * receipt identity may end above its face value (over_appropriated).
	 *
	 * @return LibreFinanceCooperativeProductionRunDetail
	 */
	public function approve(int $spaceId, int $runId, bool $supersede, string $uid): array {
		$run = $this->runs->run($spaceId, $runId);
		self::requireCalculated($run);
		$competence = (string)$run['competence'];
		$assembled = $this->assembler->assemble($spaceId, $competence);
		if (!hash_equals((string)$run['input_hash'], $assembled['hash'])) {
			throw new DomainException('inputs_changed');
		}
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			$this->runs->lock($spaceId, RunRepository::SPACE_LOCK);
			$closing = $this->runs->lock($spaceId, $competence);
			self::requireCalculated($this->runs->run($spaceId, $runId));
			// Override changes take the workspace lock too: one saved between
			// the assembly and this lock changes the inputs.
			if ($assembled['overrides'] !== null && $this->overrides->forClassifier($spaceId) !== $assembled['overrides']) {
				throw new DomainException('inputs_changed');
			}
			// Valued entries posted between the assembly and this lock change the inputs
			// (posts and deletions take the competence's guard row held here).
			if ($assembled['entriesDigest'] !== null
				&& !hash_equals($assembled['entriesDigest'], $this->assembler->entriesDigest($spaceId, $competence))) {
				throw new DomainException('inputs_changed');
			}
			// The FRRA year's approved runs (approvals take the workspace lock held here).
			if ($this->assembler->frraSettlement($spaceId, $competence) !== ($assembled['annualFrra'] ?? null)) {
				throw new DomainException('inputs_changed');
			}
			$this->requireFrraYearOpen($spaceId, $competence, $runId);
			if ($closing['approvedRunId'] !== null && !$supersede) {
				throw new DomainException('competence_already_approved');
			}
			if ($this->runs->updateRun($spaceId, $runId, RunRepository::CALCULATED,
				['status' => RunRepository::APPROVED, 'approved_by' => $uid, 'approved_at' => $now]) !== 1) {
				throw new DomainException('concurrent_change');
			}
			if ($closing['approvedRunId'] !== null && $this->runs->updateRun($spaceId, $closing['approvedRunId'],
				RunRepository::APPROVED, ['status' => RunRepository::SUPERSEDED, 'superseded_by' => $runId,
					'superseded_at' => $now]) !== 1) {
				throw new DomainException('concurrent_change');
			}
			$this->runs->close($spaceId, $competence, $closing['version'], $runId);
			$this->requireWithinFace($spaceId, $competence, $runId);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw self::concurrent($e);
		}
		return $this->get($spaceId, $runId);
	}

	/**
	 * Legacy FRRA::save refuses a monthly reserve once the year's closing
	 * exists: a run whose natural persons keep a reserve is not approved
	 * while the settlement month of its FRRA year has an approved run (that
	 * run released the year's reserve without it): frra_year_settled.
	 */
	private function requireFrraYearOpen(int $spaceId, string $competence, int $runId): void {
		$month = $this->assembler->frraPaymentMonth($spaceId);
		if (AnnualFrra::isSettlement($competence, $month)) {
			return;
		}
		$reserve = false;
		foreach ($this->runs->rows('lfcp_run_members', $spaceId, $runId) as $m) {
			if (strlen((string)$m['tax_id']) === 11 && (int)($m['frra_cents'] ?? 0) > 0) {
				$reserve = true;
				break;
			}
		}
		if ($reserve && $this->runs->isApproved($spaceId, AnnualFrra::settlementOf($competence, $month))) {
			throw new DomainException('frra_year_settled');
		}
	}

	/** @param array<string, mixed> $run */
	private static function requireCalculated(array $run): void {
		match ($run['status']) {
			RunRepository::CALCULATED => null,
			RunRepository::BLOCKED => throw new DomainException('run_blocked'),
			RunRepository::APPROVED => throw new DomainException('run_already_approved'),
			default => throw new DomainException('run_superseded'),
		};
	}

	/** The run of the competence that is not superseded and has these inputs, if any. */
	private function sameInputs(int $spaceId, string $competence, string $hash): ?int {
		foreach (array_reverse($this->runs->runs($spaceId, $competence)) as $run) {
			if ($run['source'] === RunRepository::SOURCE_CALCULATED && $run['status'] !== RunRepository::SUPERSEDED
				&& hash_equals((string)$run['input_hash'], $hash)) {
				return (int)$run['id'];
			}
		}
		return null;
	}

	/**
	 * Appropriation check under the workspace lock: for every receipt identity
	 * of the run, what approved runs of other competences appropriated plus
	 * what this run distributes stays within the face value it was read with.
	 */
	private function requireWithinFace(int $spaceId, string $competence, int $runId): void {
		$prior = $this->runs->appropriated($spaceId, $competence);
		$mine = [];
		$face = [];
		foreach ($this->runs->rows('lfcp_run_lines', $spaceId, $runId) as $row) {
			if ($row['identity'] === null || !in_array($row['kind'], ['receipt', 'general_income'], true)) {
				continue;
			}
			$identity = (string)$row['identity'];
			$mine[$identity] = ($mine[$identity] ?? 0) + (int)$row['amount_cents'];
			$detail = ($row['detail'] ?? null) === null ? [] : json_decode((string)$row['detail'], true, 8, JSON_THROW_ON_ERROR);
			if (isset($detail['faceCents'])) {
				$face[$identity] = (int)$detail['faceCents'];
			}
		}
		foreach ($mine as $identity => $cents) {
			if (isset($face[$identity]) && ($prior[$identity] ?? 0) + $cents > $face[$identity]) {
				throw new DomainException('over_appropriated');
			}
		}
	}

	/** A unique-key violation, deadlock or lock wait timeout of a concurrent writer is concurrent_change. */
	private static function concurrent(Throwable $e): Throwable {
		return RunRepository::concurrent($e);
	}

	/**
	 * The run with its full calculation memory: every indicator with its
	 * formula key, every input line with its core ids, every member statement.
	 *
	 * @return LibreFinanceCooperativeProductionRunDetail
	 */
	public function get(int $spaceId, int $runId): array {
		$run = $this->runs->run($spaceId, $runId);
		$valued = self::isValued($run);
		$formulas = $valued ? Formulas::VALUED_INDICATORS + Formulas::INDICATORS : Formulas::INDICATORS + Formulas::VALUES;
		return [
			'run' => self::header($run),
			'indicators' => array_map(static fn (array $r): array => [
				'key' => (string)$r['indicator'],
				'value' => (string)$r['value'],
				'unit' => (string)$r['unit'],
				'formula' => $formulas[(string)$r['indicator']]
					?? (str_starts_with((string)$r['indicator'], Formulas::VALUED_SOURCE_PREFIX) ? Formulas::VALUED_SOURCE_FORMULA : null),
			], $this->runs->rows('lfcp_run_memory', $spaceId, $runId)),
			'lines' => array_map(self::line(...), $this->runs->rows('lfcp_run_lines', $spaceId, $runId)),
			'members' => array_map(self::member(...), $this->runs->rows('lfcp_run_members', $spaceId, $runId)),
			'memberFormulas' => self::memberFormulas($run),
		];
	}

	/**
	 * One member's statement in a run, with the work lines that weighted it.
	 *
	 * @return LibreFinanceCooperativeProductionRunStatement
	 */
	public function statement(int $spaceId, int $runId, int $memberId): array {
		$run = $this->runs->run($spaceId, $runId);
		$rows = $this->runs->rows('lfcp_run_members', $spaceId, $runId, $memberId);
		if ($rows === []) {
			throw new DomainException('member_not_found');
		}
		$lines = array_values(array_map(self::line(...), array_filter($this->runs->rows('lfcp_run_lines', $spaceId, $runId, $memberId),
			static fn (array $l): bool => (int)($l['member_id'] ?? 0) === $memberId)));
		$deduction = static fn (array $l): bool => in_array($l['kind'], self::DEDUCTION_KINDS, true)
			|| (($l['detail'] instanceof \stdClass ? null : ($l['detail']['deduction'] ?? null)) !== null);
		$work = array_values(array_filter($lines, static fn (array $l): bool => !$deduction($l)));
		$statement = [
			'run' => self::header($run),
			'member' => self::member($rows[0]),
			'work' => $work,
			// The liquid discounts and advances read for the member, counted or excluded with the reason.
			'deductions' => array_values(array_filter($lines, $deduction)),
			'formulas' => self::memberFormulas($run),
		];
		if (self::isValued($run)) {
			$statement['valued'] = self::valuedGroups($work);
		}
		return $statement;
	}

	/** @param array<string, mixed> $run */
	private static function isValued(array $run): bool {
		return (string)$run['kernel_version'] === Formulas::VALUED_KERNEL_VERSION;
	}

	/**
	 * @param array<string, mixed> $run
	 * @return array<string, string>
	 */
	private static function memberFormulas(array $run): array {
		return self::isValued($run) ? ['production' => Formulas::VALUED_MEMBER_PRODUCTION] + Formulas::MEMBER : Formulas::MEMBER;
	}

	/**
	 * The member's valued entries summed per client contact, contract and
	 * units kind, in the order they first appear.
	 *
	 * @param list<array<string, mixed>> $work lines of the member
	 * @return list<array{contactId: int, contractRef: ?string, unitsKind: string, units: string, entryCount: int, amountCents: int}>
	 */
	private static function valuedGroups(array $work): array {
		$groups = [];
		foreach ($work as $line) {
			if ($line['kind'] !== 'valued_entry') {
				continue;
			}
			$detail = (array)$line['detail'];
			$ref = isset($detail['contractRef']) ? (string)$detail['contractRef'] : null;
			$kind = (string)($detail['unitsKind'] ?? 'units');
			$key = json_encode([$line['contactId'], $ref, $kind], JSON_THROW_ON_ERROR);
			$groups[$key] ??= ['contactId' => (int)$line['contactId'], 'contractRef' => $ref, 'unitsKind' => $kind,
				'units' => '0', 'entryCount' => 0, 'amountCents' => 0];
			$groups[$key]['units'] = self::trim(bcadd($groups[$key]['units'], (string)($detail['units'] ?? '0'), 6));
			$groups[$key]['entryCount']++;
			$groups[$key]['amountCents'] += (int)$line['amountCents'];
		}
		return array_values($groups);
	}

	/**
	 * Member statements: production base (with surplus share) settled with the
	 * LibreCode policy and the INSS/IRPF tables of the worked month.
	 *
	 * @param array<string, mixed> $assembled
	 * @return list<array<string, mixed>> lfcp_run_members rows
	 */
	private function statements(string $competence, CompetenceResult $result, array $assembled): array {
		[$year, $month] = array_map('intval', explode('-', $competence));
		$policy = new SettlementPolicy($assembled['policy']['frraDivisor'], $assembled['policy']['allowancePercent']);
		$seconds = [];
		foreach ($assembled['input']->work as $row) {
			$seconds[(int)$row['member']] = ($seconds[(int)$row['member']] ?? 0) + (int)$row['seconds'];
		}
		$releases = self::releases($assembled['lines']);
		$ids = array_unique(array_merge(array_keys($seconds), array_map('intval', array_keys($result->memberBasesCents))));
		sort($ids);
		$out = [];
		foreach ($ids as $memberId) {
			$terms = $assembled['members'][$memberId] ?? null;
			if ($terms === null) {
				throw new DomainException('Cooperado sem termos vigentes na competência.');
			}
			$out[] = $this->settle($memberId, $terms, (int)($result->memberBasesCents[(string)$memberId] ?? 0),
				(int)($result->surplusSharesCents[(string)$memberId] ?? 0), $seconds[$memberId] ?? 0, null,
				$year, $month, $policy, $assembled['deductions'][$memberId] ?? null, $assembled['annualFrra'] ?? null,
				$releases[$memberId] ?? 0);
		}
		return $out;
	}

	/**
	 * Member statements of the valued production entries model: each
	 * member's production is the sum of its valued entries, settled exactly
	 * as a distributed base (MemberSettlement, terms of the worked month).
	 * Hours are information only; shifts count the units of the member's
	 * entries in shifts when they are whole.
	 *
	 * @param array<string, mixed> $assembled
	 * @return list<array<string, mixed>> lfcp_run_members rows
	 */
	private function valuedStatements(string $competence, array $assembled): array {
		[$year, $month] = array_map('intval', explode('-', $competence));
		$policy = new SettlementPolicy($assembled['policy']['frraDivisor'], $assembled['policy']['allowancePercent']);
		$seconds = [];
		$shifts = [];
		foreach ($assembled['lines'] as $line) {
			$memberId = (int)$line['memberId'];
			if ($line['kind'] === 'work_info') {
				$seconds[$memberId] = ($seconds[$memberId] ?? 0) + (int)$line['detail']['seconds'];
			} elseif ($line['kind'] === 'valued_entry' && $line['detail']['unitsKind'] === 'shifts') {
				$shifts[$memberId] = bcadd($shifts[$memberId] ?? '0', (string)$line['detail']['units'], 6);
			}
		}
		$releases = self::releases($assembled['lines']);
		$out = [];
		foreach ($assembled['valued'] as $memberId => $cents) {
			$terms = $assembled['members'][$memberId] ?? null;
			if ($terms === null) {
				throw new DomainException('Cooperado sem termos vigentes na competência.');
			}
			$whole = isset($shifts[$memberId]) && bccomp($shifts[$memberId], bcadd($shifts[$memberId], '0', 0), 6) === 0
				? (int)bcadd($shifts[$memberId], '0', 0) : null;
			$out[] = $this->settle((int)$memberId, $terms, (int)$cents, 0, $seconds[$memberId] ?? 0, $whole,
				$year, $month, $policy, null, $assembled['annualFrra'] ?? null, $releases[(int)$memberId] ?? 0);
		}
		return $out;
	}

	/**
	 * The FRRA the settlement month releases per member: the sum of its
	 * frra_release lines.
	 *
	 * @param list<array<string, mixed>> $lines
	 * @return array<int, int>
	 */
	private static function releases(array $lines): array {
		$out = [];
		foreach ($lines as $line) {
			if ($line['kind'] === 'frra_release') {
				$out[(int)$line['memberId']] = ($out[(int)$line['memberId']] ?? 0) + (int)$line['amountCents'];
			}
		}
		return $out;
	}

	/**
	 * One member's statement row: the base settled with the policy, the
	 * member terms, the INSS/IRPF tables of the worked month and the
	 * member's liquid discounts and advances of the revenue month
	 * (MemberDeductions; they reduce the net only). In the FRRA settlement
	 * month a natural person's release (the year's earlier reserves plus the
	 * month's own) is added to the taxable gross and the net, taxed with the
	 * tables of the payment month (legacy Values::applyAnnualFrra); the base,
	 * allowance, own FRRA and deductions are unchanged.
	 *
	 * @param array{taxId: string, dependents: int, weight: string, capitalDeductionMinor: int} $terms
	 * @param array{liquidDiscountCents: int, advancesCents: list<int>}|null $deductions
	 * @param ?array<string, mixed> $annual InputAssembler::frraSettlement()
	 * @return array<string, mixed> lfcp_run_members row
	 */
	private function settle(int $memberId, array $terms, int $base, int $surplus, int $seconds, ?int $shifts,
		int $year, int $month, SettlementPolicy $policy, ?array $deductions = null, ?array $annual = null,
		int $release = 0): array {
		$input = new SettlementInput(
			taxId: $terms['taxId'],
			baseCents: $base,
			workYear: $year,
			workMonth: $month,
			dependents: $terms['dependents'],
			liquidDiscountCents: $deductions['liquidDiscountCents'] ?? 0,
			advancesCents: $deductions['advancesCents'] ?? [],
			capitalDeductionCents: $terms['capitalDeductionMinor'],
		);
		$s = $this->settlement->settle($input, $policy);
		$annualCents = null;
		if ($annual !== null && $s->naturalPerson) {
			$annualCents = $release + $s->frraCents;
			$s = $this->settlement->settle(new SettlementInput(
				taxId: $input->taxId,
				baseCents: $input->baseCents,
				workYear: $year,
				workMonth: $month,
				dependents: $input->dependents,
				liquidDiscountCents: $input->liquidDiscountCents,
				advancesCents: $input->advancesCents,
				annualFrraPaymentCents: $annualCents,
				capitalDeductionCents: $input->capitalDeductionCents,
				lockedFrraCents: $s->frraCents,
				taxYear: (int)$annual['taxYear'],
				taxMonth: (int)$annual['taxMonth'],
			), $policy);
		}
		$other = $s->liquidDiscountCents + $s->advancesCents + $s->capitalDeductionCents;
		return [
			'member_id' => $memberId,
			'tax_id' => $terms['taxId'],
			'seconds' => $seconds,
			'shifts' => $shifts,
			'weight' => $terms['weight'],
			'dependents' => $terms['dependents'],
			'production_cents' => $base,
			'surplus_cents' => $surplus,
			'frra_cents' => $s->frraCents,
			'allowance_cents' => $s->allowanceCents,
			'gross_cents' => $s->grossCents,
			'taxable_cents' => $s->taxableGrossCents,
			'inss_cents' => $s->inssCents,
			'irpf_base_cents' => $s->irpfBaseCents,
			'irpf_cents' => $s->irpfCents,
			'other_discounts_cents' => $other,
			'liquid_discount_cents' => $s->liquidDiscountCents,
			'advances_cents' => $s->advancesCents,
			'capital_cents' => $s->capitalDeductionCents,
			'annual_frra_cents' => $annualCents,
			'discounts_cents' => $base + ($annualCents ?? 0) - $s->netCents,
			'net_cents' => $s->netCents,
			'transfer_cents' => $s->netCents,
			'tax_year' => $s->taxYear,
			'tax_month' => $s->taxMonth,
		];
	}

	/**
	 * Memory of a valued run: total valued production, entry and member
	 * counts, the total per source, the informational worked seconds, and
	 * the distributed and capital totals of the statements.
	 *
	 * @param array<string, mixed> $assembled
	 * @param list<array<string, mixed>> $statements
	 * @return list<array{indicator: string, value: string, unit: string}>
	 */
	private function valuedMemoryRows(array $assembled, array $statements): array {
		$total = 0;
		$count = 0;
		$seconds = 0;
		$sources = [];
		foreach ($assembled['lines'] as $line) {
			if ($line['kind'] === 'valued_entry') {
				$total += (int)$line['amountCents'];
				$count++;
				$source = (string)$line['detail']['source'];
				$sources[$source] = ($sources[$source] ?? 0) + (int)$line['amountCents'];
			} elseif ($line['kind'] === 'work_info') {
				$seconds += (int)$line['detail']['seconds'];
			}
		}
		ksort($sources, SORT_STRING);
		$rows = [
			['indicator' => 'valued_production_total', 'value' => (string)$total, 'unit' => 'cents'],
			['indicator' => 'valued_entry_count', 'value' => (string)$count, 'unit' => 'count'],
			['indicator' => 'valued_member_count', 'value' => (string)count($statements), 'unit' => 'count'],
		];
		foreach ($sources as $source => $cents) {
			$rows[] = ['indicator' => Formulas::VALUED_SOURCE_PREFIX . $source, 'value' => (string)$cents, 'unit' => 'cents'];
		}
		$rows[] = ['indicator' => 'worked_seconds', 'value' => (string)$seconds, 'unit' => 'seconds'];
		$rows[] = ['indicator' => 'distributed_total',
			'value' => (string)array_sum(array_column($statements, 'production_cents')), 'unit' => 'cents'];
		$rows[] = ['indicator' => 'capital_total',
			'value' => (string)array_sum(array_column($statements, 'capital_cents')), 'unit' => 'cents'];
		return $rows;
	}

	/**
	 * @param list<array<string, mixed>> $statements
	 * @return list<array{indicator: string, value: string, unit: string}>
	 */
	private function memoryRows(CompetenceResult $result, array $statements): array {
		$rows = [];
		foreach ($result->indicators as $key => $cents) {
			$rows[] = ['indicator' => $key, 'value' => (string)$cents, 'unit' => 'cents'];
		}
		$rows[] = ['indicator' => 'distributed_total',
			'value' => (string)array_sum(array_column($statements, 'production_cents')), 'unit' => 'cents'];
		$rows[] = ['indicator' => 'capital_total',
			'value' => (string)array_sum(array_column($statements, 'capital_cents')), 'unit' => 'cents'];
		$rows[] = ['indicator' => 'liquid_discount_total',
			'value' => (string)array_sum(array_column($statements, 'liquid_discount_cents')), 'unit' => 'cents'];
		$rows[] = ['indicator' => 'advances_total',
			'value' => (string)array_sum(array_column($statements, 'advances_cents')), 'unit' => 'cents'];
		$values = [
			'reference_percent' => $result->referencePercent,
			'effective_percent' => $result->effectivePercent,
			'worked_seconds' => $result->workedSeconds,
			'member_count' => (string)$result->memberCount,
			'business_days' => (string)$result->businessDays,
			'possible_hours' => (string)$result->possibleHours,
		];
		foreach ($values as $key => $value) {
			$rows[] = ['indicator' => $key, 'value' => self::trim((string)$value), 'unit' => self::UNITS[$key]];
		}
		return $rows;
	}

	/**
	 * @param list<array<string, mixed>> $lines
	 * @return list<array<string, mixed>> lfcp_run_lines rows
	 */
	private function lineRows(array $lines, ?CompetenceResult $result): array {
		$rows = [];
		foreach ($lines as $i => $line) {
			$detail = array_filter([
				'eventKeys' => $line['eventKeys'] === [] ? null : $line['eventKeys'],
				'bookedOn' => $line['bookedOn'],
				'fixedDiscountPercent' => $line['fixedDiscountPercent'],
				'reason' => $line['reason'],
				'faceCents' => $line['faceCents'] ?? null,
				'gross' => isset($line['gross']) ? self::trim($line['gross']) : null,
				'taxTotal' => isset($line['taxTotal']) ? self::trim($line['taxTotal']) : null,
				'adjustments' => $line['adjustments'] ?? null,
			], static fn (mixed $v): bool => $v !== null) + ($line['detail'] ?? []);
			$base = $result?->receiptBases[$line['key']] ?? null;
			if ($base !== null && in_array($line['kind'], ['receipt', 'general_income'], true)) {
				$detail['allocatedCostCents'] = $base['allocatedCostCents'];
				$detail['discountPercent'] = self::trim((string)$base['discountPercent']);
				$detail['base'] = self::trim((string)$base['base']);
				$detail['baseCents'] = $base['baseCents'];
			}
			$rows[] = [
				'line_no' => $i + 1,
				'kind' => $line['kind'],
				'line_key' => $line['key'],
				'identity' => $line['identity'],
				'document_id' => $line['documentId'],
				'journal_id' => $line['journalId'],
				'category_id' => $line['categoryId'],
				'contact_id' => $line['contactId'],
				'member_id' => $line['memberId'] ?? null,
				'amount_cents' => $line['amountCents'],
				'detail' => $detail === [] ? null : json_encode($detail, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
			];
		}
		return $rows;
	}

	/** Exact decimal without trailing zeros. */
	private static function trim(string $value): string {
		if (!str_contains($value, '.')) {
			return $value;
		}
		$value = rtrim(rtrim($value, '0'), '.');
		return $value === '-0' || $value === '' ? '0' : $value;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return LibreFinanceCooperativeProductionRun
	 */
	public static function header(array $row): array {
		$decode = static fn (mixed $v): array => $v === null || $v === '' ? [] : json_decode((string)$v, true, 8, JSON_THROW_ON_ERROR);
		return [
			'id' => (int)$row['id'],
			'competence' => (string)$row['competence'],
			'revenueCompetence' => (string)$row['revenue_competence'],
			'source' => $row['source'] === RunRepository::SOURCE_IMPORTED ? 'imported' : 'calculated',
			'status' => match ((string)$row['status']) {
				RunRepository::BLOCKED => 'blocked',
				RunRepository::APPROVED => 'approved',
				RunRepository::SUPERSEDED => 'superseded',
				default => 'calculated',
			},
			'inputHash' => (string)$row['input_hash'],
			'kernelVersion' => (string)$row['kernel_version'],
			'importSource' => ($row['import_source'] ?? null) === null ? null : (string)$row['import_source'],
			'externalKey' => ($row['external_key'] ?? null) === null ? null : (string)$row['external_key'],
			'blockers' => array_map(static fn (array $b): array => ['code' => (string)$b['code'],
				'reference' => (string)$b['reference'], 'message' => isset($b['message']) ? (string)$b['message'] : null],
				$decode($row['blockers'] ?? null)),
			'warnings' => array_map(static fn (array $w): array => ['code' => (string)$w['code'],
				'reference' => (string)$w['reference']], $decode($row['warnings'] ?? null)),
			'createdBy' => (string)$row['created_by'],
			'createdAt' => (int)$row['created_at'],
			'approvedBy' => ($row['approved_by'] ?? null) === null ? null : (string)$row['approved_by'],
			'approvedAt' => ($row['approved_at'] ?? null) === null ? null : (int)$row['approved_at'],
			'supersededBy' => ($row['superseded_by'] ?? null) === null ? null : (int)$row['superseded_by'],
			'supersededAt' => ($row['superseded_at'] ?? null) === null ? null : (int)$row['superseded_at'],
		];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function line(array $row): array {
		$detail = ($row['detail'] ?? null) === null || $row['detail'] === '' ? [] : json_decode((string)$row['detail'], true, 8, JSON_THROW_ON_ERROR);
		$int = static fn (mixed $v): ?int => $v === null ? null : (int)$v;
		return [
			'lineNo' => (int)$row['line_no'],
			'kind' => (string)$row['kind'],
			'key' => (string)$row['line_key'],
			'identity' => ($row['identity'] ?? null) === null ? null : (string)$row['identity'],
			'documentId' => $int($row['document_id'] ?? null),
			'journalId' => $int($row['journal_id'] ?? null),
			'categoryId' => $int($row['category_id'] ?? null),
			'contactId' => $int($row['contact_id'] ?? null),
			'memberId' => $int($row['member_id'] ?? null),
			'amountCents' => (int)$row['amount_cents'],
			'detail' => $detail === [] ? new \stdClass() : $detail,
		];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return LibreFinanceCooperativeProductionRunMember
	 */
	private static function member(array $row): array {
		$int = static fn (mixed $v): ?int => $v === null ? null : (int)$v;
		return [
			'memberId' => (int)$row['member_id'],
			'taxId' => (string)$row['tax_id'],
			'seconds' => (int)$row['seconds'],
			'shifts' => $int($row['shifts'] ?? null),
			'weight' => ($row['weight'] ?? null) === null ? null : (string)$row['weight'],
			'dependents' => $int($row['dependents'] ?? null),
			'productionCents' => (int)$row['production_cents'],
			'surplusCents' => $int($row['surplus_cents'] ?? null),
			'frraCents' => $int($row['frra_cents'] ?? null),
			'allowanceCents' => $int($row['allowance_cents'] ?? null),
			'grossCents' => $int($row['gross_cents'] ?? null),
			'taxableCents' => $int($row['taxable_cents'] ?? null),
			'inssCents' => $int($row['inss_cents'] ?? null),
			'irpfBaseCents' => $int($row['irpf_base_cents'] ?? null),
			'irpfCents' => $int($row['irpf_cents'] ?? null),
			'otherDiscountsCents' => $int($row['other_discounts_cents'] ?? null),
			'liquidDiscountCents' => $int($row['liquid_discount_cents'] ?? null),
			'advancesCents' => $int($row['advances_cents'] ?? null),
			'capitalCents' => (int)($row['capital_cents'] ?? 0),
			'annualFrraCents' => $int($row['annual_frra_cents'] ?? null),
			'discountsCents' => (int)$row['discounts_cents'],
			'netCents' => (int)$row['net_cents'],
			'transferCents' => $int($row['transfer_cents'] ?? null),
			'taxYear' => $int($row['tax_year'] ?? null),
			'taxMonth' => $int($row['tax_month'] ?? null),
		];
	}
}
