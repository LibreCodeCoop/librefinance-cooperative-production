<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Production;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\HistoricalClosingParser;
use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use Throwable;

/**
 * Import of competences already closed in another system as read-only
 * approved runs (source imported), format in docs/HISTORICAL-CLOSINGS.md.
 * Idempotent by (workspace, competence, import source, external key): the
 * same content again is a replay, different content a conflict. With
 * $replace, a closing whose competence is closed by an imported run (any
 * key) replaces it: the new run is approved and the old one superseded
 * (superseded_by), as an approval with supersede does; refused when the old
 * run is not imported (closing_not_imported), has an active capital
 * retention (closing_has_retention) or an active publication
 * (closing_published), or when the replacement does not repeat its
 * appropriations (closing_appropriations_changed). Every closing of the
 * request is validated and checked before anything is written, and all
 * are written in one transaction (all-or-nothing). Callers pass the
 * FinanceApi module gate first.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionClosingImport from ResponseDefinitions
 * @psalm-import-type LibreFinanceCooperativeProductionClosingResult from ResponseDefinitions
 */
final class HistoricalClosingService {
	public const KERNEL = 'imported';

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $time,
		private MemberService $members,
		private RunRepository $runs,
	) {
	}

	/**
	 * The result of an already imported closing with the same key, with its
	 * current status (a later approved calculation may have superseded it);
	 * null when the key is new (or, with $replace, when the closing must be
	 * replaced), import_conflict when its content differs.
	 *
	 * @param array<string, mixed> $plan
	 * @return ?LibreFinanceCooperativeProductionClosingResult
	 */
	private function replay(int $spaceId, string $source, array $plan, bool $replace): ?array {
		$existing = $this->runs->byExternalKey($spaceId, $plan['competence'], $source, $plan['externalKey']);
		if ($existing === null) {
			return null;
		}
		// A replacement imports content that differs from, or no longer closes, the key's latest run.
		if ($replace && (!hash_equals((string)$existing['input_hash'], $plan['hash'])
			|| $existing['status'] !== RunRepository::APPROVED)) {
			return null;
		}
		if (!hash_equals((string)$existing['input_hash'], $plan['hash'])) {
			throw new DomainException('import_conflict');
		}
		return ['competence' => $plan['competence'], 'externalKey' => $plan['externalKey'],
			'runId' => (int)$existing['id'], 'replayed' => true, 'status' => RunService::header($existing)['status'],
			'memberCount' => count($plan['rows']), 'replacedRunId' => null];
	}

	/**
	 * The approved run a replacement supersedes must be an imported closing
	 * with no active capital retention and no active publication, and the
	 * replacement must repeat its appropriations: the superseded run's ledger
	 * lines stop counting (RunRepository::appropriated reads approved runs
	 * only), so a different ledger would let receipts be distributed again
	 * or skip the face-value check of an approval.
	 *
	 * @param list<array{identity: string, documentId: ?int, cents: int}> $appropriations
	 */
	private function requireReplaceable(int $spaceId, int $runId, array $appropriations): void {
		$run = $this->runs->run($spaceId, $runId);
		if ($run['source'] !== RunRepository::SOURCE_IMPORTED || $run['status'] !== RunRepository::APPROVED) {
			throw new DomainException('closing_not_imported');
		}
		if ($this->runs->hasActive('lfcp_capital_retentions', $spaceId, $runId, CapitalRetentionService::VOIDED)) {
			throw new DomainException('closing_has_retention');
		}
		if ($this->runs->hasActive('lfcp_publications', $spaceId, $runId, PublicationService::VOIDED)) {
			throw new DomainException('closing_published');
		}
		$old = [];
		foreach ($this->runs->rows('lfcp_run_lines', $spaceId, $runId) as $line) {
			if (str_starts_with((string)$line['line_key'], 'appropriation:')) {
				$old[(string)$line['identity']] = (int)$line['amount_cents'];
			}
		}
		$new = array_column($appropriations, 'cents', 'identity');
		ksort($old, SORT_STRING);
		ksort($new, SORT_STRING);
		if ($old !== $new) {
			throw new DomainException('closing_appropriations_changed');
		}
	}

	/**
	 * @param ?array<mixed> $closings JSON closings, or null to read $csv
	 * @return array{created: bool, result: LibreFinanceCooperativeProductionClosingImport}
	 */
	public function import(int $spaceId, string $source, ?array $closings, ?string $csv, ?string $competence,
		?string $externalKey, string $uid, bool $replace = false): array {
		if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,31}$/D', $source)) {
			throw new DomainException('invalid_import_source');
		}
		if ($closings !== null) {
			$parsed = HistoricalClosingParser::fromJson($closings);
		} elseif ($csv !== null) {
			$parsed = HistoricalClosingParser::fromCsv($csv, $competence, $externalKey);
		} else {
			throw new DomainException('closings_required');
		}

		$byId = [];
		$byTax = [];
		foreach ($this->members->list($spaceId, null)['members'] as $entry) {
			$byId[$entry['member']['id']] = $entry['member']['taxId'];
			$byTax[$entry['member']['taxId']] = $entry['member']['id'];
		}
		$errors = [];
		$plans = [];
		foreach ($parsed as $closing) {
			$rows = [];
			foreach ($closing['members'] as $m) {
				$memberId = $m['memberId'] ?? ($m['taxId'] !== null ? ($byTax[$m['taxId']] ?? null) : null);
				if ($memberId === null || !isset($byId[$memberId])) {
					$errors[] = ['row' => $m['row'], 'column' => 'member', 'code' => 'member_not_found',
						'reference' => $closing['competence']];
					continue;
				}
				if (isset($rows[$memberId])) {
					$errors[] = ['row' => $m['row'], 'column' => 'member', 'code' => 'duplicate_member',
						'reference' => $closing['competence']];
					continue;
				}
				$rows[$memberId] = ['memberId' => $memberId, 'taxId' => $byId[$memberId]] + $m;
				unset($rows[$memberId]['row']);
				// No capital and zero capital are the same content (and keep the hash of closings without it).
				if (($m['capital'] ?? 0) === 0) {
					unset($rows[$memberId]['capital']);
				}
				// No FRRA column keeps the hash of closings without it; zero is a reserve of zero.
				if (($m['frra'] ?? null) === null) {
					unset($rows[$memberId]['frra']);
				}
			}
			ksort($rows);
			$content = [$source, $closing['competence'], $closing['externalKey'], array_values($rows), $closing['totals']];
			if ($closing['appropriations'] !== []) {
				$content[] = $closing['appropriations'];
			}
			$hash = hash('sha256', json_encode($content, JSON_THROW_ON_ERROR));
			$plans[] = $closing + ['rows' => array_values($rows), 'hash' => $hash];
		}
		ImportErrors::throwIfAny($errors);

		$result = [];
		$new = [];
		foreach ($plans as $plan) {
			$existing = $this->replay($spaceId, $source, $plan, $replace);
			if ($existing !== null) {
				$result[] = $existing;
				continue;
			}
			foreach ($this->runs->runs($spaceId, $plan['competence'], RunRepository::APPROVED) as $approved) {
				if (!$replace) {
					throw new DomainException('competence_already_approved');
				}
				$this->requireReplaceable($spaceId, (int)$approved['id'], $plan['appropriations']);
			}
			$new[] = $plan;
		}
		usort($new, static fn (array $a, array $b): int => strcmp($a['competence'], $b['competence']));

		$now = $this->time->getTime();
		$created = false;
		$this->db->beginTransaction();
		try {
			// Same guard as RunService::approve: the workspace lock, then each
			// competence's closing row, checked and changed in this transaction.
			if ($new !== []) {
				$this->runs->lock($spaceId, RunRepository::SPACE_LOCK);
			}
			foreach ($new as $plan) {
				$closing = $this->runs->lock($spaceId, $plan['competence']);
				// A concurrent import of the same key may have committed before the lock.
				$existing = $this->replay($spaceId, $source, $plan, $replace);
				if ($existing !== null) {
					$result[] = $existing;
					continue;
				}
				$replaced = $closing['approvedRunId'];
				if ($replaced !== null) {
					if (!$replace) {
						throw new DomainException('competence_already_approved');
					}
					// Checked again under the guard row: retain and publish lock it too.
					$this->requireReplaceable($spaceId, $replaced, $plan['appropriations']);
				}
				$runId = $this->runs->insertRun($spaceId, [
					'competence' => $plan['competence'],
					'revenue_competence' => InputAssembler::shift($plan['competence'], 1),
					'source' => RunRepository::SOURCE_IMPORTED,
					'status' => RunRepository::APPROVED,
					'input_hash' => $plan['hash'],
					'kernel_version' => self::KERNEL,
					'import_source' => $source,
					'external_key' => $plan['externalKey'],
					'blockers' => null,
					'warnings' => null,
					'created_by' => $uid,
					'created_at' => $now,
					'approved_by' => $uid,
					'approved_at' => $now,
				]);
				$this->runs->close($spaceId, $plan['competence'], $closing['version'], $runId);
				if ($replaced !== null && $this->runs->updateRun($spaceId, $replaced, RunRepository::APPROVED,
					['status' => RunRepository::SUPERSEDED, 'superseded_by' => $runId, 'superseded_at' => $now]) !== 1) {
					throw new DomainException('concurrent_change');
				}
				foreach ($this->runs->runs($spaceId, $plan['competence']) as $run) {
					if ((int)$run['id'] !== $runId
						&& in_array($run['status'], [RunRepository::CALCULATED, RunRepository::BLOCKED], true)) {
						$this->runs->updateRun($spaceId, (int)$run['id'], (string)$run['status'],
							['status' => RunRepository::SUPERSEDED, 'superseded_by' => $runId, 'superseded_at' => $now]);
					}
				}
				$this->runs->insertRows('lfcp_run_members', $spaceId, $runId, array_map(static fn (array $m): array => [
					'member_id' => $m['memberId'],
					'tax_id' => $m['taxId'],
					'seconds' => $m['seconds'],
					'shifts' => $m['shifts'],
					'production_cents' => $m['production'],
					'inss_cents' => $m['inss'],
					'irpf_cents' => $m['irpf'],
					'discounts_cents' => $m['discounts'],
					'capital_cents' => $m['capital'] ?? 0,
					'frra_cents' => $m['frra'] ?? null,
					'net_cents' => $m['net'],
					'transfer_cents' => $m['transfer'],
				], $plan['rows']));
				// Receipts the closing already distributed: appropriation ledger
				// lines (RunRepository::appropriated), never distributed again.
				$this->runs->insertRows('lfcp_run_lines', $spaceId, $runId, array_map(static fn (int $i, array $a): array => [
					'line_no' => $i + 1,
					'kind' => 'receipt',
					'line_key' => 'appropriation:' . $a['identity'],
					'identity' => $a['identity'],
					'document_id' => $a['documentId'],
					'journal_id' => null,
					'category_id' => null,
					'contact_id' => null,
					'member_id' => null,
					'amount_cents' => $a['cents'],
					'detail' => '{"imported":true}',
				], array_keys($plan['appropriations']), $plan['appropriations']));
				$sum = static fn (string $f): int => array_sum(array_map(static fn (array $m): int => (int)($m[$f] ?? 0), $plan['rows']));
				$memory = [
					['indicator' => 'imported_production', 'value' => (string)$sum('production'), 'unit' => 'cents'],
					['indicator' => 'imported_discounts', 'value' => (string)$sum('discounts'), 'unit' => 'cents'],
					['indicator' => 'capital_total', 'value' => (string)$sum('capital'), 'unit' => 'cents'],
					['indicator' => 'imported_net', 'value' => (string)$sum('net'), 'unit' => 'cents'],
					['indicator' => 'imported_transfer', 'value' => (string)$sum('transfer'), 'unit' => 'cents'],
					['indicator' => 'imported_shifts', 'value' => (string)$sum('shifts'), 'unit' => 'count'],
					['indicator' => 'member_count', 'value' => (string)count($plan['rows']), 'unit' => 'count'],
					['indicator' => 'worked_seconds', 'value' => (string)$sum('seconds'), 'unit' => 'seconds'],
					['indicator' => 'imported_appropriated',
						'value' => (string)array_sum(array_column($plan['appropriations'], 'cents')), 'unit' => 'cents'],
				];
				$this->runs->insertRows('lfcp_run_memory', $spaceId, $runId, $memory);
				$result[] = ['competence' => $plan['competence'], 'externalKey' => $plan['externalKey'],
					'runId' => $runId, 'replayed' => false, 'status' => 'approved', 'memberCount' => count($plan['rows']),
					'replacedRunId' => $replaced];
				$created = true;
			}
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw RunRepository::concurrent($e);
		}
		usort($result, static fn (array $a, array $b): int => strcmp($a['competence'], $b['competence']));
		return ['created' => $created, 'result' => ['source' => $source, 'closings' => $result]];
	}
}
