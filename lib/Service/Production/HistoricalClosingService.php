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
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use Throwable;

/**
 * Import of competences already closed in another system as read-only
 * approved runs (source imported), format in docs/HISTORICAL-CLOSINGS.md.
 * Idempotent by (workspace, competence, import source, external key): the
 * same content again is a replay, different content a conflict. Every
 * closing of the request is validated and checked before anything is
 * written, and all are written in one transaction (all-or-nothing). Callers
 * pass the FinanceApi module gate first.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionClosingImport from ResponseDefinitions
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
	 * @param ?array<mixed> $closings JSON closings, or null to read $csv
	 * @return array{created: bool, result: LibreFinanceCooperativeProductionClosingImport}
	 */
	public function import(int $spaceId, string $source, ?array $closings, ?string $csv, ?string $competence,
		?string $externalKey, string $uid): array {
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
			}
			ksort($rows);
			$hash = hash('sha256', json_encode([$source, $closing['competence'], $closing['externalKey'],
				array_values($rows), $closing['totals']], JSON_THROW_ON_ERROR));
			$plans[] = $closing + ['rows' => array_values($rows), 'hash' => $hash];
		}
		ImportErrors::throwIfAny($errors);

		$result = [];
		$new = [];
		foreach ($plans as $plan) {
			$existing = $this->runs->byExternalKey($spaceId, $plan['competence'], $source, $plan['externalKey']);
			if ($existing !== null) {
				if (!hash_equals((string)$existing['input_hash'], $plan['hash'])) {
					throw new DomainException('import_conflict');
				}
				$result[] = ['competence' => $plan['competence'], 'externalKey' => $plan['externalKey'],
					'runId' => (int)$existing['id'], 'replayed' => true, 'memberCount' => count($plan['rows'])];
				continue;
			}
			if ($this->runs->isApproved($spaceId, $plan['competence'])) {
				throw new DomainException('competence_already_approved');
			}
			$new[] = $plan;
		}

		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			foreach ($new as $plan) {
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
					'net_cents' => $m['net'],
					'transfer_cents' => $m['transfer'],
				], $plan['rows']));
				$sum = static fn (string $f): int => array_sum(array_map(static fn (array $m): int => (int)($m[$f] ?? 0), $plan['rows']));
				$memory = [
					['indicator' => 'imported_production', 'value' => (string)$sum('production'), 'unit' => 'cents'],
					['indicator' => 'imported_discounts', 'value' => (string)$sum('discounts'), 'unit' => 'cents'],
					['indicator' => 'imported_net', 'value' => (string)$sum('net'), 'unit' => 'cents'],
					['indicator' => 'imported_transfer', 'value' => (string)$sum('transfer'), 'unit' => 'cents'],
					['indicator' => 'imported_shifts', 'value' => (string)$sum('shifts'), 'unit' => 'count'],
					['indicator' => 'member_count', 'value' => (string)count($plan['rows']), 'unit' => 'count'],
					['indicator' => 'worked_seconds', 'value' => (string)$sum('seconds'), 'unit' => 'seconds'],
				];
				$this->runs->insertRows('lfcp_run_memory', $spaceId, $runId, $memory);
				$result[] = ['competence' => $plan['competence'], 'externalKey' => $plan['externalKey'],
					'runId' => $runId, 'replayed' => false, 'memberCount' => count($plan['rows'])];
			}
			$this->db->commit();
		} catch (DbException $e) {
			$this->db->rollBack();
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new DomainException('concurrent_change', previous: $e);
			}
			throw $e;
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		usort($result, static fn (array $a, array $b): int => strcmp($a['competence'], $b['competence']));
		return ['created' => $new !== [], 'result' => ['source' => $source, 'closings' => $result]];
	}
}
