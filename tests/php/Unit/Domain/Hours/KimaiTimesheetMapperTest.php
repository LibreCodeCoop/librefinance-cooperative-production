<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Hours;

use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\KimaiTimesheetMapper;
use PHPUnit\Framework\TestCase;

final class KimaiTimesheetMapperTest extends TestCase {
	/** @return array<string, mixed> */
	public static function sheet(int $id, int $user, int $project, int $customer, int $duration,
		string $begin = '2026-03-02T09:00:00-0300', ?string $end = '2026-03-02T17:00:00-0300'): array {
		return ['id' => $id, 'begin' => $begin, 'end' => $end, 'duration' => $duration,
			'user' => ['id' => $user, 'username' => 'synthetic' . $user, 'accountNumber' => 'ACC' . $user],
			'project' => ['id' => $project, 'name' => 'Synthetic project', 'customer' => ['id' => $customer, 'name' => 'Synthetic']],
			'activity' => ['id' => 1, 'name' => 'Synthetic activity']];
	}

	public function testMapsUsersAndCustomersAndSkipsRunningAndEmpty(): void {
		$result = KimaiTimesheetMapper::map([
			self::sheet(1, 10, 100, 1000, 3600),
			self::sheet(2, 11, 101, 1001, 1800),
			self::sheet(3, 10, 100, 1000, 0, end: null),
			self::sheet(4, 10, 100, 1000, 0),
		], '2026-03', 'username', ['synthetic10' => 7, 'synthetic11' => 8], ['1000' => 50, '1001' => 51]);
		self::assertSame([
			['row' => 1, 'memberId' => 7, 'contactId' => 50, 'seconds' => 3600],
			['row' => 2, 'memberId' => 8, 'contactId' => 51, 'seconds' => 1800],
		], $result['entries']);
		self::assertSame(2, $result['skipped']);
		self::assertSame([100 => 1000, 101 => 1001], $result['projects']);
		self::assertSame([1000 => 50, 1001 => 51], $result['kimaiCustomers']);
	}

	public function testUserFieldIdAcceptsNonExpandedUser(): void {
		$sheet = self::sheet(1, 10, 100, 1000, 60);
		$sheet['user'] = 10;
		$result = KimaiTimesheetMapper::map([$sheet], '2026-03', 'id', ['10' => 7], ['1000' => 50]);
		self::assertSame(7, $result['entries'][0]['memberId']);
	}

	public function testUnlinkedAndUnmappedReportedOnce(): void {
		try {
			KimaiTimesheetMapper::map([
				self::sheet(1, 10, 100, 1000, 60),
				self::sheet(2, 10, 100, 1000, 60),
				self::sheet(3, 12, 102, 1002, 60),
				self::sheet(4, 12, 102, 1002, 60, begin: '2026-04-01T00:10:00+0000'),
				['id' => 5, 'begin' => '2026-03-03T10:00:00', 'end' => '2026-03-03T11:00:00', 'duration' => 3600,
					'user' => 12, 'project' => 102],
			], '2026-03', 'accountNumber', ['ACC12' => 9], ['1002' => 52]);
			self::fail('expected ImportErrors');
		} catch (ImportErrors $e) {
			self::assertSame([
				['row' => 1, 'column' => 'user', 'code' => 'kimai_user_not_linked', 'reference' => '10'],
				['row' => 1, 'column' => 'customer', 'code' => 'customer_not_mapped', 'reference' => '1000'],
				['row' => 4, 'column' => 'begin', 'code' => 'outside_competence', 'reference' => '4'],
				['row' => 5, 'column' => 'project', 'code' => 'timesheet_not_expanded', 'reference' => '5'],
			], $e->errors);
		}
	}

	public function testContractedSeconds(): void {
		self::assertSame(0, KimaiTimesheetMapper::contractedSeconds(0, []));
		self::assertSame(7200, KimaiTimesheetMapper::contractedSeconds(7200, [3600]));
		self::assertSame(9000, KimaiTimesheetMapper::contractedSeconds(7200, [3600, 5400, 0]));
		self::assertSame(3600, KimaiTimesheetMapper::contractedSeconds(-1, [3600, -5]));
	}
}
