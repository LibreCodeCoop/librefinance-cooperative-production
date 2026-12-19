<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\Production;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProductionEntryService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Production\ValuedEntriesTest;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Posting valued production entries: all or nothing, idempotent per
 * (source, externalKey), replace of a batch, closed competences, unknown
 * members and contacts. Synthetic workspace, keys and money only.
 */
final class ProductionEntryServiceTest extends DatabaseTestCase {
	private const SPACE = 7;
	private const WORKED = '2026-03';
	/** LibreFinance contacts of the synthetic workspace. */
	private const CONTACTS = [40, 41];

	private bool $contactsByIds = true;
	private int $contactReads = 0;

	protected function setUp(): void {
		$this->tables = [
			'lfcp_settings' => [['space_id' => self::SPACE, 'reference_percent' => '25', 'cap_multiplier' => '2',
				'hours_per_day' => 8, 'frra_divisor' => 12, 'allowance_percent' => '20', 'internal_contact_ids' => '[]',
				'production_category_ids' => '[]', 'payment_day' => null, 'production_model' => 'valued_entries',
				'updated_by' => 'synthetic-manager', 'updated_at' => 1767225600]],
			'lfcp_members' => [
				['id' => 1, 'space_id' => self::SPACE, 'contact_id' => 500, 'tax_id' => '12345678909'],
				['id' => 2, 'space_id' => self::SPACE, 'contact_id' => 501, 'tax_id' => '11222333000181'],
				['id' => 3, 'space_id' => 8, 'contact_id' => 502, 'tax_id' => '98765432100'],
			],
		];
	}

	private function service(): ProductionEntryService {
		$db = $this->db();
		$finance = $this->createStub(FinanceApi::class);
		$finance->method('contactsByIds')->willReturnCallback(function (int $space, string $module, array $ids): array {
			$this->contactReads++;
			$out = [];
			foreach (array_intersect($ids, self::CONTACTS) as $id) {
				$out[$id] = ['id' => $id, 'name' => 'Synthetic client ' . $id, 'kind' => 'customer', 'taxId' => null, 'active' => true];
			}
			return ['contacts' => $out];
		});
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		return new ProductionEntryService($db, $finance, $time, new SettingsService($db, $finance, $time), new RunRepository($db));
	}

	/** @return list<array<string, mixed>> */
	private static function batch(): array {
		return [
			ValuedEntriesTest::entry(),
			ValuedEntriesTest::entry(['externalKey' => 'shift-0002', 'memberId' => 2, 'contactId' => 41,
				'contractRef' => null, 'evidenceRef' => null, 'units' => '1', 'unitsKind' => 'shifts', 'amountCents' => 50000]),
			ValuedEntriesTest::entry(['externalKey' => 'shift-0003', 'amountCents' => 12345]),
		];
	}

	public function testStoresAndListsWithTotals(): void {
		$result = $this->service()->post(self::SPACE, self::WORKED, 'source-app', self::batch(), false, 'synthetic-manager');
		self::assertTrue($result['changed']);
		self::assertSame(['competence' => self::WORKED, 'source' => 'source-app', 'received' => 3, 'inserted' => 3,
			'replaced' => 0, 'removed' => 0, 'unchanged' => 0, 'entryCount' => 3, 'totalCents' => 98345],
			array_diff_key($result['result'], ['batchHash' => true]));
		self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $result['result']['batchHash']);
		self::assertCount(3, $this->tables['lfcp_production_entries']);
		self::assertSame('12', $this->tables['lfcp_production_entries'][0]['units']);
		self::assertSame(1, $this->transactions['commit']);

		$list = $this->service()->list(self::SPACE, self::WORKED);
		self::assertFalse($list['closed']);
		self::assertSame([['memberId' => 1, 'entryCount' => 2, 'amountCents' => 48345],
			['memberId' => 2, 'entryCount' => 1, 'amountCents' => 50000]], $list['members']);
		self::assertSame([['source' => 'source-app', 'entryCount' => 3, 'amountCents' => 98345]], $list['sources']);
		self::assertSame(['shift-0001', 'shift-0002', 'shift-0003'], array_column($list['entries'], 'externalKey'));
		self::assertSame('synthetic-manager', $list['entries'][0]['createdBy']);
		self::assertSame(0, $this->service()->list(self::SPACE, self::WORKED, 'other')['entryCount']);
	}

	public function testIdenticalReplayIsANoOpAndNewKeysAreAdded(): void {
		$service = $this->service();
		$service->post(self::SPACE, self::WORKED, 'source-app', self::batch(), false, 'synthetic-manager');
		$writes = count($this->writesTo('lfcp_production_entries'));
		// Same content written differently (units with trailing zeros) is the same entry.
		$replay = self::batch();
		$replay[1]['units'] = '1.000';
		$again = $service->post(self::SPACE, self::WORKED, 'source-app', $replay, false, 'synthetic-manager');
		self::assertFalse($again['changed']);
		self::assertSame([0, 3], [$again['result']['inserted'], $again['result']['unchanged']]);
		self::assertSame($writes, count($this->writesTo('lfcp_production_entries')));

		$more = $service->post(self::SPACE, self::WORKED, 'source-app',
			[self::batch()[0], ValuedEntriesTest::entry(['externalKey' => 'shift-0004'])], false, 'synthetic-manager');
		self::assertTrue($more['changed']);
		self::assertSame([1, 1, 4], [$more['result']['inserted'], $more['result']['unchanged'], $more['result']['entryCount']]);
		// The same key under another source is another entry.
		$service->post(self::SPACE, self::WORKED, 'other-app', [self::batch()[0]], false, 'synthetic-manager');
		self::assertSame(5, $service->list(self::SPACE, self::WORKED)['entryCount']);
	}

	public function testDifferentContentForAStoredKeyConflicts(): void {
		$service = $this->service();
		$service->post(self::SPACE, self::WORKED, 'source-app', self::batch(), false, 'synthetic-manager');
		$before = $this->tables['lfcp_production_entries'];
		$changed = self::batch();
		$changed[2]['amountCents'] = 99;
		$changed[] = ValuedEntriesTest::entry(['externalKey' => 'shift-0009']);
		try {
			$service->post(self::SPACE, self::WORKED, 'source-app', $changed, false, 'synthetic-manager');
			self::fail('expected entry_conflict');
		} catch (ImportErrors $e) {
			self::assertSame('entry_conflict', $e->getMessage());
			self::assertSame([['row' => 3, 'column' => 'externalKey', 'code' => 'entry_conflict', 'reference' => 'shift-0003']],
				$e->errors);
		}
		// All or nothing: the new entry of the refused post was not stored.
		self::assertSame($before, $this->tables['lfcp_production_entries']);
		// A key of another competence never moves, not even with replace.
		try {
			$service->post(self::SPACE, '2026-04', 'source-app', [self::batch()[0]], true, 'synthetic-manager');
			self::fail('expected entry_conflict');
		} catch (ImportErrors $e) {
			self::assertSame([['row' => 1, 'column' => 'externalKey', 'code' => 'entry_in_other_competence',
				'reference' => self::WORKED]], $e->errors);
		}
	}

	public function testReplaceSwapsTheWholeBatchOfTheSource(): void {
		$service = $this->service();
		$service->post(self::SPACE, self::WORKED, 'source-app', self::batch(), false, 'synthetic-manager');
		$service->post(self::SPACE, self::WORKED, 'other-app', [self::batch()[0]], false, 'synthetic-manager');
		$replacement = [self::batch()[0], self::batch()[2], ValuedEntriesTest::entry(['externalKey' => 'shift-0005'])];
		$replacement[1]['amountCents'] = 777;
		$result = $service->post(self::SPACE, self::WORKED, 'source-app', $replacement, true, 'synthetic-manager');
		self::assertTrue($result['changed']);
		self::assertSame([1, 1, 1, 1, 3], [$result['result']['inserted'], $result['result']['replaced'],
			$result['result']['removed'], $result['result']['unchanged'], $result['result']['entryCount']]);
		$list = $service->list(self::SPACE, self::WORKED, 'source-app');
		self::assertSame(['shift-0001', 'shift-0003', 'shift-0005'], array_column($list['entries'], 'externalKey'));
		self::assertSame([36000, 777, 36000], array_column($list['entries'], 'amountCents'));
		// The other source is untouched.
		self::assertSame(1, $service->list(self::SPACE, self::WORKED, 'other-app')['entryCount']);
		// Replaying the replacement changes nothing.
		self::assertFalse($service->post(self::SPACE, self::WORKED, 'source-app', $replacement, true, 'x')['changed']);
	}

	public function testClosedCompetenceRefusesChangesButAnswersAnIdenticalReplay(): void {
		$service = $this->service();
		$service->post(self::SPACE, self::WORKED, 'source-app', self::batch(), false, 'synthetic-manager');
		$this->tables['lfcp_runs'] = [['id' => 90, 'space_id' => self::SPACE, 'competence' => self::WORKED, 'status' => 'approved']];
		$this->tables['lfcp_closings'] = [['space_id' => self::SPACE, 'competence' => self::WORKED, 'approved_run_id' => 90,
			'version' => 3]];
		self::assertTrue($service->list(self::SPACE, self::WORKED)['closed']);
		self::assertFalse($service->post(self::SPACE, self::WORKED, 'source-app', self::batch(), false, 'x')['changed']);
		foreach ([
			'new entry' => fn () => $service->post(self::SPACE, self::WORKED, 'source-app',
				[ValuedEntriesTest::entry(['externalKey' => 'late'])], false, 'x'),
			'replace' => fn () => $service->post(self::SPACE, self::WORKED, 'source-app', [self::batch()[0]], true, 'x'),
			'delete' => fn () => $service->delete(self::SPACE, self::WORKED, 'source-app', 'x'),
		] as $case => $call) {
			try {
				$call();
				self::fail('expected competence_closed: ' . $case);
			} catch (DomainException $e) {
				self::assertSame('competence_closed', $e->getMessage(), $case);
			}
		}
		self::assertCount(3, $this->tables['lfcp_production_entries']);
	}

	public function testUnknownMembersAndContactsRefuseTheBatch(): void {
		$entries = [ValuedEntriesTest::entry(), ValuedEntriesTest::entry(['externalKey' => 'b', 'memberId' => 3]),
			ValuedEntriesTest::entry(['externalKey' => 'c', 'contactId' => 99]),
			ValuedEntriesTest::entry(['externalKey' => 'd', 'contactId' => 99, 'memberId' => 3])];
		try {
			$this->service()->post(self::SPACE, self::WORKED, 'source-app', $entries, false, 'synthetic-manager');
			self::fail('expected invalid_import');
		} catch (ImportErrors $e) {
			self::assertSame('invalid_import', $e->getMessage());
			// Member 3 belongs to another workspace; each unknown id is reported once.
			self::assertSame([
				['row' => 2, 'column' => 'memberId', 'code' => 'member_not_found', 'reference' => '3'],
				['row' => 3, 'column' => 'contactId', 'code' => 'contact_not_found', 'reference' => '99'],
			], $e->errors);
		}
		self::assertSame(1, $this->contactReads);
		self::assertArrayNotHasKey('lfcp_production_entries', $this->tables);
	}

	public function testRefusedWhenTheWorkspaceUsesTheRevenueModel(): void {
		$this->tables['lfcp_settings'][0]['production_model'] = null;
		$this->expectExceptionMessage('valued_entries_disabled');
		$this->service()->post(self::SPACE, self::WORKED, 'source-app', self::batch(), false, 'synthetic-manager');
	}

	public function testDeleteRemovesOneSourceOfAnOpenCompetence(): void {
		$service = $this->service();
		$service->post(self::SPACE, self::WORKED, 'source-app', self::batch(), false, 'synthetic-manager');
		$service->post(self::SPACE, self::WORKED, 'other-app', [self::batch()[0]], false, 'synthetic-manager');
		self::assertSame(['competence' => self::WORKED, 'source' => 'source-app', 'removed' => 3],
			$service->delete(self::SPACE, self::WORKED, 'source-app', 'synthetic-manager'));
		self::assertSame(['other-app'], array_column($service->list(self::SPACE, self::WORKED)['sources'], 'source'));
		self::assertSame(0, $service->delete(self::SPACE, self::WORKED, 'source-app', 'x')['removed']);
		$this->expectExceptionMessage('invalid_source');
		$service->delete(self::SPACE, self::WORKED, 'Bad Source', 'x');
	}

	public function testDigestFollowsTheEntries(): void {
		$service = $this->service();
		$service->post(self::SPACE, self::WORKED, 'source-app', self::batch(), false, 'synthetic-manager');
		$digest = $service->digest(self::SPACE, self::WORKED);
		self::assertSame($digest, $service->digest(self::SPACE, self::WORKED));
		$service->post(self::SPACE, self::WORKED, 'source-app', [ValuedEntriesTest::entry(['externalKey' => 'x'])], false, 'y');
		self::assertNotSame($digest, $service->digest(self::SPACE, self::WORKED));
	}

	public function testNumericLookingKeysKeepAByteWiseOrderAndAStableDigest(): void {
		$keys = ['10', '010', '9'];
		$entries = array_map(static fn (string $key): array => ValuedEntriesTest::entry(['externalKey' => $key]), $keys);
		$service = $this->service();
		$service->post(self::SPACE, self::WORKED, 'source-app', $entries, false, 'synthetic-manager');
		// "010" and "10" are different keys and never compare as the same number.
		self::assertSame(['010', '10', '9'], array_column($service->forCompetence(self::SPACE, self::WORKED), 'externalKey'));
		$digest = $service->digest(self::SPACE, self::WORKED);

		// The same entries stored in another order give the same digest.
		unset($this->tables['lfcp_production_entries']);
		$service->post(self::SPACE, self::WORKED, 'source-app', array_reverse($entries), false, 'synthetic-manager');
		self::assertSame(['010', '10', '9'], array_column($service->forCompetence(self::SPACE, self::WORKED), 'externalKey'));
		self::assertSame($digest, $service->digest(self::SPACE, self::WORKED));
	}
}
