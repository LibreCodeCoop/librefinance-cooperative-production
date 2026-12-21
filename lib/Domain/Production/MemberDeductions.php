<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Production;

/**
 * Pure selection of the member deductions of one revenue month from the
 * LibreFinance core reads (FinanceApi::cashEvents / documents), reproducing
 * the legacy `ProducaoCooperativista::atualizaDescontosLiquido` and
 * `atualizaAdiantamentos` (src/Service/ProducaoCooperativista.php:513-543 and
 * src/Service/Akaunting/Document/ProducaoCooperativista.php:369-458, 711-781):
 *
 * - liquid discount (desconto líquido): a bill of a category of the
 *   liquid_discount role whose competence is the revenue month, any status
 *   but cancelled (the legacy read every status). The legacy bill is the
 *   supplier's (a health plan, say) and names each member in a row of the
 *   document NOTES `Cooperado: <name>, CPF: <digits>, Valor: R$ <amount>`:
 *   each such row naming a member is that member's discount by the row's
 *   amount, the first row per member and bill (legacy `break`); a row whose
 *   amount cannot be read blocks the run (deduction_note_invalid). A bill
 *   whose notes name no member falls back to its LINES: each line whose
 *   description names a member's tax id (`CPF:` or `CNPJ:`) is that member's
 *   discount by the line's amount, the first such line per member and bill;
 *   a bill whose contact is a member is wholly that member's discount;
 * - advance (adiantamento): a PAID bill of a category of the member_advance
 *   role whose competence is the revenue month, its total deducted from the
 *   net of the member that is the bill's contact (legacy: `status = paid`,
 *   `archive = 0`, `tax_number` of the member, `transaction_of_month`);
 * - module extension: a standalone journal (no document) paid out on a
 *   category of either role in the revenue month, the member being the
 *   customer its override or `customer_cnpj` custom field names (cash
 *   events carry no contact).
 *
 * The competence is the module's: explicit override, else the core custom
 * field `transaction_of_month`, else the due month of the document (the
 * booking month of a journal), as for every other entry. An `ignore`
 * treatment excludes the entry. The deductions reduce only the net, never the
 * taxable gross (legacy `Values::calculaLiquido`).
 *
 * Every entry read is a line (counted or excluded with a reason). As in the
 * legacy, a bill that names no member is not deducted (excluded line
 * `not_a_member`, with the warning deduction_not_a_member);
 * a journal without a customer cannot name one and blocks
 * (deduction_without_member), one naming a contact that is not a member is
 * excluded and warned like a bill; a member without a statement in the run
 * (no production in the month) is an excluded line with a warning, as the
 * legacy only deducted from the members it settled.
 */
final class MemberDeductions {
	public const KIND_LIQUID_DISCOUNT = 'liquid_discount';
	public const KIND_ADVANCE = 'member_advance';
	/** Bill statuses a liquid discount counts in (legacy: every status). */
	private const DISCOUNT_STATUSES = ['draft', 'issued', 'partially_paid', 'paid'];

	/**
	 * @param string $competence revenue competence YYYY-MM
	 * @param list<array<string, mixed>> $events FinanceApi::cashEvents events of the window
	 * @param list<array<string, mixed>> $documents FinanceApi::documents read for the window (by id or due date)
	 * @param array<int, array{kind: string, parentId: ?int}> $categories category tree by id
	 * @param array{liquidDiscount: list<int>, memberAdvance: list<int>} $roots role roots
	 * @param array<string, array<string, mixed>> $overrides merged overrides of the production model ({@see InputRules})
	 * @param array<int, int> $memberOfContact LibreFinance contact id → member id
	 * @param array<string, int> $memberOfTaxId member tax id (digits) → member id
	 * @param array<int, mixed> $settled members with a statement in the run, by member id
	 * @return array{lines: list<array<string, mixed>>, blockers: list<array{code: string, reference: string}>,
	 *     warnings: list<array{code: string, reference: string}>,
	 *     members: array<int, array{liquidDiscountCents: int, advancesCents: list<int>}>}
	 */
	public function select(string $competence, array $events, array $documents, array $categories, array $roots,
		array $overrides, array $memberOfContact, array $memberOfTaxId, array $settled): array {
		$roles = [
			self::KIND_LIQUID_DISCOUNT => InputRules::withRole($categories, $roots['liquidDiscount'] ?? []),
			self::KIND_ADVANCE => InputRules::withRole($categories, $roots['memberAdvance'] ?? []),
		];
		$out = ['lines' => [], 'blockers' => [], 'warnings' => [], 'members' => []];
		if (($roots['liquidDiscount'] ?? []) === [] && ($roots['memberAdvance'] ?? []) === []) {
			return $out;
		}
		$role = static function (?int $category) use ($roles): ?string {
			foreach ($roles as $kind => $ids) {
				if ($category !== null && isset($ids[$category])) {
					return $kind;
				}
			}
			return null;
		};

		$byId = [];
		foreach ($documents as $document) {
			$byId[(int)$document['id']] ??= $document;
		}
		ksort($byId);
		foreach ($byId as $id => $document) {
			$category = $document['categoryId'] === null ? null : (int)$document['categoryId'];
			$kind = $role($category);
			if ($kind === null || $document['kind'] !== 'bill' || ($document['archived'] ?? false) === true) {
				continue;
			}
			$override = $overrides['document:' . $id] ?? null;
			if (InputRules::documentMonthOf($document, $override) !== $competence) {
				continue;
			}
			$status = (string)$document['status'];
			$line = ['kind' => $kind, 'key' => ($kind === self::KIND_ADVANCE ? 'advance:' : 'liquid-discount:') . 'document:' . $id,
				'identity' => null, 'eventKeys' => [], 'documentId' => $id, 'journalId' => null, 'categoryId' => $category,
				'contactId' => $document['contactId'] === null ? null : (int)$document['contactId'], 'memberId' => null,
				'bookedOn' => null, 'amountCents' => (int)$document['totalMinor'], 'fixedDiscountPercent' => null,
				'reason' => null, 'detail' => ['deduction' => $kind, 'number' => (string)$document['number'],
					'dueOn' => (string)$document['dueOn'], 'status' => $status]];
			$reason = match (true) {
				($override['treatment'] ?? null) === 'ignore' => 'ignored',
				$status === 'cancelled' => 'cancelled',
				$kind === self::KIND_ADVANCE && $status === 'draft' => 'draft',
				$kind === self::KIND_ADVANCE && $status !== 'paid' => 'unpaid',
				$kind === self::KIND_LIQUID_DISCOUNT && !in_array($status, self::DISCOUNT_STATUSES, true) => 'not_classified',
				$line['amountCents'] <= 0 => 'refund',
				default => null,
			};
			$memberContact = $line['contactId'] !== null && isset($memberOfContact[$line['contactId']]);
			if ($reason !== null || $kind === self::KIND_ADVANCE || $memberContact) {
				$this->place($out, $line, $reason, $overrides, $memberOfContact, $settled);
				continue;
			}
			// A supplier's bill: each member its notes name (legacy rows), else each line naming a
			// member's tax id, is that member's discount.
			$named = [];
			$noted = self::notedMembers((string)($document['notes'] ?? ''), $memberOfTaxId);
			foreach ($noted['invalid'] as $row) {
				$out['blockers'][] = ['code' => 'deduction_note_invalid', 'reference' => $line['key'] . ':note:' . $row];
			}
			foreach ($noted['members'] as $member => [$row, $cents]) {
				$named[$member] = true;
				$this->place($out, ['key' => $line['key'] . ':note:' . $row, 'amountCents' => $cents,
					'detail' => $line['detail'] + ['noteRow' => $row]] + $line, null, $overrides, $memberOfContact,
					$settled, $member);
			}
			foreach ($named === [] && $noted['invalid'] === [] ? ($document['lines'] ?? []) : [] as $item) {
				$member = self::namedMember((string)($item['description'] ?? ''), $memberOfTaxId);
				if ($member === null || isset($named[$member]) || (int)$item['totalMinor'] <= 0) {
					continue;
				}
				$named[$member] = true;
				$this->place($out, ['key' => $line['key'] . ':' . (int)$item['lineNo'],
					'amountCents' => (int)$item['totalMinor'], 'detail' => $line['detail'] + ['lineNo' => (int)$item['lineNo']]]
					+ $line, null, $overrides, $memberOfContact, $settled, $member);
			}
			if ($named === []) {
				$this->place($out, $line, 'not_a_member', $overrides, $memberOfContact, $settled);
			}
		}

		foreach ($events as $event) {
			if ($event['documentId'] !== null || $event['journalId'] === null) {
				continue;
			}
			$category = $event['categoryId'] === null ? null : (int)$event['categoryId'];
			$kind = $role($category);
			if ($kind === null || InputRules::eventMonthOf($event, $overrides) !== $competence) {
				continue;
			}
			$eventKey = (string)$event['eventKey'];
			$override = $overrides['event:' . $eventKey] ?? null;
			$cents = (int)$event['amountMinor'];
			$line = ['kind' => $kind, 'key' => ($kind === self::KIND_ADVANCE ? 'advance:' : 'liquid-discount:') . 'event:' . $eventKey,
				'identity' => null, 'eventKeys' => [$eventKey], 'documentId' => null, 'journalId' => (int)$event['journalId'],
				'categoryId' => $category, 'contactId' => $override['customerContactId'] ?? null, 'memberId' => null,
				'bookedOn' => (string)$event['bookedOn'], 'amountCents' => $cents, 'fixedDiscountPercent' => null,
				'reason' => null, 'detail' => ['deduction' => $kind]];
			$reason = match (true) {
				($event['reversed'] ?? false) === true || ($event['reversalOfJournalId'] ?? null) !== null => 'reversed',
				($override['treatment'] ?? null) === 'ignore' => 'ignored',
				$event['direction'] !== 'out' => 'refund',
				default => null,
			};
			if ($reason === null && $line['contactId'] === null) {
				// Cash events carry no contact: without a customer the member is unknown.
				$out['blockers'][] = $override['customerIssue'] ?? ['code' => 'deduction_without_member', 'reference' => $line['key']];
			}
			$this->place($out, $line, $reason, $overrides, $memberOfContact, $settled);
		}
		ksort($out['members']);
		$out['warnings'] = array_values($out['warnings']);
		return $out;
	}

	/**
	 * Count the line for its member, or exclude it with the reason (a
	 * contact that is not a member: not_a_member, warned for advances and
	 * journals; a member without a statement: member_without_production,
	 * warned). A journal without any contact stays a counted-kind line of a
	 * blocked run (the caller added the blocker).
	 *
	 * @param array{lines: list<array<string, mixed>>, blockers: list<array{code: string, reference: string}>,
	 *     warnings: array<array-key, array{code: string, reference: string}>,
	 *     members: array<int, array{liquidDiscountCents: int, advancesCents: list<int>}>} $out
	 * @param array<string, mixed> $line
	 * @param array<string, array<string, mixed>> $overrides
	 * @param array<int, int> $memberOfContact
	 * @param array<int, mixed> $settled
	 * @param ?int $member the member named by a bill line, else the line contact's
	 */
	private function place(array &$out, array $line, ?string $reason, array $overrides, array $memberOfContact,
		array $settled, ?int $member = null): void {
		$contact = $line['contactId'];
		$member ??= $contact === null ? null : ($memberOfContact[$contact] ?? null);
		$line['memberId'] = $member;
		$keys = $line['documentId'] === null ? [] : ['document:' . $line['documentId']];
		foreach ($line['eventKeys'] as $eventKey) {
			$keys[] = 'event:' . $eventKey;
		}
		$adjustments = InputRules::adjustments($keys, $overrides);
		if ($adjustments !== []) {
			$line['adjustments'] = $adjustments;
		}
		$warn = static function (string $code) use (&$out, $line): void {
			$out['warnings'][$code . '|' . $line['key']] = ['code' => $code, 'reference' => $line['key']];
		};
		if ($reason === null && $member === null && ($contact !== null || $line['documentId'] !== null)) {
			// Legacy: a bill of another contact is never deducted from anyone.
			$reason = 'not_a_member';
		}
		if ($reason === 'not_a_member') {
			// Visible, never silent: a deduction bill or entry that names no member deducts nothing.
			$warn('deduction_not_a_member');
		}
		if ($reason === null && $member !== null && !isset($settled[$member])) {
			// Legacy: only the members settled in the month are deducted.
			$reason = 'member_without_production';
			$warn('deduction_member_without_production');
		}
		if ($reason !== null) {
			$line['kind'] = InputRules::KIND_EXCLUDED;
			$line['reason'] = $reason;
			$out['lines'][] = $line;
			return;
		}
		if ($member !== null) {
			$out['members'][$member] ??= ['liquidDiscountCents' => 0, 'advancesCents' => []];
			if ($line['kind'] === self::KIND_ADVANCE) {
				$out['members'][$member]['advancesCents'][] = $line['amountCents'];
			} else {
				$out['members'][$member]['liquidDiscountCents'] += $line['amountCents'];
			}
		}
		$out['lines'][] = $line;
	}

	/**
	 * Members named in the rows of a bill's notes, legacy pattern
	 * `Cooperado: <name>, CPF: <digits>[,;] Valor: [R$ ]<amount>` (amount in
	 * Brazilian format, comma for cents, dots only between thousands): the
	 * first row per member, with its 1-based row number and amount in cents.
	 * A row of the pattern whose amount cannot be read, or is not positive, is
	 * reported in `invalid`; rows naming a tax id that is not a member are
	 * ignored, as in the legacy.
	 *
	 * @param array<string, int> $memberOfTaxId
	 * @return array{members: array<int, array{0: int, 1: int}>, invalid: list<int>}
	 */
	private static function notedMembers(string $notes, array $memberOfTaxId): array {
		$out = ['members' => [], 'invalid' => []];
		foreach (explode("\n", $notes) as $index => $row) {
			if (preg_match('/^Cooperado: .*CPF: (?<cpf>\d+)[,;]? Valor: (?:R\$ ?)?(?<value>.*)$/iu', $row, $m) !== 1) {
				continue;
			}
			$member = $memberOfTaxId[InputRules::taxId($m['cpf']) ?? ''] ?? null;
			if ($member === null) {
				continue;
			}
			$cents = self::noteCents($m['value']);
			if ($cents === null) {
				$out['invalid'][] = $index + 1;
				continue;
			}
			$out['members'][$member] ??= [$index + 1, $cents];
		}
		return $out;
	}

	/** Brazilian money text (`1.592,65`, `R$ 10`, `10,5`) to positive cents, or null. */
	private static function noteCents(string $value): ?int {
		$text = preg_replace('/\s+/u', '', $value) ?? '';
		$text = preg_replace('/^R\$/i', '', $text) ?? '';
		if (preg_match('/\A(?:([0-9]+)|([0-9]{1,3}(?:\.[0-9]{3})+))(?:,([0-9]{1,2}))?\z/', $text, $m) !== 1) {
			return null;
		}
		$units = str_replace('.', '', $m[1] !== '' ? $m[1] : $m[2]);
		if (strlen(ltrim($units, '0')) > 13) {
			return null;
		}
		$cents = (int)$units * 100 + (int)str_pad($m[3] ?? '', 2, '0');
		return $cents > 0 ? $cents : null;
	}

	/**
	 * The member whose tax id a bill line names (`CPF: <id>` or `CNPJ: <id>`,
	 * punctuation ignored; legacy note pattern `Cooperado: …, CPF: <digits>`).
	 *
	 * @param array<string, int> $memberOfTaxId
	 */
	private static function namedMember(string $description, array $memberOfTaxId): ?int {
		if (preg_match_all('/\b(?:CPF|CNPJ)\s*:?\s*([0-9A-Za-z.\/\-]{11,20})/i', $description, $matches) < 1) {
			return null;
		}
		foreach ($matches[1] as $taxId) {
			$normalized = InputRules::taxId($taxId);
			if ($normalized !== null && isset($memberOfTaxId[$normalized])) {
				return $memberOfTaxId[$normalized];
			}
		}
		return null;
	}
}
