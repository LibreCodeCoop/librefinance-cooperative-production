<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Publication;

use DateTimeImmutable;
use DomainException;

/**
 * The journals that record the capital (cota parte) retained from each
 * member's production in an approved closing (lfcp_run_members.capital_cents,
 * calculated or imported runs): one balanced journal per member with a
 * positive retention, dated the last day of the worked competence, debiting
 * the configured clearing account and crediting "Integralização retida em
 * folha a regularizar", both lines attributed to the member's contact. It
 * changes no production, discount, net or bank balance; see
 * docs/CAPITAL-RETENTION.md. Pure: reads and writes nothing.
 */
final class CapitalRetentionPlanner {
	/**
	 * @param array{id: int, competence: string} $run
	 * @param list<array<string, mixed>> $members lfcp_run_members rows of the run
	 * @param array<int, int> $contacts member id → LibreFinance contact id
	 * @return array{journals: list<array<string, mixed>>, meta: list<array{memberId: int, capitalCents: int}>}
	 */
	public function plan(array $run, array $members, array $contacts, int $debitAccountId, int $creditAccountId): array {
		$date = (new DateTimeImmutable($run['competence'] . '-01'))->format('Y-m-t');
		usort($members, static fn (array $a, array $b): int => (int)$a['member_id'] <=> (int)$b['member_id']);
		$journals = [];
		$meta = [];
		foreach ($members as $m) {
			$capital = (int)($m['capital_cents'] ?? 0);
			if ($capital <= 0) {
				continue;
			}
			$memberId = (int)$m['member_id'];
			$contact = $contacts[$memberId] ?? null;
			if ($contact === null) {
				throw new DomainException('member_not_found');
			}
			$journals[] = [
				'date' => $date,
				'description' => 'Integralização de capital retida na folha ' . $run['competence'],
				'reference' => 'run:' . $run['id'] . ':member:' . $memberId,
				'lines' => [
					['accountId' => $debitAccountId, 'debitMinor' => $capital, 'memberContactId' => $contact],
					['accountId' => $creditAccountId, 'creditMinor' => $capital, 'memberContactId' => $contact],
				],
			];
			$meta[] = ['memberId' => $memberId, 'capitalCents' => $capital];
		}
		if ($journals === []) {
			throw new DomainException('nothing_to_retain');
		}
		return ['journals' => $journals, 'meta' => $meta];
	}
}
