<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Production;

use OCA\LibreFinanceCooperativeProduction\Domain\Production\LegacyFields;
use PHPUnit\Framework\TestCase;

/**
 * Legacy entry adjustments read from core custom fields (synthetic values only).
 */
final class LegacyFieldsTest extends TestCase {
	public function testDefaultsReadTheFieldsOfOneEntity(): void {
		self::assertSame(['competence' => '2026-03', 'discountPercent' => '12.5', 'treatment' => 'include_pending',
			'customerTaxId' => '11222333000181', 'customerSector' => null, 'issues' => []],
			LegacyFields::defaults('invoice:1', ['transaction_of_month' => ' 2026-03 ', 'discount_percentage' => '12.50',
				'production_treatment' => 'Incluir mesmo sem pagamento', 'customer_cnpj' => '11.222.333/0001-81',
				'sector' => '', 'nfse' => '123']));
	}

	public function testTreatmentLabelsAndTheLegacyArchiveFlag(): void {
		$treatment = static fn (array $values): ?string => LegacyFields::defaults('bill:2', $values)['treatment'];
		self::assertNull($treatment(['production_treatment' => 'Automático (quando recebido)']));
		self::assertSame('include_pending', $treatment(['production_treatment' => 'incluir mesmo sem pagamento']));
		self::assertSame('ignore', $treatment(['production_treatment' => 'Ignorar na produção']));
		// Without a treatment an archived entry is ignored; a filled treatment supersedes the flag.
		self::assertSame('ignore', $treatment(['archive' => true]));
		self::assertNull($treatment(['archive' => false]));
		self::assertNull($treatment(['archive' => true, 'production_treatment' => 'Automático (quando recebido)']));
		self::assertSame([['code' => 'unknown_production_treatment', 'reference' => 'bill:2']],
			LegacyFields::defaults('bill:2', ['production_treatment' => 'Talvez'])['issues']);
	}

	public function testInvalidValuesAreIssuesNeverGuesses(): void {
		$defaults = LegacyFields::defaults('journal:3', ['transaction_of_month' => '2026-13',
			'discount_percentage' => '101', 'customer_cnpj' => 'not a tax id']);
		self::assertNull($defaults['competence']);
		self::assertNull($defaults['discountPercent']);
		self::assertNull($defaults['customerTaxId']);
		self::assertSame([
			['code' => 'invalid_custom_field_value', 'reference' => 'journal:3|transaction_of_month'],
			['code' => 'invalid_custom_field_value', 'reference' => 'journal:3|discount_percentage'],
			['code' => 'invalid_custom_field_value', 'reference' => 'journal:3|customer_cnpj'],
		], $defaults['issues']);
		// A zero discount is no discount; a comma decimal is read.
		self::assertNull(LegacyFields::defaults('invoice:4', ['discount_percentage' => '0'])['discountPercent']);
		self::assertSame('7.25', LegacyFields::defaults('invoice:4', ['discount_percentage' => '7,25'])['discountPercent']);
		self::assertSame('12ABC34501DE35', LegacyFields::taxId('12.abc.345/01de-35'));
		self::assertSame('11144477735', LegacyFields::taxId('111.444.777-35'));
	}

	public function testExplicitOverridesWinFieldByField(): void {
		$explicit = ['document:1' => ['competence' => '2026-05', 'discountPercent' => null, 'treatment' => null,
			'customerContactId' => null]];
		$defaults = ['document:1' => ['entity' => 'invoice:1'] + LegacyFields::defaults('invoice:1', [
			'transaction_of_month' => '2026-03', 'discount_percentage' => '10', 'customer_cnpj' => '11222333000181'])];
		$merged = LegacyFields::merge($explicit, $defaults, ['11222333000181' => [301]]);
		self::assertSame('2026-05', $merged['document:1']['competence']);
		self::assertSame('10', $merged['document:1']['discountPercent']);
		self::assertSame(301, $merged['document:1']['customerContactId']);
		self::assertSame(['competence' => 'override', 'discountPercent' => 'custom_field', 'customerContactId' => 'custom_field'],
			$merged['document:1']['sources']);
		self::assertSame([
			['entity' => 'document:1', 'field' => 'competence', 'source' => 'override', 'value' => '2026-05'],
			['entity' => 'document:1', 'field' => 'discountPercent', 'source' => 'custom_field', 'value' => '10'],
			['entity' => 'document:1', 'field' => 'customerContactId', 'source' => 'custom_field', 'value' => 301],
		], LegacyFields::adjustments(['document:1', 'event:alloc:9'], $merged));
	}

	public function testCustomerTaxIdResolution(): void {
		$default = static fn (array $values): array => ['entity' => 'bill:5'] + LegacyFields::defaults('bill:5', $values);
		$contacts = ['11222333000181' => [301], '11144477735' => [302, 303]];
		$issue = static fn (array $merged): ?array => $merged['document:5']['customerIssue'] ?? null;
		self::assertSame(['code' => 'customer_cnpj_unknown', 'reference' => 'bill:5|99888777000166'],
			$issue(LegacyFields::merge([], ['document:5' => $default(['customer_cnpj' => '99.888.777/0001-66'])], $contacts)));
		self::assertSame(['code' => 'customer_cnpj_ambiguous', 'reference' => 'bill:5|11144477735'],
			$issue(LegacyFields::merge([], ['document:5' => $default(['customer_cnpj' => '111.444.777-35'])], $contacts)));
		self::assertSame(['code' => 'customer_sector_unresolved', 'reference' => 'bill:5|11222333000181|north'],
			$issue(LegacyFields::merge([], ['document:5' => $default(['customer_cnpj' => '11222333000181',
				'sector' => 'north'])], $contacts)));
		// An explicit customer settles it.
		$merged = LegacyFields::merge(['document:5' => ['competence' => null, 'discountPercent' => null, 'treatment' => null,
			'customerContactId' => 304]], ['document:5' => $default(['customer_cnpj' => '99888777000166'])], $contacts);
		self::assertNull($issue($merged));
		self::assertSame(304, $merged['document:5']['customerContactId']);
		self::assertSame(['customerContactId' => 'override'], $merged['document:5']['sources']);
		// Entities without any usable field add no override.
		self::assertSame([], LegacyFields::merge([], ['document:6' => $default(['sector' => 'north'])], $contacts));
	}
}
