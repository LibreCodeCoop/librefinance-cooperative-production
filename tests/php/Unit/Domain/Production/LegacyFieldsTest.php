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
		// The select's option keys are read as their labels.
		self::assertNull($treatment(['production_treatment' => 'automatico']));
		self::assertSame('include_pending', $treatment(['production_treatment' => 'incluir_pendente']));
		self::assertSame('ignore', $treatment(['production_treatment' => ' Ignorar ']));
		self::assertNull($treatment(['archive' => true, 'production_treatment' => 'automatico']));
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
		// The references name the entity and the field, never the tax id.
		$unknown = $issue(LegacyFields::merge([], ['document:5' => $default(['customer_cnpj' => '99.888.777/0001-66'])], $contacts));
		self::assertSame(['code' => 'customer_cnpj_unknown', 'reference' => 'bill:5|customer_cnpj'], $unknown);
		$ambiguous = $issue(LegacyFields::merge([], ['document:5' => $default(['customer_cnpj' => '111.444.777-35'])], $contacts));
		self::assertSame(['code' => 'customer_cnpj_ambiguous', 'reference' => 'bill:5|customer_cnpj'], $ambiguous);
		$sector = $issue(LegacyFields::merge([], ['document:5' => $default(['customer_cnpj' => '11222333000181',
			'sector' => 'north'])], $contacts));
		self::assertSame(['code' => 'customer_sector_unresolved', 'reference' => 'bill:5|sector'], $sector);
		foreach ([[$unknown, '99888777000166'], [$ambiguous, '11144477735'], [$sector, '11222333000181']] as [$found, $taxId]) {
			self::assertDoesNotMatchRegularExpression('/[0-9]{3}/', substr($found['reference'], strlen('bill:5')));
			self::assertStringNotContainsString(substr($taxId, 0, 8), $found['reference']);
			self::assertStringNotContainsString('north', $found['reference']);
		}
		// An explicit customer settles it.
		$merged = LegacyFields::merge(['document:5' => ['competence' => null, 'discountPercent' => null, 'treatment' => null,
			'customerContactId' => 304]], ['document:5' => $default(['customer_cnpj' => '99888777000166'])], $contacts);
		self::assertNull($issue($merged));
		self::assertSame(304, $merged['document:5']['customerContactId']);
		self::assertSame(['customerContactId' => 'override'], $merged['document:5']['sources']);
		// Entities without any usable field add no override.
		self::assertSame([], LegacyFields::merge([], ['document:6' => $default(['sector' => 'north'])], $contacts));
	}

	public function testSectorCustomersResolveThroughTheSectorContacts(): void {
		$default = static fn (string $entity, array $values): array => ['entity' => $entity] + LegacyFields::defaults($entity, $values);
		$contacts = ['11222333000181' => [301]];
		$sectors = ['11222333000181' => ['north' => 305, 'saúde pública' => 306]];
		// Sector compared trimmed and case-insensitive; source sector_mapping; never the tax id's own contact.
		$merged = LegacyFields::merge([], ['document:5' => $default('bill:5', ['customer_cnpj' => '11.222.333/0001-81',
			'sector' => '  North '])], $contacts, [], $sectors);
		self::assertSame(305, $merged['document:5']['customerContactId']);
		self::assertSame(['customerContactId' => 'sector_mapping'], $merged['document:5']['sources']);
		self::assertArrayNotHasKey('customerIssue', $merged['document:5']);
		self::assertSame([['entity' => 'document:5', 'field' => 'customerContactId', 'source' => 'sector_mapping', 'value' => 305]],
			LegacyFields::adjustments(['document:5'], $merged));
		$merged = LegacyFields::merge([], ['document:5' => $default('bill:5', ['customer_cnpj' => '11222333000181',
			'sector' => 'SAÚDE PÚBLICA'])], $contacts, [], $sectors);
		self::assertSame(306, $merged['document:5']['customerContactId']);
		// An unmapped sector, or a mapped sector of another tax id, still blocks.
		foreach ([['11222333000181', 'south'], ['99888777000166', 'north']] as [$taxId, $sector]) {
			$merged = LegacyFields::merge([], ['document:5' => $default('bill:5', ['customer_cnpj' => $taxId,
				'sector' => $sector])], $contacts + ['99888777000166' => [307]], [], $sectors);
			self::assertNull($merged['document:5']['customerContactId'], $sector);
			self::assertSame(['code' => 'customer_sector_unresolved', 'reference' => 'bill:5|sector'],
				$merged['document:5']['customerIssue']);
		}
		// An explicit customer still wins over the mapping.
		$merged = LegacyFields::merge(['document:5' => ['competence' => null, 'discountPercent' => null, 'treatment' => null,
			'customerContactId' => 304]], ['document:5' => $default('bill:5', ['customer_cnpj' => '11222333000181',
			'sector' => 'north'])], $contacts, [], $sectors);
		self::assertSame(304, $merged['document:5']['customerContactId']);
		self::assertSame(['customerContactId' => 'override'], $merged['document:5']['sources']);
		// A payment inherits the document's mapped customer (document_sector_mapping); its journal's own
		// unmapped sector customer decides first and blocks.
		$document = $default('invoice:1', ['customer_cnpj' => '11222333000181', 'sector' => 'north']);
		$merged = LegacyFields::merge([], [], $contacts, ['event:alloc:9' => $document], $sectors);
		self::assertSame(305, $merged['event:alloc:9']['customerContactId']);
		self::assertSame(['customerContactId' => 'document_sector_mapping'], $merged['event:alloc:9']['sources']);
		$merged = LegacyFields::merge([], ['event:alloc:9' => $default('journal:9', ['customer_cnpj' => '11222333000181',
			'sector' => 'east'])], $contacts, ['event:alloc:9' => $document], $sectors);
		self::assertNull($merged['event:alloc:9']['customerContactId']);
		self::assertSame(['code' => 'customer_sector_unresolved', 'reference' => 'journal:9|sector'],
			$merged['event:alloc:9']['customerIssue']);
	}

	public function testSectorContactsUsedAreTheOnesTheEntriesName(): void {
		$default = static fn (array $values): array => LegacyFields::defaults('bill:5', $values);
		$sectors = ['11222333000181' => ['north' => 305, 'south' => 306], '99888777000166' => ['north' => 307]];
		self::assertSame(['11222333000181|north' => 305, '99888777000166|north' => 307], LegacyFields::sectorContactsUsed([
			$default(['customer_cnpj' => '99888777000166', 'sector' => 'North']),
			$default(['customer_cnpj' => '11222333000181', 'sector' => ' north']),
			$default(['customer_cnpj' => '11222333000181', 'sector' => 'west']),
			$default(['customer_cnpj' => '11222333000181']),
			$default(['sector' => 'south']),
		], $sectors));
		self::assertSame([], LegacyFields::sectorContactsUsed([$default(['customer_cnpj' => '11222333000181'])], $sectors));
		self::assertSame('saúde', LegacyFields::sector(' SAÚDE '));
		self::assertNull(LegacyFields::sector('   '));
		self::assertNull(LegacyFields::sector(str_repeat('a', 121)));
		self::assertSame(str_repeat('a', 120), LegacyFields::sector(str_repeat('A', 120)));
		self::assertNull(LegacyFields::sector("north\tside"));
	}

	public function testPaymentsInheritTheirDocumentBelowTheJournalAndTheExplicitOverride(): void {
		$layer = static fn (string $entity, array $values): array => ['entity' => $entity] + LegacyFields::defaults($entity, $values);
		$document = $layer('invoice:1', ['transaction_of_month' => '2026-03', 'discount_percentage' => '10',
			'production_treatment' => 'incluir_pendente', 'customer_cnpj' => '11222333000181']);
		$journal = $layer('journal:9', ['transaction_of_month' => '2026-02']);
		$contacts = ['11222333000181' => [301]];
		// The payment of the document alone takes every document field.
		$merged = LegacyFields::merge([], [], $contacts, ['event:alloc:9' => $document]);
		self::assertSame(['competence' => '2026-03', 'discountPercent' => '10', 'treatment' => 'include_pending',
			'customerContactId' => 301], array_intersect_key($merged['event:alloc:9'], array_flip(LegacyFields::FIELDS)));
		self::assertSame(array_fill_keys(LegacyFields::FIELDS, 'document_custom_field'), $merged['event:alloc:9']['sources']);
		// The journal's own field wins over the document's, the explicit override over both.
		$merged = LegacyFields::merge([], ['event:alloc:9' => $journal], $contacts, ['event:alloc:9' => $document]);
		self::assertSame('2026-02', $merged['event:alloc:9']['competence']);
		self::assertSame('custom_field', $merged['event:alloc:9']['sources']['competence']);
		self::assertSame('document_custom_field', $merged['event:alloc:9']['sources']['discountPercent']);
		$explicit = ['event:alloc:9' => ['competence' => '2026-04', 'discountPercent' => null, 'treatment' => null,
			'customerContactId' => null]];
		$merged = LegacyFields::merge($explicit, ['event:alloc:9' => $journal], $contacts, ['event:alloc:9' => $document]);
		self::assertSame('2026-04', $merged['event:alloc:9']['competence']);
		self::assertSame(['competence' => 'override', 'discountPercent' => 'document_custom_field',
			'treatment' => 'document_custom_field', 'customerContactId' => 'document_custom_field'],
			$merged['event:alloc:9']['sources']);
		self::assertSame([
			['entity' => 'event:alloc:9', 'field' => 'competence', 'source' => 'override', 'value' => '2026-04'],
			['entity' => 'event:alloc:9', 'field' => 'discountPercent', 'source' => 'document_custom_field', 'value' => '10'],
			['entity' => 'event:alloc:9', 'field' => 'treatment', 'source' => 'document_custom_field', 'value' => 'include_pending'],
			['entity' => 'event:alloc:9', 'field' => 'customerContactId', 'source' => 'document_custom_field', 'value' => 301],
		], LegacyFields::adjustments(['event:alloc:9'], $merged));
		// The first layer naming a customer decides it: an unknown journal customer never falls back to the document's.
		$merged = LegacyFields::merge([], ['event:alloc:9' => $layer('journal:9', ['customer_cnpj' => '99888777000166'])],
			$contacts, ['event:alloc:9' => $document]);
		self::assertNull($merged['event:alloc:9']['customerContactId']);
		self::assertSame(['code' => 'customer_cnpj_unknown', 'reference' => 'journal:9|customer_cnpj'],
			$merged['event:alloc:9']['customerIssue']);
		// Issues of both layers are kept once each.
		$bad = $layer('invoice:1', ['transaction_of_month' => '2026-13']);
		$merged = LegacyFields::merge([], ['event:alloc:9' => $layer('journal:9', ['transaction_of_month' => 'x'])], $contacts,
			['event:alloc:9' => $bad]);
		self::assertSame([
			['code' => 'invalid_custom_field_value', 'reference' => 'journal:9|transaction_of_month'],
			['code' => 'invalid_custom_field_value', 'reference' => 'invoice:1|transaction_of_month'],
		], $merged['event:alloc:9']['issues']);
	}

	public function testCustomFieldIgnoreSurvivesAnExplicitDistinct(): void {
		$distinct = ['competence' => null, 'discountPercent' => null, 'treatment' => 'distinct', 'customerContactId' => null];
		foreach ([['production_treatment' => 'Ignorar na produção'], ['production_treatment' => 'ignorar'], ['archive' => true]] as $values) {
			$merged = LegacyFields::merge(['document:2' => $distinct],
				['document:2' => ['entity' => 'invoice:2'] + LegacyFields::defaults('invoice:2', $values)], []);
			self::assertSame('ignore', $merged['document:2']['treatment'], var_export($values, true));
			self::assertSame('custom_field', $merged['document:2']['sources']['treatment']);
		}
		// Another explicit treatment still wins over the custom field.
		$merged = LegacyFields::merge(['document:2' => ['treatment' => 'include_pending'] + $distinct],
			['document:2' => ['entity' => 'invoice:2'] + LegacyFields::defaults('invoice:2', ['archive' => true])], []);
		self::assertSame('include_pending', $merged['document:2']['treatment']);
		// An explicit distinct without a custom field ignore stays.
		$merged = LegacyFields::merge(['document:2' => $distinct],
			['document:2' => ['entity' => 'invoice:2'] + LegacyFields::defaults('invoice:2', ['production_treatment' => 'automatico',
				'transaction_of_month' => '2026-03'])], []);
		self::assertSame('distinct', $merged['document:2']['treatment']);
		self::assertSame('override', $merged['document:2']['sources']['treatment']);
	}

	public function testCustomFieldCompetenceOutOfTheReadWindow(): void {
		$layer = static fn (string $entity, string $month): array => ['entity' => $entity]
			+ LegacyFields::defaults($entity, ['transaction_of_month' => $month]);
		$merged = LegacyFields::merge(
			['document:3' => ['competence' => '2026-09', 'discountPercent' => null, 'treatment' => null, 'customerContactId' => null]],
			['document:1' => $layer('invoice:1', '2026-07'), 'document:2' => $layer('invoice:2', '2026-08'),
				'document:3' => $layer('invoice:3', '2026-12'), 'event:journal:4' => $layer('journal:4', '2025-12')],
			[], ['event:alloc:5' => $layer('invoice:2', '2026-08')]);
		// Own months: three months apart is still read, four is not; an explicit competence is the person's choice.
		self::assertSame([
			['code' => 'competence_out_of_window', 'reference' => 'document:2'],
			['code' => 'competence_out_of_window', 'reference' => 'event:alloc:5'],
			['code' => 'competence_out_of_window', 'reference' => 'event:journal:4'],
		], LegacyFields::outOfWindow($merged, ['event:journal:4' => '2026-04', 'document:1' => '2026-04',
			'document:2' => '2026-04', 'document:3' => '2026-04', 'event:alloc:5' => '2026-04', 'event:alloc:6' => '2026-04'], 3));
	}
}
