<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
// Installed-Nextcloud regression suite: run from apps/librefinance_coop_production
// with LibreFinance core installed next to it. Synthetic data only.
if (!defined('OC_CONSOLE')) {
	define('OC_CONSOLE', 1);
}
require_once dirname(__DIR__, 3) . '/lib/base.php';
require_once dirname(__DIR__, 2) . '/librefinance/tests/integration/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$app = 'librefinance_coop_production';
$space = $t->check('create synthetic cooperative workspace', $a, 'POST', '/spaces',
	['name' => 'Synthetic cooperative production', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$t->check('discover cooperative production module', $a, 'GET', $base . '/modules', null, 200,
	static fn (array $v): bool => count(array_filter($v['modules'] ?? [],
		static fn (array $m): bool => ($m['id'] ?? null) === $app)) === 1);

// Slice A: module settings and cooperative members (synthetic contacts and tax IDs).
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(4));
$checkDigits = static function (string $body): string {
	for ($round = 0; $round < 2; $round++) {
		$sum = 0;
		$length = strlen($body);
		for ($i = 0; $i < $length; $i++) {
			$weight = $length < 11 ? $length + 1 - $i : (($length - 1 - $i) % 8) + 2;
			// ASCII code − 48: digits keep their value, A-Z (alphanumeric CNPJ) are 17..42.
			$sum += (ord($body[$i]) - 48) * $weight;
		}
		$rest = $sum % 11;
		$body .= (string)($rest < 2 ? 0 : 11 - $rest);
	}
	return $body;
};
$seed = (string)random_int(10000000, 99999999);
$cpf = $checkDigits('9' . $seed);
$cnpj = $checkDigits($seed . '0001');
$wrongCpf = substr($cpf, 0, 10) . (string)(((int)$cpf[10] + 1) % 10);
// Alphanumeric CNPJ (IN RFB 2.229/2024), sent in lowercase with punctuation.
$alphaCnpj = $checkDigits('LF' . substr($seed, 0, 6) . '0001');
$alphaInput = strtolower(substr($alphaCnpj, 0, 2) . '.' . substr($alphaCnpj, 2, 3) . '.' . substr($alphaCnpj, 5, 3)
	. '/' . substr($alphaCnpj, 8, 4) . '-' . substr($alphaCnpj, 12));

$t->checkModule('settings default to the legacy policy', $a, $app, 'GET', $base . '/settings', null, 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === false && ($v['referencePercent'] ?? null) === '25'
		&& ($v['capMultiplier'] ?? null) === '2' && ($v['hoursPerDay'] ?? null) === 8
		&& ($v['frraDivisor'] ?? null) === 12 && ($v['allowancePercent'] ?? null) === '20');
$internal = $t->check('create synthetic internal customer', $a, 'POST', $base . '/contacts',
	['name' => 'Synthetic cooperative ' . $tag, 'kind' => 'customer'], 201);
$income = $t->check('create synthetic production income category', $a, 'POST', $base . '/categories',
	['code' => 'LFCPI' . strtoupper($tag), 'name' => 'Synthetic production ' . $tag, 'kind' => 'income', 'color' => '#336699'], 201);
$expense = $t->check('create synthetic expense category', $a, 'POST', $base . '/categories',
	['code' => 'LFCPE' . strtoupper($tag), 'name' => 'Synthetic expense ' . $tag, 'kind' => 'expense', 'color' => '#996633'], 201);
// Decimals are sent with leading/trailing zeros and stored canonical.
$settings = ['referencePercent' => '030.00', 'capMultiplier' => '2.50', 'hoursPerDay' => 6, 'frraDivisor' => 12,
	'allowancePercent' => '20.', 'internalContactIds' => [(int)$internal['id']],
	'productionCategoryIds' => [(int)$income['id']], 'paymentDay' => 10];
$t->checkModule('save settings', $a, $app, 'PUT', $base . '/settings', $settings, 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === true && ($v['referencePercent'] ?? null) === '30'
		&& ($v['allowancePercent'] ?? null) === '20'
		&& ($v['internalContactIds'] ?? null) === [(int)$internal['id']]
		&& ($v['productionCategoryIds'] ?? null) === [(int)$income['id']] && ($v['paymentDay'] ?? null) === 10);
$t->checkModule('settings persisted', $a, $app, 'GET', $base . '/settings', null, 200,
	static fn (array $v): bool => ($v['hoursPerDay'] ?? null) === 6 && ($v['capMultiplier'] ?? null) === '2.5');
$t->checkModule('invalid reference percent refused', $a, $app, 'PUT', $base . '/settings',
	array_replace($settings, ['referencePercent' => '100.5']), 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_reference_percent');
$t->checkModule('unknown internal contact refused', $a, $app, 'PUT', $base . '/settings',
	array_replace($settings, ['internalContactIds' => [99999999]]), 404);
$t->checkModule('unknown production category refused', $a, $app, 'PUT', $base . '/settings',
	array_replace($settings, ['productionCategoryIds' => [99999999]]), 404,
	static fn (array $v): bool => ($v['error'] ?? null) === 'category_not_found');
$t->checkModule('expense category cannot be a production category', $a, $app, 'PUT', $base . '/settings',
	array_replace($settings, ['productionCategoryIds' => [(int)$expense['id']]]), 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'category_kind_mismatch');

$person = $t->check('create synthetic member contact', $a, 'POST', $base . '/contacts',
	['name' => 'Synthetic member ' . $tag, 'kind' => 'vendor'], 201);
$company = $t->check('create synthetic member company contact', $a, 'POST', $base . '/contacts',
	['name' => 'Synthetic member company ' . $tag, 'kind' => 'vendor'], 201);
$alphaCompany = $t->check('create synthetic alphanumeric CNPJ contact', $a, 'POST', $base . '/contacts',
	['name' => 'Synthetic member alnum ' . $tag, 'kind' => 'vendor'], 201);
$terms = ['contactId' => (int)$person['id'], 'taxId' => $cpf, 'weight' => '01.250', 'contractedHours' => 160,
	'activeFrom' => '2026-01', 'dependents' => 1, 'capitalDeductionMinor' => 5000];
$t->checkModule('wrong CPF check digit refused', $a, $app, 'POST', $base . '/members',
	array_replace($terms, ['taxId' => $wrongCpf]), 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_tax_id');
$t->checkModule('zero weight refused', $a, $app, 'POST', $base . '/members',
	array_replace($terms, ['weight' => '0']), 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_weight');
$t->checkModule('first version cannot start after activeFrom', $a, $app, 'POST', $base . '/members',
	array_replace($terms, ['effectiveFrom' => '2026-02']), 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_effective_from');
$t->checkModule('unknown member contact refused', $a, $app, 'POST', $base . '/members',
	array_replace($terms, ['contactId' => 99999999]), 404);
$created = $t->checkModule('register member with first version', $a, $app, 'POST', $base . '/members', $terms, 201,
	static fn (array $v): bool => ($v['member']['taxId'] ?? null) === $cpf && ($v['member']['taxIdKind'] ?? null) === 'cpf'
		&& count($v['versions'] ?? []) === 1 && ($v['versions'][0]['effectiveFrom'] ?? null) === '2026-01'
		&& ($v['versions'][0]['weight'] ?? null) === '1.25' && ($v['versions'][0]['capitalDeductionMinor'] ?? null) === 5000);
$memberId = (int)($created['member']['id'] ?? 0);
$t->checkModule('same contact cannot be registered twice', $a, $app, 'POST', $base . '/members',
	array_replace($terms, ['taxId' => $cnpj]), 409);
$t->checkModule('same tax ID cannot be registered twice', $a, $app, 'POST', $base . '/members',
	array_replace($terms, ['contactId' => (int)$company['id']]), 409);
$cnpjMember = $t->checkModule('register CNPJ member', $a, $app, 'POST', $base . '/members',
	array_replace($terms, ['contactId' => (int)$company['id'], 'taxId' => $cnpj, 'activeFrom' => '2026-03']), 201,
	static fn (array $v): bool => ($v['member']['taxIdKind'] ?? null) === 'cnpj');
$t->checkModule('register alphanumeric CNPJ member', $a, $app, 'POST', $base . '/members',
	array_replace($terms, ['contactId' => (int)$alphaCompany['id'], 'taxId' => $alphaInput,
		'activeFrom' => '2026-03', 'effectiveFrom' => '2026-01']), 201,
	static fn (array $v): bool => ($v['member']['taxId'] ?? null) === $alphaCnpj
		&& ($v['member']['taxIdKind'] ?? null) === 'cnpj' && ($v['versions'][0]['effectiveFrom'] ?? null) === '2026-01');
$member = $base . '/members/' . $memberId;
$t->checkModule('new version from June', $a, $app, 'POST', $member . '/versions',
	['effectiveFrom' => '2026-06', 'weight' => '1.5', 'contractedHours' => 120, 'activeFrom' => '2026-01',
		'activeThrough' => '2026-10', 'dependents' => 2, 'capitalDeductionMinor' => 0], 201,
	static fn (array $v): bool => ($v['effectiveFrom'] ?? null) === '2026-06' && ($v['weight'] ?? null) === '1.5');
$t->checkModule('history is append-only', $a, $app, 'POST', $member . '/versions',
	['effectiveFrom' => '2026-04', 'weight' => '9', 'contractedHours' => 1, 'activeFrom' => '2026-01'], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'version_not_after_latest');
$t->checkModule('member keeps both versions', $a, $app, 'GET', $member, null, 200,
	static fn (array $v): bool => array_column($v['versions'] ?? [], 'effectiveFrom') === ['2026-01', '2026-06']);
$t->checkModule('May uses the first version', $a, $app, 'GET', $member . '/competences/2026-05', null, 200,
	static fn (array $v): bool => ($v['version']['weight'] ?? null) === '1.25' && ($v['active'] ?? null) === true);
$t->checkModule('June uses the new version', $a, $app, 'GET', $member . '/competences/2026-06', null, 200,
	static fn (array $v): bool => ($v['version']['weight'] ?? null) === '1.5' && ($v['version']['dependents'] ?? null) === 2);
$t->checkModule('after active-through the member is inactive', $a, $app, 'GET', $member . '/competences/2026-11', null, 200,
	static fn (array $v): bool => ($v['version']['weight'] ?? null) === '1.5' && ($v['active'] ?? null) === false);
$t->checkModule('no version before the first competence', $a, $app, 'GET', $member . '/competences/2025-12', null, 404,
	static fn (array $v): bool => ($v['error'] ?? null) === 'member_version_not_found');
$t->checkModule('invalid competence refused', $a, $app, 'GET', $member . '/competences/2026-13', null, 422);
$t->checkModule('list by competence', $a, $app, 'GET', $base . '/members?competence=2026-02', null, 200,
	static function (array $v) use ($memberId): bool {
		$byId = [];
		foreach ($v['members'] ?? [] as $entry) {
			$byId[$entry['member']['id']] = $entry;
		}
		return count($byId) === 3 && ($byId[$memberId]['version']['weight'] ?? null) === '1.25'
			&& ($byId[$memberId]['active'] ?? null) === true
			&& count(array_filter($byId, static fn (array $e): bool => $e['version'] === null)) === 1;
	});
// Without a competence: latest version, active only if its period covers the current month.
$currentCompetence = date('Y-m');
$t->checkModule('list without competence uses the current month', $a, $app, 'GET', $base . '/members', null, 200,
	static function (array $v) use ($memberId, $currentCompetence): bool {
		foreach ($v['members'] ?? [] as $entry) {
			if (($entry['member']['id'] ?? null) === $memberId) {
				return ($entry['version']['effectiveFrom'] ?? null) === '2026-06'
					&& ($entry['active'] ?? null) === ($currentCompetence >= '2026-01' && $currentCompetence <= '2026-10');
			}
		}
		return false;
	});
// Slice C: worked hours per member and customer (synthetic CSV; Kimai only as far as no network is needed).
$cnpjMemberId = (int)($cnpjMember['member']['id'] ?? 0);
$hours = $base . '/hours';
$customerA = $t->check('create synthetic customer A', $a, 'POST', $base . '/contacts',
	['name' => 'Synthetic customer A ' . $tag, 'kind' => 'customer'], 201);
$customerB = $t->check('create synthetic customer B', $a, 'POST', $base . '/contacts',
	['name' => 'Synthetic customer B ' . $tag, 'kind' => 'customer'], 201);
$cA = (int)$customerA['id'];
$cB = (int)$customerB['id'];
$ref = 'SYN-' . strtoupper($tag);
$hasError = static fn (array $v, int $row, string $code): bool => ($v['error'] ?? null) === 'invalid_import'
	&& count(array_filter($v['errors'] ?? [], static fn (array $e): bool => $e['row'] === $row && $e['code'] === $code)) === 1;
$t->checkModule('hours of an empty competence', $a, $app, 'GET', $hours . '/2026-05', null, 200,
	static fn (array $v): bool => ($v['totalSeconds'] ?? null) === 0 && ($v['batches'] ?? null) === []
		&& ($v['closed'] ?? null) === false);
$t->checkModule('invalid hours competence refused', $a, $app, 'GET', $hours . '/2026-13', null, 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_competence');
$t->checkModule('customer mapping to unknown contact refused', $a, $app, 'PUT', $base . '/customer-mappings',
	['source' => 'csv', 'externalId' => $ref, 'contactId' => 99999999], 404);
$t->checkModule('Kimai customer mapping needs a numeric ID', $a, $app, 'PUT', $base . '/customer-mappings',
	['source' => 'kimai', 'externalId' => 'abc', 'contactId' => $cA], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_external_id');
$t->checkModule('map CSV customer reference', $a, $app, 'PUT', $base . '/customer-mappings',
	['source' => 'csv', 'externalId' => $ref, 'contactId' => $cA, 'externalName' => 'Synthetic'], 200);
$mapping = $t->checkModule('remap CSV customer reference', $a, $app, 'PUT', $base . '/customer-mappings',
	['source' => 'csv', 'externalId' => $ref, 'contactId' => $cB], 200,
	static fn (array $v): bool => ($v['contactId'] ?? null) === $cB && ($v['externalName'] ?? null) === null);
$t->checkModule('map Kimai customer', $a, $app, 'PUT', $base . '/customer-mappings',
	['source' => 'kimai', 'externalId' => '41', 'contactId' => $cA], 200);
$t->checkModule('list CSV mappings', $a, $app, 'GET', $base . '/customer-mappings?source=csv', null, 200,
	static fn (array $v): bool => array_column($v['mappings'] ?? [], 'externalId') === [$ref]);

$csv = "member_id,customer_contact_id,date,seconds\n"
	. "$memberId,$cA,2026-05-04,3600\n$memberId,$cA,2026-05-05,1800\n$cnpjMemberId,$cA,2026-05-06,7200\n";
$t->checkModule('import CSV hours', $a, $app, 'POST', $hours . '/2026-05/csv', ['csv' => $csv], 201,
	static fn (array $v): bool => ($v['source'] ?? null) === 'csv' && ($v['rowCount'] ?? null) === 2
		&& ($v['entryCount'] ?? null) === 3 && ($v['totalSeconds'] ?? null) === 12600 && ($v['replacedRows'] ?? null) === 0);
$t->checkModule('hours summary per member and customer', $a, $app, 'GET', $hours . '/2026-05', null, 200,
	static fn (array $v): bool => ($v['totalSeconds'] ?? null) === 12600
		&& ($v['members'] ?? null) === [['memberId' => $memberId, 'seconds' => 5400], ['memberId' => $cnpjMemberId, 'seconds' => 7200]]
		&& ($v['customers'] ?? null) === [['contactId' => $cA, 'seconds' => 12600, 'contractedSeconds' => null, 'contractSource' => null]]
		&& count($v['batches'] ?? []) === 1 && ($v['batches'][0]['entryCount'] ?? null) === 3);
$formattedCpf = substr($cpf, 0, 3) . '.' . substr($cpf, 3, 3) . '.' . substr($cpf, 6, 3) . '-' . substr($cpf, 9);
$t->checkModule('re-import replaces the competence CSV rows', $a, $app, 'POST', $hours . '/2026-05/csv',
	['csv' => "member_tax_id;customer_ref;competence;duration\n$formattedCpf;$ref;2026-05;2:00\n"], 201,
	static fn (array $v): bool => ($v['replacedRows'] ?? null) === 2 && ($v['totalSeconds'] ?? null) === 7200);
$t->checkModule('summary after replace', $a, $app, 'GET', $hours . '/2026-05', null, 200,
	static fn (array $v): bool => ($v['totalSeconds'] ?? null) === 7200
		&& ($v['rows'] ?? null) !== null && count($v['rows']) === 1 && ($v['rows'][0]['memberId'] ?? null) === $memberId
		&& ($v['rows'][0]['contactId'] ?? null) === $cB && ($v['rows'][0]['source'] ?? null) === 'csv');
$t->checkModule('a file with any bad row is refused whole', $a, $app, 'POST', $hours . '/2026-05/csv',
	['csv' => "member_id,customer_ref,date,seconds\n$memberId,$ref,2026-05-01,60\n99999999,$ref,2026-05-01,60\n"
		. "$memberId,UNKNOWN-$tag,2026-05-01,60\n$memberId,$ref,2026-06-01,60\n$memberId,$ref,2026-05-01,0\n"], 422,
	static fn (array $v): bool => $hasError($v, 5, 'outside_competence') && $hasError($v, 6, 'invalid_seconds'));
$t->checkModule('parser errors reported per row', $a, $app, 'POST', $hours . '/2026-05/csv',
	['csv' => "member_id,customer_ref,date,seconds\n$memberId,$ref,2026-06-01,60\n$memberId,$ref,2026-05-01,0\n"], 422,
	static fn (array $v): bool => $hasError($v, 2, 'outside_competence') && $hasError($v, 3, 'invalid_seconds'));
$t->checkModule('unknown member and unmapped customer reported per row', $a, $app, 'POST', $hours . '/2026-05/csv',
	['csv' => "member_id,customer_ref,date,seconds\n$memberId,$ref,2026-05-01,60\n99999999,$ref,2026-05-01,60\n"
		. "$memberId,UNKNOWN-$tag,2026-05-01,60\n"], 422,
	static fn (array $v): bool => $hasError($v, 3, 'member_not_found') && $hasError($v, 4, 'customer_not_mapped')
		&& count($v['errors']) === 2);
$t->checkModule('member outside its membership refused', $a, $app, 'POST', $hours . '/2026-02/csv',
	['csv' => "member_id,customer_contact_id,date,seconds\n$cnpjMemberId,$cA,2026-02-03,60\n"], 422,
	static fn (array $v): bool => $hasError($v, 2, 'member_inactive'));
$t->checkModule('unknown customer contact refused', $a, $app, 'POST', $hours . '/2026-05/csv',
	['csv' => "member_id,customer_contact_id,date,seconds\n$memberId,99999999,2026-05-01,60\n"], 422,
	static fn (array $v): bool => $hasError($v, 2, 'contact_not_found'));
$t->checkModule('missing column refused', $a, $app, 'POST', $hours . '/2026-05/csv',
	['csv' => "member_id,date,seconds\n$memberId,2026-05-01,60\n"], 422,
	static fn (array $v): bool => $hasError($v, 1, 'missing_column'));
$t->checkModule('CSV is required', $a, $app, 'POST', $hours . '/2026-05/csv', ['competence' => '2026-05'], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'csv_required');
$t->checkModule('failed imports kept the stored rows', $a, $app, 'GET', $hours . '/2026-05', null, 200,
	static fn (array $v): bool => ($v['totalSeconds'] ?? null) === 7200 && count($v['batches'] ?? []) === 1);
$t->checkModule('contract with invalid seconds refused', $a, $app, 'PUT', $hours . '/2026-05/contracted',
	['contracts' => [['contactId' => $cB, 'seconds' => 0]]], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_contracted_seconds');
$t->checkModule('contract of unknown contact refused', $a, $app, 'PUT', $hours . '/2026-05/contracted',
	['contracts' => [['contactId' => 99999999, 'seconds' => 3600]]], 404);
$t->checkModule('save contracted hours', $a, $app, 'PUT', $hours . '/2026-05/contracted',
	['contracts' => [['contactId' => $cB, 'seconds' => 36000], ['contactId' => $cA, 'seconds' => 3600]]], 200,
	static fn (array $v): bool => ($v['customers'] ?? null) === [
		['contactId' => min($cA, $cB), 'seconds' => $cA < $cB ? 0 : 7200, 'contractedSeconds' => $cA < $cB ? 3600 : 36000, 'contractSource' => 'manual'],
		['contactId' => max($cA, $cB), 'seconds' => $cA < $cB ? 7200 : 0, 'contractedSeconds' => $cA < $cB ? 36000 : 3600, 'contractSource' => 'manual'],
	]);
$t->checkModule('empty contract list removes the manual contracts', $a, $app, 'PUT', $hours . '/2026-05/contracted',
	['contracts' => []], 200,
	static fn (array $v): bool => array_column($v['customers'] ?? [], 'contractedSeconds') === [null]
		&& array_column($v['customers'] ?? [], 'contractSource') === [null]);

$t->checkModule('Kimai not configured', $a, $app, 'GET', $base . '/kimai', null, 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === false && ($v['tokenSet'] ?? null) === false);
$t->checkModule('Kimai import without configuration refused', $a, $app, 'POST', $hours . '/2026-05/kimai', [], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'kimai_not_configured');
$t->checkModule('Kimai over plain HTTP refused', $a, $app, 'PUT', $base . '/kimai',
	['baseUrl' => 'http://kimai.example.invalid', 'token' => 'x'], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_base_url');
$t->checkModule('Kimai unknown user field refused', $a, $app, 'PUT', $base . '/kimai',
	['baseUrl' => 'https://kimai.example.invalid', 'userField' => 'email'], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_user_field');
$kimaiToken = 'synthetic-' . bin2hex(random_bytes(12));
$t->checkModule('save Kimai connection', $a, $app, 'PUT', $base . '/kimai',
	['baseUrl' => 'https://kimai.example.invalid/api/', 'userField' => 'username', 'token' => $kimaiToken], 200,
	static fn (array $v): bool => ($v['tokenSet'] ?? null) === true && ($v['baseUrl'] ?? null) === 'https://kimai.example.invalid'
		&& ($v['userField'] ?? null) === 'username' && !str_contains(json_encode($v), $kimaiToken));
$t->checkModule('Kimai token is never returned', $a, $app, 'GET', $base . '/kimai', null, 200,
	static fn (array $v): bool => ($v['tokenSet'] ?? null) === true && !array_key_exists('token', $v)
		&& !str_contains(json_encode($v), $kimaiToken));
$t->checkModule('saving without token keeps it', $a, $app, 'PUT', $base . '/kimai',
	['baseUrl' => 'https://kimai.example.invalid', 'userField' => 'id'], 200,
	static fn (array $v): bool => ($v['tokenSet'] ?? null) === true && ($v['userField'] ?? null) === 'id');
// The stored token is never sent to another address: a new base URL needs a token in the same request.
$t->checkModule('changing the Kimai address without a token refused', $a, $app, 'PUT', $base . '/kimai',
	['baseUrl' => 'https://other-kimai.example.invalid', 'userField' => 'username'], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'kimai_token_required');
$t->checkModule('refused address change kept the connection', $a, $app, 'GET', $base . '/kimai', null, 200,
	static fn (array $v): bool => ($v['baseUrl'] ?? null) === 'https://kimai.example.invalid'
		&& ($v['userField'] ?? null) === 'id' && ($v['tokenSet'] ?? null) === true);
$otherToken = 'synthetic-' . bin2hex(random_bytes(12));
$t->checkModule('changing the Kimai address with a new token', $a, $app, 'PUT', $base . '/kimai',
	['baseUrl' => 'https://other-kimai.example.invalid', 'userField' => 'id', 'token' => $otherToken], 200,
	static fn (array $v): bool => ($v['baseUrl'] ?? null) === 'https://other-kimai.example.invalid'
		&& ($v['tokenSet'] ?? null) === true && !str_contains(json_encode($v), $otherToken));
$t->checkModule('back to the first Kimai address with its token', $a, $app, 'PUT', $base . '/kimai',
	['baseUrl' => 'https://kimai.example.invalid', 'userField' => 'id', 'token' => $kimaiToken], 200,
	static fn (array $v): bool => ($v['baseUrl'] ?? null) === 'https://kimai.example.invalid' && ($v['tokenSet'] ?? null) === true);
$t->checkModule('link member to Kimai user', $a, $app, 'PUT', $member . '/kimai', ['kimaiUser' => '17'], 200,
	static fn (array $v): bool => ($v['kimaiUser'] ?? null) === '17');
$t->checkModule('Kimai user linked once', $a, $app, 'PUT', $base . '/members/' . $cnpjMemberId . '/kimai',
	['kimaiUser' => '17'], 409, static fn (array $v): bool => ($v['error'] ?? null) === 'kimai_user_conflict');
$t->checkModule('link of unknown member refused', $a, $app, 'PUT', $base . '/members/99999999/kimai',
	['kimaiUser' => '18'], 404);
$t->checkModule('list Kimai links', $a, $app, 'GET', $base . '/kimai/links', null, 200,
	static fn (array $v): bool => array_column($v['links'] ?? [], 'kimaiUser', 'memberId') === [$memberId => '17']);
$t->checkModule('unreachable Kimai is a gateway error', $a, $app, 'POST', $hours . '/2026-05/kimai', [], 502,
	static fn (array $v): bool => in_array($v['error'] ?? null, ['kimai_request_failed', 'kimai_unauthorized'], true)
		&& !str_contains(json_encode($v), $kimaiToken));
$t->checkModule('remove Kimai token', $a, $app, 'PUT', $base . '/kimai',
	['baseUrl' => 'https://kimai.example.invalid', 'token' => ''], 200,
	static fn (array $v): bool => ($v['tokenSet'] ?? null) === false && ($v['configured'] ?? null) === true);
$t->checkModule('Kimai import without token refused', $a, $app, 'POST', $hours . '/2026-05/kimai', [], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'kimai_not_configured');
$t->checkModule('remove customer mapping', $a, $app, 'DELETE', $base . '/customer-mappings/' . (int)($mapping['id'] ?? 0), null, 200);
$t->checkModule('removed mapping is gone', $a, $app, 'DELETE', $base . '/customer-mappings/' . (int)($mapping['id'] ?? 0), null, 404,
	static fn (array $v): bool => ($v['error'] ?? null) === 'mapping_not_found');
$t->checkModule('hours of unknown workspace', $a, $app, 'GET', '/spaces/99999999/hours/2026-05', null, 404);

$t->checkModule('unknown member', $a, $app, 'GET', $base . '/members/99999999', null, 404);
$t->checkModule('unknown workspace', $a, $app, 'GET', '/spaces/99999999/members', null, 404);
$t->checkModule('non-member user cannot see hours', $b, $app, 'GET', $hours . '/2026-05', null, 404);
$t->checkModule('non-member user cannot see the workspace', $b, $app, 'GET', $base . '/settings', null, 404);
$t->check('grant B viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer cannot read members', $b, $app, 'GET', $base . '/members', null, 403);
$t->checkModule('viewer cannot read hours', $b, $app, 'GET', $hours . '/2026-05', null, 403);
$t->checkModule('viewer cannot import hours', $b, $app, 'POST', $hours . '/2026-05/csv', ['csv' => $csv], 403);
$t->checkModule('viewer cannot read the Kimai connection', $b, $app, 'GET', $base . '/kimai', null, 403);
$t->checkModule('viewer cannot read settings', $b, $app, 'GET', $base . '/settings', null, 403);
$t->checkModule('viewer cannot change settings', $b, $app, 'PUT', $base . '/settings', $settings, 403);
$t->checkModule('viewer cannot add versions', $b, $app, 'POST', $member . '/versions',
	['effectiveFrom' => '2026-12', 'weight' => '1', 'contractedHours' => 1, 'activeFrom' => '2026-01'], 403);
$t->check('grant B operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->checkModule('operator cannot read member pay terms', $b, $app, 'GET', $member, null, 403);
$t->checkModule('operator cannot import hours', $b, $app, 'POST', $hours . '/2026-05/csv', ['csv' => $csv], 403);
$t->checkModule('operator cannot map customers', $b, $app, 'PUT', $base . '/customer-mappings',
	['source' => 'csv', 'externalId' => 'X', 'contactId' => $cA], 403);
$t->check('grant B manager', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$t->checkModule('manager can read members', $b, $app, 'GET', $member . '/competences/2026-06', null, 200);
$t->check('disable cooperative production', $a, 'PUT', $base . '/modules/' . $app, ['enabled' => false], 200);
$t->checkModule('disabled module denies access', $a, $app, 'GET', $base . '/members', null, 403);
$t->checkModule('disabled module denies hours import', $a, $app, 'POST', $hours . '/2026-05/csv', ['csv' => $csv], 403);
$t->check('reactivate cooperative production', $a, 'PUT', $base . '/modules/' . $app, ['enabled' => true], 200);
$t->finish();
