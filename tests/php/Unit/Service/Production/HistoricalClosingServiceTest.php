<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\Production;

use DateTime;
use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\HistoricalClosingService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\OverrideService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;
use OCP\AppFramework\Utility\ITimeFactory;

/** Historical closings import and production overrides, synthetic data only. */
final class HistoricalClosingServiceTest extends DatabaseTestCase {
	private const SPACE = 7;
	private const CPF = '12345678909';

	protected function setUp(): void {
		$this->tables = [
			'lfcp_members' => [
				['id' => 1, 'space_id' => self::SPACE, 'contact_id' => 500, 'tax_id' => self::CPF,
					'created_by' => 'synthetic-manager', 'created_at' => 1767225600],
				['id' => 2, 'space_id' => self::SPACE, 'contact_id' => 501, 'tax_id' => '11222333000181',
					'created_by' => 'synthetic-manager', 'created_at' => 1767225600],
				// Member of another workspace: never matched.
				['id' => 3, 'space_id' => 8, 'contact_id' => 502, 'tax_id' => '98765432100',
					'created_by' => 'synthetic-manager', 'created_at' => 1767225600],
			],
			'lfcp_member_versions' => [],
		];
	}

	private function time(): ITimeFactory {
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		$time->method('getDateTime')->willReturn(new DateTime('2026-04-15'));
		return $time;
	}

	private function service(): HistoricalClosingService {
		$db = $this->db();
		return new HistoricalClosingService($db, $this->time(), new MemberService($db, $this->createStub(FinanceApi::class),
			$this->time()), new RunRepository($db));
	}

	private const CSV = "Competência;Cooperado;Plantões;Horas;Produção;Descontos;Líquido;Repasse\n"
		. "2025-03;123.456.789-09;4;48;1.200,00;200,00;1.000,00;950,00\n"
		. "2025-03;11.222.333/0001-81;;12;300,00;0,00;300,00;300,00\n"
		. "2025-04;2;1;8;100,00;0,00;100,00;100,00\n";

	public function testImportReplayAndConflict(): void {
		$service = $this->service();
		$first = $service->import(self::SPACE, 'coop-na-mao', null, self::CSV, null, null, 'synthetic-manager');
		self::assertTrue($first['created']);
		self::assertSame(['2025-03', '2025-04'], array_column($first['result']['closings'], 'competence'));
		self::assertSame([2, 1], array_column($first['result']['closings'], 'memberCount'));
		$runs = $this->tables['lfcp_runs'];
		self::assertSame(['imported', 'imported'], array_column($runs, 'source'));
		self::assertSame(['approved', 'approved'], array_column($runs, 'status'));
		$members = array_values(array_filter($this->tables['lfcp_run_members'],
			static fn (array $m): bool => $m['run_id'] === $runs[0]['id']));
		self::assertSame([[1, 172800, 4, 120000, 20000, 100000, 95000], [2, 43200, null, 30000, 0, 30000, 30000]],
			array_map(static fn (array $m): array => [$m['member_id'], $m['seconds'], $m['shifts'], $m['production_cents'],
				$m['discounts_cents'], $m['net_cents'], $m['transfer_cents']], $members));

		$replay = $service->import(self::SPACE, 'coop-na-mao', null, self::CSV, null, null, 'synthetic-manager');
		self::assertFalse($replay['created']);
		self::assertSame([true, true], array_column($replay['result']['closings'], 'replayed'));
		self::assertCount(2, $this->tables['lfcp_runs']);

		$changed = str_replace('950,00', '951,00', self::CSV);
		try {
			$service->import(self::SPACE, 'coop-na-mao', null, $changed, null, null, 'synthetic-manager');
			self::fail('expected conflict');
		} catch (DomainException $e) {
			self::assertSame('import_conflict', $e->getMessage());
		}
		// Another key for an approved competence is refused, nothing written.
		try {
			$service->import(self::SPACE, 'coop-na-mao', null, self::CSV, null, 'other-key', 'synthetic-manager');
			self::fail('expected competence_already_approved');
		} catch (DomainException $e) {
			self::assertSame('competence_already_approved', $e->getMessage());
		}
		self::assertCount(2, $this->tables['lfcp_runs']);
	}

	public function testCapitalIsStoredAndExposedWithoutChangingTheAmounts(): void {
		$service = $this->service();
		$closing = static fn (array $capital): array => [['competence' => '2025-05', 'externalKey' => 'cnm-2025-05',
			'members' => [['memberId' => 1, 'hours' => '10', 'production' => '1200', 'net' => '1000'] + $capital,
				['memberId' => 2, 'hours' => '1', 'production' => '300', 'net' => '300']]]];
		$first = $service->import(self::SPACE, 'coop-na-mao', $closing(['capital' => '50,00']), null, null, null, 'x');
		$runId = $first['result']['closings'][0]['runId'];
		self::assertSame([[1, 5000, 20000, 100000], [2, 0, 0, 30000]], array_map(static fn (array $m): array => [
			$m['member_id'], $m['capital_cents'], $m['discounts_cents'], $m['net_cents']], $this->tables['lfcp_run_members']));
		$memory = array_column($this->tables['lfcp_run_memory'], 'value', 'indicator');
		self::assertSame(['5000', '20000', '130000'], [$memory['capital_total'], $memory['imported_discounts'],
			$memory['imported_net']]);
		self::assertSame($runId, $service->import(self::SPACE, 'coop-na-mao', $closing(['capital' => '50']), null, null, null,
			'x')['result']['closings'][0]['runId']);
		// Another capital is another content under the same key.
		try {
			$service->import(self::SPACE, 'coop-na-mao', $closing(['capital' => '60']), null, null, null, 'x');
			self::fail('expected import_conflict');
		} catch (DomainException $e) {
			self::assertSame('import_conflict', $e->getMessage());
		}
	}

	public function testNoCapitalAndZeroCapitalAreTheSameContent(): void {
		$service = $this->service();
		$closing = static fn (array $capital): array => [['competence' => '2025-05',
			'members' => [['memberId' => 1, 'hours' => '10', 'production' => '1200', 'net' => '1000'] + $capital]]];
		$service->import(self::SPACE, 'coop-na-mao', $closing([]), null, null, null, 'x');
		self::assertSame(0, $this->tables['lfcp_run_members'][0]['capital_cents']);
		self::assertSame([true], array_column($service->import(self::SPACE, 'coop-na-mao', $closing(['capital' => 0]), null,
			null, null, 'x')['result']['closings'], 'replayed'));
	}

	public function testConcurrentImportOfTheSameKeyIsAReplayAfterTheLock(): void {
		$service = $this->service();
		$closing = [['competence' => '2025-05', 'members' => [['memberId' => 1, 'hours' => '1', 'production' => '10',
			'net' => '10']]]];
		$service->import(self::SPACE, 'coop-na-mao', $closing, null, null, null, 'synthetic-manager');
		$committed = $this->tables;
		// The same import again, while a concurrent one commits it between the pre-check and the lock.
		$this->tables = ['lfcp_members' => $committed['lfcp_members'], 'lfcp_member_versions' => []];
		$done = false;
		$this->onWrite = function (array $write) use ($committed, &$done): ?int {
			if (!$done && $write['op'] === 'update' && $write['table'] === 'lfcp_closings'
				&& ($write['where']['competence'] ?? null) === '2025-05') {
				$done = true;
				$this->tables = $committed;
			}
			return null;
		};
		$again = $service->import(self::SPACE, 'coop-na-mao', $closing, null, null, null, 'synthetic-manager');
		self::assertTrue($done);
		self::assertFalse($again['created']);
		self::assertSame([[true, 'approved']], array_map(static fn (array $c): array => [$c['replayed'], $c['status']],
			$again['result']['closings']));
		self::assertCount(1, $this->tables['lfcp_runs']);
	}

	/** @return list<array<string, mixed>> a closing of 2025-05 whose member 1 retains $capital */
	private static function closing(string $capital, string $key = 'cnm-2025-05'): array {
		return [['competence' => '2025-05', 'externalKey' => $key, 'members' => [
			['memberId' => 1, 'hours' => '10', 'production' => '1200', 'discounts' => '200', 'net' => '1000', 'capital' => $capital],
			['memberId' => 2, 'hours' => '1', 'production' => '300', 'net' => '300']]]];
	}

	public function testReplaceSupersedesTheImportedClosingAndStaysIdempotent(): void {
		$service = $this->service();
		$first = $service->import(self::SPACE, 'coop-na-mao', self::closing('0'), null, null, null, 'synthetic-manager');
		$oldId = $first['result']['closings'][0]['runId'];
		self::assertNull($first['result']['closings'][0]['replacedRunId']);
		// Without replace a corrected closing still conflicts.
		try {
			$service->import(self::SPACE, 'coop-na-mao', self::closing('50'), null, null, null, 'synthetic-manager');
			self::fail('expected import_conflict');
		} catch (DomainException $e) {
			self::assertSame('import_conflict', $e->getMessage());
		}
		$replaced = $service->import(self::SPACE, 'coop-na-mao', self::closing('50'), null, null, null, 'synthetic-manager', true);
		self::assertTrue($replaced['created']);
		$c = $replaced['result']['closings'][0];
		self::assertSame([false, 'approved', $oldId], [$c['replayed'], $c['status'], $c['replacedRunId']]);
		self::assertNotSame($oldId, $c['runId']);
		$runs = array_column($this->tables['lfcp_runs'], null, 'id');
		self::assertSame(['superseded', $c['runId'], 1775000000], [$runs[$oldId]['status'], $runs[$oldId]['superseded_by'],
			$runs[$oldId]['superseded_at']]);
		// The old run keeps its key, content and members: the audit trail.
		self::assertSame(['coop-na-mao', 'cnm-2025-05'], [$runs[$oldId]['import_source'], $runs[$oldId]['external_key']]);
		self::assertSame(['approved', 'imported', 'cnm-2025-05'], [$runs[$c['runId']]['status'], $runs[$c['runId']]['source'],
			$runs[$c['runId']]['external_key']]);
		self::assertSame([[$oldId, 0], [$c['runId'], 5000]], array_map(static fn (array $m): array => [$m['run_id'],
			$m['capital_cents']], array_values(array_filter($this->tables['lfcp_run_members'],
				static fn (array $m): bool => $m['member_id'] === 1))));
		$closings = array_column($this->tables['lfcp_closings'], 'approved_run_id', 'competence');
		self::assertSame($c['runId'], $closings['2025-05']);

		// The identical replacement again, and the plain import of it, are replays of the new run.
		foreach ([true, false] as $replace) {
			$again = $service->import(self::SPACE, 'coop-na-mao', self::closing('50'), null, null, null, 'x', $replace);
			self::assertFalse($again['created']);
			self::assertSame([[$c['runId'], true, 'approved', null]], array_map(static fn (array $r): array => [$r['runId'],
				$r['replayed'], $r['status'], $r['replacedRunId']], $again['result']['closings']));
		}
		self::assertCount(2, $this->tables['lfcp_runs']);
		// The old content under the same key, without replace, is now a conflict.
		try {
			$service->import(self::SPACE, 'coop-na-mao', self::closing('0'), null, null, null, 'x');
			self::fail('expected import_conflict');
		} catch (DomainException $e) {
			self::assertSame('import_conflict', $e->getMessage());
		}
		// Another key replaces too.
		$other = $service->import(self::SPACE, 'coop-na-mao', self::closing('60', 'cnm-2025-05-b'), null, null, null, 'x', true);
		self::assertSame($c['runId'], $other['result']['closings'][0]['replacedRunId']);
		self::assertSame(['superseded', 'superseded', 'approved'], array_column($this->tables['lfcp_runs'], 'status'));
	}

	public function testReplaceIsRefusedWhileTheClosingHasARetentionOrAPublication(): void {
		$service = $this->service();
		$runId = $service->import(self::SPACE, 'coop-na-mao', self::closing('0'), null, null, null, 'x')['result']['closings'][0]['runId'];
		$before = $this->tables;
		foreach ([['lfcp_capital_retentions', 'posted', 'closing_has_retention'],
			['lfcp_capital_retentions', 'pending', 'closing_has_retention'],
			['lfcp_publications', 'published', 'closing_published'],
			['lfcp_publications', 'pending', 'closing_published']] as [$table, $status, $code]) {
			$this->tables = $before;
			$this->tables[$table] = [['id' => 900, 'space_id' => self::SPACE, 'run_id' => $runId, 'competence' => '2025-05',
				'status' => 'voided'], ['id' => 901, 'space_id' => self::SPACE, 'run_id' => $runId, 'competence' => '2025-05',
				'status' => $status]];
			$state = $this->tables;
			try {
				$service->import(self::SPACE, 'coop-na-mao', self::closing('50'), null, null, null, 'x', true);
				self::fail('expected ' . $code);
			} catch (DomainException $e) {
				self::assertSame($code, $e->getMessage());
			}
			self::assertSame($state, $this->tables);
		}
		// Once every retention is voided the closing can be replaced.
		$this->tables = $before;
		$this->tables['lfcp_capital_retentions'] = [['id' => 900, 'space_id' => self::SPACE, 'run_id' => $runId,
			'competence' => '2025-05', 'status' => 'voided']];
		$replaced = $service->import(self::SPACE, 'coop-na-mao', self::closing('50'), null, null, null, 'x', true);
		self::assertSame($runId, $replaced['result']['closings'][0]['replacedRunId']);
	}

	public function testARetentionPostedBetweenTheCheckAndTheLockRefusesTheReplacement(): void {
		$service = $this->service();
		$runId = $service->import(self::SPACE, 'coop-na-mao', self::closing('0'), null, null, null, 'x')['result']['closings'][0]['runId'];
		$done = false;
		$this->onWrite = function (array $write) use ($runId, &$done): ?int {
			if (!$done && $write['op'] === 'update' && $write['table'] === 'lfcp_closings'
				&& ($write['where']['competence'] ?? null) === '2025-05') {
				$done = true;
				$this->tables['lfcp_capital_retentions'] = [['id' => 900, 'space_id' => self::SPACE, 'run_id' => $runId,
					'competence' => '2025-05', 'status' => 'posted']];
			}
			return null;
		};
		try {
			$service->import(self::SPACE, 'coop-na-mao', self::closing('50'), null, null, null, 'x', true);
			self::fail('expected closing_has_retention');
		} catch (DomainException $e) {
			self::assertSame('closing_has_retention', $e->getMessage());
		}
		self::assertTrue($done);
		self::assertSame(1, $this->transactions['rollBack']);
		self::assertSame(['approved'], array_column($this->tables['lfcp_runs'], 'status'));
	}

	public function testReplaceMustRepeatTheAppropriations(): void {
		$service = $this->service();
		$ledger = [['documentId' => 77, 'cents' => 150000], ['eventKey' => 'journal:12', 'cents' => 30000]];
		$closing = static fn (string $capital, ?array $appropriations): array => [self::closing($capital)[0]
			+ ($appropriations === null ? [] : ['appropriations' => $appropriations])];
		$runId = $service->import(self::SPACE, 'coop-na-mao', $closing('0', $ledger), null, null, null,
			'x')['result']['closings'][0]['runId'];
		$before = $this->tables;
		// Missing, partial, other cents or another receipt: refused, nothing written.
		foreach ([null, [], [$ledger[0]], [$ledger[0], ['eventKey' => 'journal:12', 'cents' => 30001]],
			[$ledger[0], ['eventKey' => 'journal:13', 'cents' => 30000]],
			[...$ledger, ['documentId' => 78, 'cents' => 1]]] as $appropriations) {
			try {
				$service->import(self::SPACE, 'coop-na-mao', $closing('50', $appropriations), null, null, null, 'x', true);
				self::fail('expected closing_appropriations_changed');
			} catch (DomainException $e) {
				self::assertSame('closing_appropriations_changed', $e->getMessage());
			}
			self::assertSame($before, $this->tables);
		}
		// The CSV form carries no appropriations.
		$csv = "Competência;Cooperado;Plantões;Horas;Produção;Descontos;Líquido;Repasse\n"
			. "2025-05;1;;10;1.200,00;200,00;1.000,00;1.000,00\n";
		try {
			$service->import(self::SPACE, 'coop-na-mao', null, $csv, null, 'cnm-2025-05', 'x', true);
			self::fail('expected closing_appropriations_changed');
		} catch (DomainException $e) {
			self::assertSame('closing_appropriations_changed', $e->getMessage());
		}
		// The same appropriations, in any order: replaced, the new run carries the ledger.
		$replaced = $service->import(self::SPACE, 'coop-na-mao', $closing('50', array_reverse($ledger)), null, null, null,
			'x', true)['result']['closings'][0];
		self::assertSame($runId, $replaced['replacedRunId']);
		self::assertSame(['document:77' => 150000, 'event:journal:12' => 30000],
			(new RunRepository($this->db()))->appropriated(self::SPACE, '2025-06'));
	}

	public function testOnlyAnImportedClosingIsReplaced(): void {
		$this->tables['lfcp_runs'] = [['id' => 40, 'space_id' => self::SPACE, 'competence' => '2025-05', 'source' => 'calculated',
			'status' => 'approved', 'input_hash' => str_repeat('0', 64), 'import_source' => null, 'external_key' => null]];
		$this->tables['lfcp_closings'] = [['space_id' => self::SPACE, 'competence' => '2025-05', 'approved_run_id' => 40,
			'version' => 1]];
		$service = $this->service();
		foreach ([[false, 'competence_already_approved'], [true, 'closing_not_imported']] as [$replace, $code]) {
			try {
				$service->import(self::SPACE, 'coop-na-mao', self::closing('50'), null, null, null, 'x', $replace);
				self::fail('expected ' . $code);
			} catch (DomainException $e) {
				self::assertSame($code, $e->getMessage());
			}
		}
		self::assertCount(1, $this->tables['lfcp_runs']);
	}

	public function testUnknownMembersRefuseEverything(): void {
		try {
			$this->service()->import(self::SPACE, 'coop-na-mao', [[
				'competence' => '2025-05',
				'members' => [
					['memberId' => 1, 'hours' => '1', 'production' => '10', 'net' => '10'],
					['taxId' => '98765432100', 'hours' => '1', 'production' => '10', 'net' => '10'],
					['memberId' => 1, 'hours' => '1', 'production' => '10', 'net' => '10'],
				],
			]], null, null, null, 'synthetic-manager');
			self::fail('expected errors');
		} catch (ImportErrors $e) {
			self::assertSame(['2:member_not_found', '3:duplicate_member'],
				array_map(static fn (array $x): string => $x['row'] . ':' . $x['code'], $e->errors));
		}
		self::assertArrayNotHasKey('lfcp_runs', $this->tables);
	}

	public function testInvalidSource(): void {
		$this->expectExceptionMessage('invalid_import_source');
		$this->service()->import(self::SPACE, 'Coop Na Mão', null, self::CSV, null, null, 'x');
	}

	public function testOverrideValidation(): void {
		$db = $this->db();
		$finance = $this->createStub(FinanceApi::class);
		$overrides = new OverrideService($db, $finance, $this->time(), new RunRepository($db));
		$saved = $overrides->save(self::SPACE, 'event', 'journal:12', '2026-04', '010.50', 'ignore', 300, 'x');
		self::assertSame(['event', 'journal:12', '2026-04', '10.5', 'ignore', 300],
			[$saved['entityKind'], $saved['entityKey'], $saved['competence'], $saved['discountPercent'], $saved['treatment'],
				$saved['customerContactId']]);
		$replaced = $overrides->save(self::SPACE, 'event', 'journal:12', null, null, null, 301, 'x');
		self::assertSame([$saved['id'], null, 301], [$replaced['id'], $replaced['competence'], $replaced['customerContactId']]);
		self::assertSame(['event:journal:12' => ['competence' => null, 'discountPercent' => null, 'treatment' => null,
			'customerContactId' => 301]], $overrides->forClassifier(self::SPACE));
		foreach ([
			['doc', '1', null, null, null, 'invalid_entity_kind'],
			['event', 'journal:x', null, null, null, 'invalid_entity_key'],
			['document', '5', null, '0', null, 'invalid_discount_percent'],
			['document', '5', null, '100.5', null, 'invalid_discount_percent'],
			['event', 'alloc:5', null, null, 'include_pending', 'invalid_treatment'],
			['document', '5', null, null, null, 'empty_override'],
			['document', '5', '2026-13', null, null, 'invalid_competence'],
		] as [$kind, $key, $competence, $discount, $treatment, $code]) {
			try {
				$overrides->save(self::SPACE, $kind, $key, $competence, $discount, $treatment, null, 'x');
				self::fail('expected ' . $code);
			} catch (DomainException $e) {
				self::assertSame($code, $e->getMessage());
			}
		}
		$overrides->delete(self::SPACE, $saved['id']);
		$this->expectExceptionMessage('override_not_found');
		$overrides->delete(self::SPACE, $saved['id']);
	}
}
