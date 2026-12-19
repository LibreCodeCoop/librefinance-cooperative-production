<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use OCA\LibreFinanceCooperativeProduction\Service\SectorContactService;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Sector contacts: validation of the whole-list replacement, normalization,
 * kept metadata and removal. Synthetic tax ids and contacts only.
 */
final class SectorContactServiceTest extends DatabaseTestCase {
	private const SPACE = 7;
	/** Contacts of the workspace (archived 403 included). */
	private const CONTACTS = [401, 402, 403];

	private int $now = 1775000000;
	/** @var list<list<int>> */
	private array $contactReads = [];

	protected function setUp(): void {
		$this->tables = ['lfcp_sector_contacts' => [], 'lfcp_closings' => []];
	}

	private function service(): SectorContactService {
		$finance = $this->createStub(FinanceApi::class);
		$finance->method('contactsByIds')->willReturnCallback(function (int $space, string $module, array $ids): array {
			$this->contactReads[] = $ids;
			return ['contacts' => array_map(static fn (int $id): array => ['id' => $id, 'name' => 'Synthetic', 'kind' => 'customer',
				'taxId' => null, 'active' => $id !== 403], array_values(array_intersect($ids, self::CONTACTS)))];
		});
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$db = $this->db();
		return new SectorContactService($db, $finance, $time, new RunRepository($db));
	}

	private static function code(callable $call): string {
		try {
			$call();
		} catch (DomainException $e) {
			return $e->getMessage();
		}
		return 'none';
	}

	public function testReplaceNormalizesAndLists(): void {
		$saved = $this->service()->replace(self::SPACE, [
			['taxId' => '11.222.333/0001-81', 'sector' => '  North Office ', 'contactId' => 401],
			['taxId' => '12.abc.345/01de-35', 'sector' => 'Saúde', 'contactId' => 403],
			['taxId' => '11222333000181', 'sector' => 'south', 'contactId' => 402],
		], 'synthetic-manager');
		self::assertSame([
			['taxId' => '11222333000181', 'sector' => 'north office', 'contactId' => 401, 'updatedBy' => 'synthetic-manager',
				'updatedAt' => 1775000000],
			['taxId' => '11222333000181', 'sector' => 'south', 'contactId' => 402, 'updatedBy' => 'synthetic-manager',
				'updatedAt' => 1775000000],
			['taxId' => '12ABC34501DE35', 'sector' => 'saúde', 'contactId' => 403, 'updatedBy' => 'synthetic-manager',
				'updatedAt' => 1775000000],
		], $saved);
		self::assertSame(['11222333000181' => ['north office' => 401, 'south' => 402], '12ABC34501DE35' => ['saúde' => 403]],
			$this->service()->lookup(self::SPACE));
		self::assertSame([], $this->service()->list(self::SPACE + 1));
	}

	public function testReplaceKeepsUnchangedRowsAndRemovesTheOthers(): void {
		$this->service()->replace(self::SPACE, [
			['taxId' => '11222333000181', 'sector' => 'north', 'contactId' => 401],
			['taxId' => '11222333000181', 'sector' => 'south', 'contactId' => 402],
			['taxId' => '11222333000181', 'sector' => 'east', 'contactId' => 402],
		], 'synthetic-manager');
		$this->now += 60;
		$saved = $this->service()->replace(self::SPACE, [
			['taxId' => '11222333000181', 'sector' => 'NORTH', 'contactId' => 401],
			['taxId' => '11222333000181', 'sector' => 'south', 'contactId' => 403],
		], 'synthetic-other');
		self::assertSame([
			['north', 401, 'synthetic-manager', 1775000000],
			['south', 403, 'synthetic-other', 1775000060],
		], array_map(static fn (array $r): array => [$r['sector'], $r['contactId'], $r['updatedBy'], $r['updatedAt']], $saved));
		self::assertSame(['begin' => 2, 'commit' => 2, 'rollBack' => 0], $this->transactions);
		self::assertSame([], $this->service()->replace(self::SPACE, [], 'synthetic-manager'));
	}

	public function testReplaceReadsTheCurrentRowsUnderTheWorkspaceLock(): void {
		$this->service()->replace(self::SPACE, [['taxId' => '11222333000181', 'sector' => 'north', 'contactId' => 401]],
			'synthetic-manager');
		// Another replace commits after our validation, before we hold the lock: its rows are read under the
		// lock and replaced whole, never mixed with ours.
		$done = false;
		$this->onWrite = function (array $write) use (&$done): ?int {
			if (!$done && $write['op'] === 'update' && $write['table'] === 'lfcp_closings'
				&& ($write['where']['competence'] ?? null) === RunRepository::SPACE_LOCK) {
				$done = true;
				$this->tables['lfcp_sector_contacts'] = [['id' => 900, 'space_id' => self::SPACE, 'tax_id' => '11222333000181',
					'sector' => 'west', 'contact_id' => 402, 'updated_by' => 'synthetic-other', 'updated_at' => 1775000030]];
			}
			return null;
		};
		$saved = $this->service()->replace(self::SPACE, [['taxId' => '11222333000181', 'sector' => 'south', 'contactId' => 402]],
			'synthetic-manager');
		self::assertTrue($done);
		self::assertSame([['south', 402]], array_map(static fn (array $r): array => [$r['sector'], $r['contactId']], $saved));
		$lock = array_values(array_filter($this->writes, static fn (array $w): bool => $w['table'] === 'lfcp_closings'));
		self::assertSame(['space_id' => self::SPACE, 'competence' => RunRepository::SPACE_LOCK], $lock[0]['where']);
	}

	public function testReplaceValidatesEveryRowBeforeWriting(): void {
		$row = ['taxId' => '11222333000181', 'sector' => 'north', 'contactId' => 401];
		$replace = fn (mixed $rows): string => self::code(fn () => $this->service()->replace(self::SPACE, $rows, 'synthetic-manager'));
		self::assertSame('invalid_sector_contacts', $replace(null));
		self::assertSame('invalid_sector_contacts', $replace(['a' => $row]));
		self::assertSame('invalid_sector_contacts', $replace([$row, 'x']));
		self::assertSame('invalid_sector_contacts', $replace([['contactId' => '401'] + $row]));
		self::assertSame('invalid_sector_contacts', $replace([['contactId' => 0] + $row]));
		self::assertSame('invalid_sector_contacts', $replace([['taxId' => 11222333000181] + $row]));
		self::assertSame('invalid_sector_contacts', $replace([array_diff_key($row, ['sector' => true])]));
		self::assertSame('invalid_tax_id', $replace([['taxId' => ' . / - '] + $row]));
		self::assertSame('invalid_tax_id', $replace([['taxId' => 'cnpj#1'] + $row]));
		self::assertSame('invalid_tax_id', $replace([['taxId' => str_repeat('1', 41)] + $row]));
		self::assertSame('invalid_sector', $replace([['sector' => '  '] + $row]));
		self::assertSame('invalid_sector', $replace([['sector' => str_repeat('s', 121)] + $row]));
		self::assertSame('invalid_sector', $replace([['sector' => "north\nside"] + $row]));
		self::assertSame('duplicate_sector_contact', $replace([$row, ['taxId' => '11.222.333/0001-81', 'sector' => ' NORTH ',
			'contactId' => 402] + $row]));
		self::assertSame('contact_not_found', $replace([$row, ['sector' => 'south', 'contactId' => 499] + $row]));
		$rows = [];
		for ($i = 0; $i <= SectorContactService::MAX_ROWS; $i++) {
			$rows[] = ['sector' => 's' . $i] + $row;
		}
		self::assertSame('too_many_sector_contacts', $replace($rows));
		self::assertSame([], $this->writes);
		// At the limit: one contact read per 500 distinct ids at most.
		array_pop($rows);
		self::assertCount(SectorContactService::MAX_ROWS, $this->service()->replace(self::SPACE, $rows, 'synthetic-manager'));
		self::assertSame([[401]], array_slice($this->contactReads, -1));
	}

	public function testDeleteNormalizesThePair(): void {
		$this->service()->replace(self::SPACE, [['taxId' => '11222333000181', 'sector' => 'north', 'contactId' => 401]],
			'synthetic-manager');
		self::assertSame('mapping_not_found', self::code(fn () => $this->service()->delete(self::SPACE + 1, '11222333000181', 'north')));
		self::assertSame('invalid_tax_id', self::code(fn () => $this->service()->delete(self::SPACE, '', 'north')));
		self::assertSame('invalid_sector', self::code(fn () => $this->service()->delete(self::SPACE, '11222333000181', ' ')));
		$this->service()->delete(self::SPACE, '11.222.333/0001-81', ' North ');
		self::assertSame([], $this->service()->list(self::SPACE));
		self::assertSame('mapping_not_found', self::code(fn () => $this->service()->delete(self::SPACE, '11222333000181', 'north')));
	}
}
