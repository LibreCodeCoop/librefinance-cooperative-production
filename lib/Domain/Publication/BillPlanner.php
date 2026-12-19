<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Publication;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Calendar\BusinessCalendar;

/**
 * Pure plan of the LibreFinance bills of an approved run, in the shape of
 * FinanceApi::createModuleBills, reproducing the legacy LibreCode publisher
 * (LibreCodeAkauntingPublisher) within the core API:
 *
 * - one production bill per member (`PDC_<taxId>-<revenue month>`, legacy
 *   ProducaoCooperativista): "Bruto produção" with the INSS and IRRF withheld
 *   recorded on it, "Ajuda de custo" (allowance) and negative lines for the
 *   member's other discounts: one "Desconto líquido" per liquid discount and
 *   one "Adiantamento" per advance read by the run (legacy
 *   insereLiquidDiscounts / aplicaAdiantamentos), and "Integralização de cota
 *   parte" (the capital retained); its total is the member's net;
 * - one FRRA bill per natural person with a reserve
 *   (`FRRA_<taxId>-<revenue month>-M`, legacy FRRA), due on the FRRA payment date;
 * - one bill per withheld tax to its government contact (`INSS_<revenue
 *   month>`, `IRRF_<revenue month>`, legacy InssIrpf), one line per member.
 *
 * A later revision (after an unpublish) adds `-R<n>` to every number: the
 * numbers of cancelled bills stay reserved in the core.
 */
final class BillPlanner {
	public const MAX_BILLS = 200;
	public const MAX_LINES = 100;
	public const KIND_PRODUCTION = 'production';
	public const KIND_FRRA = 'frra';
	public const KIND_INSS = 'inss';
	public const KIND_IRPF = 'irpf';

	/**
	 * @param array{id: int, competence: string, revenueCompetence: string} $run
	 * @param list<array<string, mixed>> $members lfcp_run_members rows
	 * @param array<int, int> $contacts member id → LibreFinance contact id
	 * @param ?int $paymentDay calendar day of the member payment (module settings), or null for the business-day rule
	 * @param string $issueOn YYYY-MM-DD, the publication date (never backdated, like the legacy)
	 * @param array<int, list<array{kind: string, amountCents: int, number: ?string, date: ?string, journalId: ?int}>> $deductions
	 *     member id → the counted liquid_discount and member_advance lines of the run
	 * @param array<int, array{lines: list<array{revenue: string, cents: int}>, offsets: list<array{number: string, cents: int}>}> $annual
	 *     FRRA settlement month: per member, the released reserves of the earlier months (their revenue month)
	 *     and the FRRA bills already published for them
	 * @return array{dueOn: string, frraDueOn: string, bills: list<array<string, mixed>>,
	 *     meta: list<array{kind: string, memberId: ?int}>}
	 */
	public function plan(array $run, array $members, array $contacts, PublicationSettings $settings, ?int $paymentDay,
		string $issueOn, int $revision, array $deductions = [], array $annual = []): array {
		if ($settings->productionCategoryId === null) {
			throw new DomainException('publication_not_configured');
		}
		$revenue = (string)$run['revenueCompetence'];
		$worked = (string)$run['competence'];
		$suffix = $revision > 1 ? '-R' . $revision : '';
		[$scheduled, $frraScheduled] = self::schedule($worked, $paymentDay, $settings);
		$dueOn = max($scheduled, $issueOn);
		$frraDueOn = max($frraScheduled, $issueOn);
		$settlement = (int)substr($scheduled, 5, 2) === $settings->frraPaymentMonth;
		foreach ($members as $m) {
			if (strlen((string)$m['tax_id']) !== 11) {
				continue;
			}
			// Legacy isAnnualFrraSettlement: in the FRRA payment month the year's reserve is released
			// inside the taxed production bill and no FRRA bill is published (FRRA::save refuses). The
			// run must have computed that release (a run calculated before it, or for another FRRA
			// month, is calculated again).
			if ($settlement !== (($m['annual_frra_cents'] ?? null) !== null)
				&& ((int)($m['gross_cents'] ?? 0) > 0 || (int)($m['annual_frra_cents'] ?? 0) > 0)) {
				throw new DomainException('frra_annual_settlement');
			}
			if ((int)($m['gross_cents'] ?? 0) <= 0 && (int)($m['annual_frra_cents'] ?? 0) <= 0) {
				continue;
			}
			// Legacy TaxYearPublicationGuard against getDataPagamento (the scheduled payment, or the
			// publication day when later): the IRPF of a natural person follows the worked month's
			// table, so a payment in another calendar year needs a fiscal review first.
			if (substr($dueOn, 0, 4) !== substr($worked, 0, 4)) {
				throw new DomainException('tax_year_boundary');
			}
		}
		$reference = static fn (string $what): string => 'lfcp:run:' . (int)$run['id'] . ':r' . $revision . ':' . $what;

		usort($members, static fn (array $a, array $b): int => (int)$a['member_id'] <=> (int)$b['member_id']);
		$production = [];
		$frra = [];
		$taxLines = [self::KIND_INSS => [], self::KIND_IRPF => []];
		foreach ($members as $m) {
			$memberId = (int)$m['member_id'];
			$taxId = (string)$m['tax_id'];
			$gross = (int)($m['gross_cents'] ?? 0);
			$allowance = (int)($m['allowance_cents'] ?? 0);
			$other = (int)($m['other_discounts_cents'] ?? 0);
			$inss = (int)($m['inss_cents'] ?? 0);
			$irpf = (int)($m['irpf_cents'] ?? 0);
			$reserve = (int)($m['frra_cents'] ?? 0);
			$capital = (int)($m['capital_cents'] ?? 0);
			$net = (int)$m['net_cents'];
			$released = (int)($m['annual_frra_cents'] ?? 0);
			if ($gross < 0 || $allowance < 0 || $other < 0 || $inss < 0 || $irpf < 0 || $reserve < 0
				|| $capital < 0 || $capital > $other || $released < 0
				|| $gross + $allowance + $released - $other - $inss - $irpf !== $net) {
				throw new DomainException('publication_inconsistent_run');
			}
			$contactId = $contacts[$memberId] ?? throw new DomainException('member_not_found');
			$number = $settings->productionPrefix . $taxId . '-' . $revenue . $suffix;
			// The release, one line per revenue month as the legacy reserve items (AnnualFrraSettlement):
			// the earlier months, then the month's own reserve; the FRRA bills already published for the
			// earlier months pay their part, so each is a negative line of this bill.
			$releaseLines = [];
			$offsets = [];
			if ($settlement && $released > 0) {
				$sum = 0;
				foreach ([...$annual[$memberId]['lines'] ?? [], ['revenue' => $revenue, 'cents' => $reserve]] as $line) {
					if ((int)$line['cents'] > 0) {
						$releaseLines[] = ['description' => 'FRRA Referente ao ano/mês: ' . $line['revenue'],
							'amountMinor' => (int)$line['cents']];
					}
					$sum += (int)$line['cents'];
				}
				if ($sum !== $released) {
					throw new DomainException('publication_inconsistent_run');
				}
				$offsets = $annual[$memberId]['offsets'] ?? [];
			}
			$paid = array_sum(array_column($offsets, 'cents'));
			if ($gross > 0 || $allowance > 0 || $released > 0) {
				if ($net - $paid <= 0) {
					throw new DomainException('member_net_not_positive');
				}
				$taxable = [];
				if ($gross > 0) {
					$taxable[] = ['description' => 'Bruto produção', 'amountMinor' => $gross];
				}
				$lines = self::withhold([...$taxable, ...$releaseLines], ['INSS' => $inss, 'IRRF' => $irpf]);
				if ($allowance > 0) {
					$lines[] = ['description' => 'Ajuda de custo', 'amountMinor' => $allowance];
				}
				$lines = [...$lines, ...self::deductionLines($m, $deductions[$memberId] ?? [], $other - $capital)];
				if ($capital > 0) {
					// The part of the discounts retained as capital (cota parte); no capital posting yet.
					$lines[] = ['description' => 'Integralização de cota parte', 'amountMinor' => -$capital];
				}
				foreach ($offsets as $offset) {
					$lines[] = ['description' => 'FRRA pago na fatura ' . $offset['number'], 'amountMinor' => -(int)$offset['cents']];
				}
				if (count($lines) > self::MAX_LINES) {
					throw new DomainException('publication_too_large');
				}
				$production[] = [[
					'contactId' => $contactId, 'number' => $number, 'issueOn' => $issueOn, 'dueOn' => $dueOn,
					'categoryId' => $settings->productionCategoryId, 'country' => $settings->country, 'lines' => $lines,
					'reference' => $reference('member:' . $memberId),
					'notes' => implode("\n", array_filter([
						'Produção realizada no mês: ' . $worked,
						'Competência: ' . $revenue,
						'Notas dos clientes pagas no mês: ' . $revenue,
						$paymentDay === null ? 'Dia útil padrão de pagamento: ' . $settings->paymentBusinessDays . 'º'
							: 'Dia de pagamento: ' . $paymentDay,
						'Previsão de pagamento no dia: ' . $scheduled,
						'Base de cálculo: ' . self::money((int)$m['production_cents']),
						$reserve > 0 ? 'FRRA: ' . self::money($reserve) : null,
						$settlement && $released > 0 ? 'FRRA liberado no fechamento anual: ' . self::money($released) : null,
						$paid > 0 ? 'FRRA já publicado em faturas FRRA: ' . self::money($paid) : null,
						'Execução: ' . (int)$run['id'] . ', revisão ' . $revision,
					])),
				], ['kind' => self::KIND_PRODUCTION, 'memberId' => $memberId]];
				if ($inss > 0) {
					$taxLines[self::KIND_INSS][] = ['description' => 'INSS Documento: ' . $number, 'amountMinor' => $inss];
				}
				if ($irpf > 0) {
					$taxLines[self::KIND_IRPF][] = ['description' => 'IRRF Documento: ' . $number, 'amountMinor' => $irpf];
				}
			} elseif ($net !== 0) {
				throw new DomainException('member_net_not_positive');
			}
			if ($reserve > 0 && !$settlement) {
				if ($settings->frraCategoryId === null) {
					throw new DomainException('publication_not_configured');
				}
				$frra[] = [[
					'contactId' => $contactId,
					'number' => $settings->frraPrefix . $taxId . '-' . $revenue . '-M' . $suffix,
					'issueOn' => $issueOn, 'dueOn' => $frraDueOn, 'categoryId' => $settings->frraCategoryId,
					'country' => $settings->country,
					'lines' => [['description' => 'FRRA Referente ao ano/mês: ' . $revenue, 'amountMinor' => $reserve]],
					'reference' => $reference('frra:' . $memberId),
					'notes' => implode("\n", [
						'Critério competência FRRA: financeira',
						'Produção realizada no mês: ' . $worked,
						'Dia útil padrão de pagamento: ' . $settings->paymentBusinessDays . 'º',
						'Previsão de pagamento no dia: ' . $frraScheduled,
						'Base de cálculo: ' . self::money((int)$m['production_cents']),
						'Execução: ' . (int)$run['id'] . ', revisão ' . $revision,
					]),
				], ['kind' => self::KIND_FRRA, 'memberId' => $memberId]];
			}
		}
		$taxes = [];
		foreach ([self::KIND_INSS => [$settings->inssContactId, $settings->inssPrefix],
			self::KIND_IRPF => [$settings->irpfContactId, $settings->irpfPrefix]] as $kind => [$contactId, $prefix]) {
			if ($taxLines[$kind] === []) {
				continue;
			}
			if ($contactId === null || $settings->taxCategoryId === null) {
				throw new DomainException('publication_not_configured');
			}
			if (count($taxLines[$kind]) > self::MAX_LINES) {
				throw new DomainException('publication_too_large');
			}
			$taxes[] = [[
				'contactId' => $contactId, 'number' => $prefix . $revenue . $suffix, 'issueOn' => $issueOn,
				'dueOn' => $dueOn, 'categoryId' => $settings->taxCategoryId, 'country' => $settings->country,
				'lines' => $taxLines[$kind], 'reference' => $reference($kind),
				'notes' => implode("\n", [
					($kind === self::KIND_INSS ? 'INSS' : 'IRRF') . ' retido da produção do mês: ' . $worked,
					'Competência: ' . $revenue,
					'Execução: ' . (int)$run['id'] . ', revisão ' . $revision,
				]),
			], ['kind' => $kind, 'memberId' => null]];
		}
		$all = array_merge($production, $frra, $taxes);
		if ($all === []) {
			throw new DomainException('publication_empty');
		}
		if (count($all) > self::MAX_BILLS) {
			throw new DomainException('publication_too_large');
		}
		return ['dueOn' => $dueOn, 'frraDueOn' => $frraDueOn, 'bills' => array_column($all, 0),
			'meta' => array_column($all, 1)];
	}

	/**
	 * The negative lines of a member's liquid discounts and advances (legacy
	 * items "Desconto líquido", order 10, and "Adiantamento", order 20, each
	 * described by the source document's number and date). A statement
	 * stored before the run read them (no liquid_discount_cents and
	 * advances_cents) folds the rest of the other discounts into one
	 * "Descontos" line. The lines must add up to the statement.
	 *
	 * @param array<string, mixed> $member lfcp_run_members row
	 * @param list<array{kind: string, amountCents: int, number: ?string, date: ?string, journalId: ?int}> $items
	 * @return list<array{description: string, amountMinor: int}>
	 */
	private static function deductionLines(array $member, array $items, int $rest): array {
		$discount = $member['liquid_discount_cents'] ?? null;
		$advances = $member['advances_cents'] ?? null;
		if ($discount === null && $advances === null && $items === []) {
			return $rest > 0 ? [['description' => 'Descontos (adiantamentos, desconto líquido)', 'amountMinor' => -$rest]] : [];
		}
		$sums = ['liquid_discount' => 0, 'member_advance' => 0];
		$lines = ['liquid_discount' => [], 'member_advance' => []];
		foreach ($items as $item) {
			$kind = $item['kind'];
			$cents = $item['amountCents'];
			if (!isset($sums[$kind]) || $cents <= 0) {
				throw new DomainException('publication_inconsistent_run');
			}
			$sums[$kind] += $cents;
			$source = $item['number'] !== null && $item['number'] !== ''
				? 'Número: ' . $item['number'] : 'Lançamento: ' . (int)$item['journalId'];
			$lines[$kind][] = ['description' => ($kind === 'member_advance' ? 'Adiantamento' : 'Desconto líquido')
				. ' - ' . $source . ($item['date'] !== null ? ', data: ' . $item['date'] : ''), 'amountMinor' => -$cents];
		}
		if ($sums['liquid_discount'] !== (int)$discount || $sums['member_advance'] !== (int)$advances
			|| $sums['liquid_discount'] + $sums['member_advance'] !== $rest) {
			throw new DomainException('publication_inconsistent_run');
		}
		return [...$lines['liquid_discount'], ...$lines['member_advance']];
	}

	/**
	 * The taxable lines with the withheld taxes attached, in order (INSS then
	 * IRRF), each tax on the first lines that still have room (a line never
	 * withholds more than its amount): the production line holds them, as
	 * before the settlement; in the FRRA settlement month a tax above the
	 * production continues on the released FRRA lines.
	 *
	 * @param list<array{description: string, amountMinor: int}> $lines
	 * @param array<string, int> $taxes code → cents
	 * @return list<array<string, mixed>>
	 */
	private static function withhold(array $lines, array $taxes): array {
		$room = array_column($lines, 'amountMinor');
		$withheld = array_fill(0, count($lines), []);
		foreach ($taxes as $code => $cents) {
			foreach ($lines as $i => $_) {
				if ($cents <= 0) {
					break;
				}
				$part = min($cents, $room[$i]);
				if ($part > 0) {
					$withheld[$i][] = ['code' => $code, 'label' => $code, 'amountMinor' => $part];
					$room[$i] -= $part;
					$cents -= $part;
				}
			}
			if ($cents > 0) {
				throw new DomainException('publication_inconsistent_run');
			}
		}
		$out = [];
		foreach ($lines as $i => $line) {
			$out[] = $i === 0 || $withheld[$i] !== [] ? $line + ['withholdings' => $withheld[$i]] : $line;
		}
		return $out;
	}

	/**
	 * Scheduled member payment and FRRA payment of a worked month (legacy
	 * Dates::getDataPagamento and getAnnualFrraDueAtForWork): the payment
	 * month is two months after the worked one (the month after the revenue
	 * month); the member is paid on the configured calendar day, else
	 * `paymentBusinessDays` business days after its first day; the FRRA in the
	 * FRRA month of that year (the next year when the payment month is later),
	 * on the same business day. Business days are Monday to Friday except the
	 * Brazilian national holidays the legacy skipped (BusinessCalendar).
	 *
	 * @return array{0: string, 1: string} YYYY-MM-DD
	 */
	public static function schedule(string $worked, ?int $paymentDay, PublicationSettings $settings): array {
		$payment = (new DateTimeImmutable($worked . '-01'))->modify('first day of +2 months');
		if ($paymentDay !== null) {
			$member = $payment->setDate((int)$payment->format('Y'), (int)$payment->format('n'),
				min($paymentDay, (int)$payment->format('t')));
		} else {
			$member = self::addBusinessDays($payment, $settings->paymentBusinessDays);
		}
		$year = (int)$payment->format('Y') + ((int)$payment->format('n') > $settings->frraPaymentMonth ? 1 : 0);
		$frra = self::addBusinessDays(new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $settings->frraPaymentMonth)),
			$settings->paymentBusinessDays);
		return [$member->format('Y-m-d'), $frra->format('Y-m-d')];
	}

	/** Carbon addBusinessDays with the legacy holidays (BusinessCalendar). */
	public static function addBusinessDays(DateTimeImmutable $day, int $days): DateTimeImmutable {
		return BusinessCalendar::addBusinessDays($day, $days);
	}

	/** Brazilian money format of cents (1.234,56), as the legacy notes. */
	public static function money(int $cents): string {
		$sign = $cents < 0 ? '-' : '';
		$cents = abs($cents);
		return $sign . number_format(intdiv($cents, 100), 0, ',', '.') . ',' . sprintf('%02d', $cents % 100);
	}
}
