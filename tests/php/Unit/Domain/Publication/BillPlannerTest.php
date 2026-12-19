<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Publication;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Publication\BillPlanner;
use OCA\LibreFinanceCooperativeProduction\Domain\Publication\PublicationSettings;
use PHPUnit\Framework\TestCase;

/**
 * The bills of an approved run in the legacy shape (PDC per member, FRRA per
 * natural person, one bill per withheld tax). Synthetic members and money.
 */
final class BillPlannerTest extends TestCase {
	private const CPF = '12345678909';
	private const CNPJ = '11222333000181';
	private const RUN = ['id' => 10, 'competence' => '2026-06', 'revenueCompetence' => '2026-07'];
	private const CONTACTS = [1 => 500, 2 => 501];

	/** @return list<array<string, mixed>> */
	public static function members(): array {
		return [
			// Listed out of order: bills follow the member id.
			['member_id' => 2, 'tax_id' => self::CNPJ, 'production_cents' => 50000, 'frra_cents' => 0, 'allowance_cents' => 0,
				'gross_cents' => 50000, 'inss_cents' => 0, 'irpf_cents' => 0, 'other_discounts_cents' => 0, 'net_cents' => 50000],
			['member_id' => 1, 'tax_id' => self::CPF, 'production_cents' => 100000, 'frra_cents' => 8333,
				'allowance_cents' => 20000, 'gross_cents' => 71667, 'inss_cents' => 7883, 'irpf_cents' => 1000,
				'other_discounts_cents' => 5000, 'capital_cents' => 3000, 'net_cents' => 77784],
		];
	}

	public static function settings(): PublicationSettings {
		return new PublicationSettings(900, 901, 11, 33, 38);
	}

	public function testPlansTheLegacyBills(): void {
		$plan = (new BillPlanner())->plan(self::RUN, self::members(), self::CONTACTS, self::settings(), null, '2026-07-20', 1);
		// August 1st 2026 is a Saturday: five business days later is Friday the 7th; FRRA on December 8th.
		self::assertSame(['2026-08-07', '2026-12-08'], [$plan['dueOn'], $plan['frraDueOn']]);
		self::assertSame(['PDC_' . self::CPF . '-2026-07', 'PDC_' . self::CNPJ . '-2026-07', 'FRRA_' . self::CPF . '-2026-07-M',
			'INSS_2026-07', 'IRRF_2026-07'], array_column($plan['bills'], 'number'));
		self::assertSame([['kind' => 'production', 'memberId' => 1], ['kind' => 'production', 'memberId' => 2],
			['kind' => 'frra', 'memberId' => 1], ['kind' => 'inss', 'memberId' => null], ['kind' => 'irpf', 'memberId' => null]],
			$plan['meta']);
		self::assertSame([500, 501, 500, 900, 901], array_column($plan['bills'], 'contactId'));
		self::assertSame([11, 11, 33, 38, 38], array_column($plan['bills'], 'categoryId'));
		self::assertSame(['2026-08-07', '2026-08-07', '2026-12-08', '2026-08-07', '2026-08-07'], array_column($plan['bills'], 'dueOn'));
		self::assertSame(['2026-07-20'], array_values(array_unique(array_column($plan['bills'], 'issueOn'))));
		self::assertSame(['BR'], array_values(array_unique(array_column($plan['bills'], 'country'))));

		$pdc = $plan['bills'][0];
		self::assertSame([
			['description' => 'Bruto produção', 'amountMinor' => 71667, 'withholdings' => [
				['code' => 'INSS', 'label' => 'INSS', 'amountMinor' => 7883],
				['code' => 'IRRF', 'label' => 'IRRF', 'amountMinor' => 1000]]],
			['description' => 'Ajuda de custo', 'amountMinor' => 20000],
			['description' => 'Descontos (adiantamentos, desconto líquido)', 'amountMinor' => -2000],
			['description' => 'Integralização de cota parte', 'amountMinor' => -3000],
		], $pdc['lines']);
		self::assertSame(77784, self::total($pdc));
		self::assertSame('lfcp:run:10:r1:member:1', $pdc['reference']);
		self::assertStringContainsString("Produção realizada no mês: 2026-06\nCompetência: 2026-07", $pdc['notes']);
		self::assertStringContainsString('Base de cálculo: 1.000,00', $pdc['notes']);
		self::assertStringContainsString('FRRA: 83,33', $pdc['notes']);
		self::assertStringContainsString('Dia útil padrão de pagamento: 5º', $pdc['notes']);
		// A legal entity: the whole base, no withholding, no allowance, no FRRA.
		self::assertSame([['description' => 'Bruto produção', 'amountMinor' => 50000, 'withholdings' => []]],
			$plan['bills'][1]['lines']);
		self::assertSame([['description' => 'FRRA Referente ao ano/mês: 2026-07', 'amountMinor' => 8333]], $plan['bills'][2]['lines']);
		self::assertStringContainsString('Critério competência FRRA: financeira', $plan['bills'][2]['notes']);
		self::assertSame([['description' => 'INSS Documento: PDC_' . self::CPF . '-2026-07', 'amountMinor' => 7883]],
			$plan['bills'][3]['lines']);
		self::assertSame([['description' => 'IRRF Documento: PDC_' . self::CPF . '-2026-07', 'amountMinor' => 1000]],
			$plan['bills'][4]['lines']);
		// What the members receive plus what goes to the government equals what they produced minus reserve and discounts.
		self::assertSame(50000 + 100000 - 8333 - 5000, array_sum(array_map(self::total(...),
			[$plan['bills'][0], $plan['bills'][1], $plan['bills'][3], $plan['bills'][4]])));
	}

	public function testLiquidDiscountsAndAdvancesAreSeparateLines(): void {
		// Legacy insereLiquidDiscounts (order 10) and aplicaAdiantamentos (order 20): one negative item each.
		$members = self::members();
		$members[1] = array_replace($members[1], ['other_discounts_cents' => 3000 + 1500 + 700 + 300,
			'liquid_discount_cents' => 1500, 'advances_cents' => 1000, 'net_cents' => 77784 - 500]);
		$deductions = [1 => [
			['kind' => 'member_advance', 'amountCents' => 700, 'number' => 'ADV-1', 'date' => '2026-07-05', 'journalId' => null],
			['kind' => 'liquid_discount', 'amountCents' => 1500, 'number' => 'PLAN-7', 'date' => '2026-07-10', 'journalId' => null],
			['kind' => 'member_advance', 'amountCents' => 300, 'number' => null, 'date' => '2026-07-12', 'journalId' => 42],
		]];
		$plan = (new BillPlanner())->plan(self::RUN, $members, self::CONTACTS, self::settings(), null, '2026-07-20', 1, $deductions);
		$pdc = $plan['bills'][0];
		self::assertSame([
			['description' => 'Desconto líquido - Número: PLAN-7, data: 2026-07-10', 'amountMinor' => -1500],
			['description' => 'Adiantamento - Número: ADV-1, data: 2026-07-05', 'amountMinor' => -700],
			['description' => 'Adiantamento - Lançamento: 42, data: 2026-07-12', 'amountMinor' => -300],
			['description' => 'Integralização de cota parte', 'amountMinor' => -3000],
		], array_slice($pdc['lines'], 2));
		self::assertSame(77784 - 500, self::total($pdc));
		// A statement without deductions has no discount line but the capital.
		$members[0] += ['liquid_discount_cents' => 0, 'advances_cents' => 0];
		self::assertSame([['description' => 'Bruto produção', 'amountMinor' => 50000, 'withholdings' => []]],
			(new BillPlanner())->plan(self::RUN, $members, self::CONTACTS, self::settings(), null, '2026-07-20', 1,
				$deductions)['bills'][1]['lines']);

		// Lines that do not add up to the statement are refused.
		foreach ([[1 => [$deductions[1][0]]], [1 => [['kind' => 'other'] + $deductions[1][0]]],
			[1 => [...$deductions[1], ['kind' => 'liquid_discount', 'amountCents' => 1, 'number' => 'X', 'date' => null,
				'journalId' => null]]]] as $wrong) {
			try {
				(new BillPlanner())->plan(self::RUN, $members, self::CONTACTS, self::settings(), null, '2026-07-20', 1, $wrong);
				self::fail('inconsistent deductions accepted');
			} catch (DomainException $e) {
				self::assertSame('publication_inconsistent_run', $e->getMessage());
			}
		}
	}

	public function testLaterRevisionsCarryASuffix(): void {
		$plan = (new BillPlanner())->plan(self::RUN, self::members(), self::CONTACTS, self::settings(), null, '2026-07-20', 2);
		self::assertSame(['PDC_' . self::CPF . '-2026-07-R2', 'PDC_' . self::CNPJ . '-2026-07-R2',
			'FRRA_' . self::CPF . '-2026-07-M-R2', 'INSS_2026-07-R2', 'IRRF_2026-07-R2'], array_column($plan['bills'], 'number'));
		self::assertSame('lfcp:run:10:r2:inss', $plan['bills'][3]['reference']);
	}

	public function testNeverBackdatesAndHonoursThePaymentDay(): void {
		$late = (new BillPlanner())->plan(self::RUN, self::members(), self::CONTACTS, self::settings(), null, '2026-12-19', 1);
		self::assertSame(['2026-12-19', '2026-12-19'], [$late['dueOn'], $late['frraDueOn']]);
		self::assertSame(['2026-08-31', '2026-12-08'], BillPlanner::schedule('2026-06', 31, self::settings()));
		self::assertSame(['2027-02-28', '2027-12-08'], BillPlanner::schedule('2026-12', 31, self::settings()));
		// FRRA paid in June: a payment month after June pays it the next June.
		self::assertSame(['2026-08-07', '2027-06-08'], BillPlanner::schedule('2026-06', null,
			new PublicationSettings(frraPaymentMonth: 6)));
		self::assertSame('2026-08-01', BillPlanner::schedule('2026-06', null, new PublicationSettings(paymentBusinessDays: 0))[0]);
		self::assertSame('2026-08-03', BillPlanner::addBusinessDays(new DateTimeImmutable('2026-07-31'), 1)->format('Y-m-d'));
		self::assertSame('1.234.567,05', BillPlanner::money(123456705));
	}

	public function testMissingSettingsAndInconsistentRunsAreRefused(): void {
		$planner = new BillPlanner();
		$cases = [
			'publication_not_configured' => [self::members(), new PublicationSettings(900, 901, null, 33, 38)],
			'publication_not_configured ' => [self::members(), new PublicationSettings(900, 901, 11, null, 38)],
			'publication_not_configured  ' => [self::members(), new PublicationSettings(null, 901, 11, 33, 38)],
			'publication_not_configured   ' => [self::members(), new PublicationSettings(900, 901, 11, 33, null)],
		];
		$broken = self::members();
		$broken[1]['net_cents']++;
		$cases['publication_inconsistent_run'] = [$broken, self::settings()];
		$capital = self::members();
		$capital[1]['capital_cents'] = 5001;
		$cases['publication_inconsistent_run '] = [$capital, self::settings()];
		$capital[1]['capital_cents'] = -1;
		$cases['publication_inconsistent_run  '] = [$capital, self::settings()];
		$negative = self::members();
		$negative[1] = array_replace($negative[1], ['other_discounts_cents' => 90000, 'net_cents' => 71667 + 20000 - 90000 - 8883]);
		$cases['member_net_not_positive'] = [$negative, self::settings()];
		foreach ($cases as $code => [$members, $settings]) {
			try {
				$planner->plan(self::RUN, $members, self::CONTACTS, $settings, null, '2026-07-20', 1);
				self::fail('expected ' . $code);
			} catch (DomainException $e) {
				self::assertSame(trim($code), $e->getMessage());
			}
		}
		try {
			$planner->plan(self::RUN, self::members(), [1 => 500], self::settings(), null, '2026-07-20', 1);
			self::fail('expected member_not_found');
		} catch (DomainException $e) {
			self::assertSame('member_not_found', $e->getMessage());
		}
		// A legal entity needs no FRRA or tax settings; a member with nothing is skipped.
		$zero = ['member_id' => 3, 'tax_id' => '11444777000161', 'production_cents' => 0, 'frra_cents' => 0,
			'allowance_cents' => 0, 'gross_cents' => 0, 'inss_cents' => 0, 'irpf_cents' => 0, 'other_discounts_cents' => 0,
			'net_cents' => 0];
		$plan = $planner->plan(self::RUN, [self::members()[0], $zero], self::CONTACTS + [3 => 502],
			new PublicationSettings(productionCategoryId: 11), null, '2026-07-20', 1);
		self::assertSame(['PDC_' . self::CNPJ . '-2026-07'], array_column($plan['bills'], 'number'));
		try {
			$planner->plan(self::RUN, [$zero], [3 => 502], self::settings(), null, '2026-07-20', 1);
			self::fail('expected publication_empty');
		} catch (DomainException $e) {
			self::assertSame('publication_empty', $e->getMessage());
		}
	}

	public function testAPaymentInAnotherTaxYearIsRefusedForNaturalPersons(): void {
		$november = ['id' => 11, 'competence' => '2026-11', 'revenueCompetence' => '2026-12'];
		try {
			(new BillPlanner())->plan($november, self::members(), self::CONTACTS, self::settings(), null, '2026-12-20', 1);
			self::fail('expected tax_year_boundary');
		} catch (DomainException $e) {
			self::assertSame('tax_year_boundary', $e->getMessage());
		}
		// A legal entity has no withholding: its payment may fall in the next year.
		$plan = (new BillPlanner())->plan($november, [self::members()[0]], self::CONTACTS, self::settings(), null, '2026-12-20', 1);
		self::assertSame('2027-01-08', $plan['dueOn']);
	}

	public function testAllTheOtherDiscountsAsCapitalIsOneCotaParteLine(): void {
		$members = self::members();
		$members[1]['capital_cents'] = 5000;
		$plan = (new BillPlanner())->plan(self::RUN, $members, self::CONTACTS, self::settings(), null, '2026-07-20', 1);
		self::assertSame([['description' => 'Integralização de cota parte', 'amountMinor' => -5000]],
			array_slice($plan['bills'][0]['lines'], 2));
		self::assertSame(77784, self::total($plan['bills'][0]));
	}

	public function testTheTaxYearFollowsTheActualPaymentDate(): void {
		// Worked in October, scheduled for December 8th (FRRA in June, so no annual settlement):
		// published on January 5th the payment is then, in another tax year (legacy getDataPagamento).
		$october = ['id' => 12, 'competence' => '2026-10', 'revenueCompetence' => '2026-11'];
		$settings = new PublicationSettings(900, 901, 11, 33, 38, frraPaymentMonth: 6);
		$plan = (new BillPlanner())->plan($october, self::members(), self::CONTACTS, $settings, null, '2026-12-01', 1);
		self::assertSame('2026-12-08', $plan['dueOn']);
		try {
			(new BillPlanner())->plan($october, self::members(), self::CONTACTS, $settings, null, '2027-01-05', 1);
			self::fail('expected tax_year_boundary');
		} catch (DomainException $e) {
			self::assertSame('tax_year_boundary', $e->getMessage());
		}
	}

	public function testTheAnnualFrraSettlementMonthIsRefusedForNaturalPersons(): void {
		// Worked in October: paid in December, the FRRA payment month, where the legacy releases the
		// year's reserve inside the taxed production bill instead of publishing FRRA bills.
		$october = ['id' => 12, 'competence' => '2026-10', 'revenueCompetence' => '2026-11'];
		try {
			(new BillPlanner())->plan($october, self::members(), self::CONTACTS, self::settings(), null, '2026-11-20', 1);
			self::fail('expected frra_annual_settlement');
		} catch (DomainException $e) {
			self::assertSame('frra_annual_settlement', $e->getMessage());
		}
		$june = new PublicationSettings(900, 901, 11, 33, 38, frraPaymentMonth: 8);
		try {
			(new BillPlanner())->plan(self::RUN, self::members(), self::CONTACTS, $june, 15, '2026-07-20', 1);
			self::fail('expected frra_annual_settlement');
		} catch (DomainException $e) {
			self::assertSame('frra_annual_settlement', $e->getMessage());
		}
		// A legal entity has no FRRA: its month is published.
		$plan = (new BillPlanner())->plan($october, [self::members()[0]], self::CONTACTS, self::settings(), null, '2026-11-20', 1);
		self::assertSame(['PDC_' . self::CNPJ . '-2026-11'], array_column($plan['bills'], 'number'));
		// Another month is not a settlement.
		self::assertCount(5, (new BillPlanner())->plan(self::RUN, self::members(), self::CONTACTS, self::settings(), null,
			'2026-07-20', 1)['bills']);
	}

	/** @return array<string, mixed> a natural person of the October settlement run (legacy applyAnnualFrra) */
	private static function settled(): array {
		// Base 1000.00: allowance 200.00, own reserve 83.33, gross 716.67; released 416.67 of
		// the earlier months + 83.33 = 500.00; taxes on 1216.67 (synthetic amounts).
		return ['member_id' => 1, 'tax_id' => self::CPF, 'production_cents' => 100000, 'frra_cents' => 8333,
			'allowance_cents' => 20000, 'gross_cents' => 71667, 'inss_cents' => 13000, 'irpf_cents' => 9000,
			'other_discounts_cents' => 5000, 'capital_cents' => 3000, 'annual_frra_cents' => 50000,
			'net_cents' => 71667 + 20000 + 50000 - 5000 - 13000 - 9000];
	}

	public function testTheSettlementMonthReleasesTheReserveInsideTheProductionBill(): void {
		$october = ['id' => 12, 'competence' => '2026-10', 'revenueCompetence' => '2026-11'];
		$annual = [1 => [
			'lines' => [['revenue' => '2026-09', 'cents' => 20000], ['revenue' => '2026-10', 'cents' => 21667]],
			'offsets' => [['number' => 'FRRA_' . self::CPF . '-2026-09-M', 'cents' => 20000],
				['number' => 'FRRA_' . self::CPF . '-2026-10-M', 'cents' => 21667]],
		]];
		$plan = (new BillPlanner())->plan($october, [self::members()[0], self::settled()], self::CONTACTS, self::settings(),
			null, '2026-11-20', 1, annual: $annual);
		// No FRRA bill in the settlement month (legacy FRRA::save refuses): the reserve is in the production bill.
		self::assertSame(['PDC_' . self::CPF . '-2026-11', 'PDC_' . self::CNPJ . '-2026-11', 'INSS_2026-11', 'IRRF_2026-11'],
			array_column($plan['bills'], 'number'));
		self::assertSame('2026-12-08', $plan['dueOn']);
		$pdc = $plan['bills'][0];
		self::assertSame([
			['description' => 'Bruto produção', 'amountMinor' => 71667, 'withholdings' => [
				['code' => 'INSS', 'label' => 'INSS', 'amountMinor' => 13000],
				['code' => 'IRRF', 'label' => 'IRRF', 'amountMinor' => 9000]]],
			['description' => 'FRRA Referente ao ano/mês: 2026-09', 'amountMinor' => 20000],
			['description' => 'FRRA Referente ao ano/mês: 2026-10', 'amountMinor' => 21667],
			['description' => 'FRRA Referente ao ano/mês: 2026-11', 'amountMinor' => 8333],
			['description' => 'Ajuda de custo', 'amountMinor' => 20000],
			['description' => 'Descontos (adiantamentos, desconto líquido)', 'amountMinor' => -2000],
			['description' => 'Integralização de cota parte', 'amountMinor' => -3000],
			['description' => 'FRRA pago na fatura FRRA_' . self::CPF . '-2026-09-M', 'amountMinor' => -20000],
			['description' => 'FRRA pago na fatura FRRA_' . self::CPF . '-2026-10-M', 'amountMinor' => -21667],
		], $pdc['lines']);
		// The member's net less the FRRA bills already published, which pay their part on the same day.
		self::assertSame(114667 - 41667, self::total($pdc));
		self::assertStringContainsString('FRRA liberado no fechamento anual: 500,00', $pdc['notes']);
		self::assertStringContainsString('FRRA já publicado em faturas FRRA: 416,67', $pdc['notes']);
		self::assertSame([['description' => 'INSS Documento: PDC_' . self::CPF . '-2026-11', 'amountMinor' => 13000]],
			$plan['bills'][2]['lines']);

		// Taxes above the production continue on the released lines; imported sources have no FRRA bill.
		$small = array_replace(self::settled(), ['production_cents' => 5000, 'frra_cents' => 0, 'allowance_cents' => 0,
			'gross_cents' => 5000, 'inss_cents' => 6000, 'irpf_cents' => 1000, 'other_discounts_cents' => 0,
			'capital_cents' => 0, 'annual_frra_cents' => 41667, 'net_cents' => 5000 + 41667 - 7000]);
		$plan = (new BillPlanner())->plan($october, [$small], self::CONTACTS, self::settings(), null, '2026-11-20', 1,
			annual: [1 => ['lines' => $annual[1]['lines'], 'offsets' => []]]);
		self::assertSame([
			['description' => 'Bruto produção', 'amountMinor' => 5000, 'withholdings' => [
				['code' => 'INSS', 'label' => 'INSS', 'amountMinor' => 5000]]],
			['description' => 'FRRA Referente ao ano/mês: 2026-09', 'amountMinor' => 20000, 'withholdings' => [
				['code' => 'INSS', 'label' => 'INSS', 'amountMinor' => 1000],
				['code' => 'IRRF', 'label' => 'IRRF', 'amountMinor' => 1000]]],
			['description' => 'FRRA Referente ao ano/mês: 2026-10', 'amountMinor' => 21667],
		], $plan['bills'][0]['lines']);
		self::assertSame(39667, self::total($plan['bills'][0]));
	}

	public function testTheSettlementMonthKeepsTheDeductionLines(): void {
		$october = ['id' => 12, 'competence' => '2026-10', 'revenueCompetence' => '2026-11'];
		$member = self::settled() + ['liquid_discount_cents' => 1500, 'advances_cents' => 500];
		$deductions = [1 => [
			['kind' => 'liquid_discount', 'amountCents' => 1500, 'number' => 'PLAN-7', 'date' => '2026-11-10', 'journalId' => null],
			['kind' => 'member_advance', 'amountCents' => 500, 'number' => 'ADV-1', 'date' => '2026-11-05', 'journalId' => null],
		]];
		$annual = [1 => [
			'lines' => [['revenue' => '2026-09', 'cents' => 20000], ['revenue' => '2026-10', 'cents' => 21667]],
			'offsets' => [['number' => 'FRRA_' . self::CPF . '-2026-09-M', 'cents' => 20000]],
		]];
		$pdc = (new BillPlanner())->plan($october, [$member], self::CONTACTS, self::settings(), null, '2026-11-20', 1,
			$deductions, $annual)['bills'][0];
		self::assertSame([
			['description' => 'Ajuda de custo', 'amountMinor' => 20000],
			['description' => 'Desconto líquido - Número: PLAN-7, data: 2026-11-10', 'amountMinor' => -1500],
			['description' => 'Adiantamento - Número: ADV-1, data: 2026-11-05', 'amountMinor' => -500],
			['description' => 'Integralização de cota parte', 'amountMinor' => -3000],
			['description' => 'FRRA pago na fatura FRRA_' . self::CPF . '-2026-09-M', 'amountMinor' => -20000],
		], array_slice($pdc['lines'], 4));
		self::assertSame(114667 - 20000, self::total($pdc));
	}

	public function testTheSettlementMustMatchTheRun(): void {
		$october = ['id' => 12, 'competence' => '2026-10', 'revenueCompetence' => '2026-11'];
		$lines = [1 => ['lines' => [['revenue' => '2026-09', 'cents' => 20000], ['revenue' => '2026-10', 'cents' => 21667]],
			'offsets' => []]];
		$cases = [
			// A release computed for another FRRA month.
			'frra_annual_settlement' => [self::RUN, self::settled(), $lines],
			// The released lines do not add up to the statement.
			'publication_inconsistent_run' => [$october, self::settled(), [1 => ['lines' => [], 'offsets' => []]]],
			// The FRRA bills already published pay all of the net.
			'member_net_not_positive' => [$october, self::settled(),
				[1 => ['lines' => $lines[1]['lines'], 'offsets' => [['number' => 'FRRA_X', 'cents' => 114667]]]]],
		];
		foreach ($cases as $code => [$run, $member, $annual]) {
			try {
				(new BillPlanner())->plan($run, [$member], self::CONTACTS, self::settings(), null, '2026-07-20', 1, annual: $annual);
				self::fail('expected ' . $code);
			} catch (DomainException $e) {
				self::assertSame($code, $e->getMessage());
			}
		}
	}

	public function testSettingsAreValidated(): void {
		$defaults = (new PublicationSettings())->toArray();
		self::assertSame(['PDC_', 'FRRA_', 'INSS_', 'IRRF_', 'BR', 5, 12], [$defaults['productionPrefix'],
			$defaults['frraPrefix'], $defaults['inssPrefix'], $defaults['irpfPrefix'], $defaults['country'],
			$defaults['paymentBusinessDays'], $defaults['frraPaymentMonth']]);
		self::assertSame('PX_', (new PublicationSettings(productionPrefix: ' px_ '))->productionPrefix);
		$invalid = [
			'invalid_publication_contact' => ['inssContactId' => 0],
			'invalid_publication_category' => ['taxCategoryId' => -1],
			'invalid_payment_business_days' => ['paymentBusinessDays' => 23],
			'invalid_frra_payment_month' => ['frraPaymentMonth' => 13],
			'invalid_country' => ['country' => 'BRA'],
			'invalid_bill_prefix' => ['frraPrefix' => 'PDC_'],
			'invalid_bill_prefix ' => ['inssPrefix' => 'IN SS'],
		];
		foreach ($invalid as $code => $args) {
			try {
				new PublicationSettings(...$args);
				self::fail('expected ' . $code);
			} catch (DomainException $e) {
				self::assertSame(trim($code), $e->getMessage());
			}
		}
	}

	/** @param array<string, mixed> $bill */
	private static function total(array $bill): int {
		$total = 0;
		foreach ($bill['lines'] as $line) {
			$total += $line['amountMinor'] - array_sum(array_column($line['withholdings'] ?? [], 'amountMinor'));
		}
		return $total;
	}
}
