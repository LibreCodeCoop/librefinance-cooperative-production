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

// The LibreCode app (revenue_distribution, overrides, sector contacts) and the Kimai connector app are
// optional: with them the suite covers the module with their providers, without them only what the
// module does alone (a revenue workspace then blocks its runs).
$lc = 'librefinance_coop_librecode';
$apps = \OCP\Server::get(\OCP\App\IAppManager::class);
$withLibreCode = $apps->isEnabledForAnyone($lc);
$withKimai = $apps->isEnabledForAnyone('librefinance_kimai');
$t->checkModule('capabilities list the models and hours sources of the installed apps', $a, $app, 'GET', $base . '/capabilities', null, 200,
	static fn (array $v): bool => ($v['models'] ?? null) === ($withLibreCode ? ['revenue_distribution', 'valued_entries'] : ['valued_entries'])
		&& ($v['hoursSources'] ?? null) === ($withKimai ? ['csv', 'kimai'] : ['csv'])
		&& (($v['settings'] ?? null) === []) === (!$withLibreCode && !$withKimai));
$t->checkModule('capabilities of unknown workspace', $a, $app, 'GET', '/spaces/99999999/capabilities', null, 404);
$t->checkModule('settings default to the legacy policy', $a, $app, 'GET', $base . '/settings', null, 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === false && ($v['referencePercent'] ?? null) === '25'
		&& ($v['capMultiplier'] ?? null) === '2' && ($v['hoursPerDay'] ?? null) === 8
		&& ($v['frraDivisor'] ?? null) === 12 && ($v['allowancePercent'] ?? null) === '20');
$internal = $t->check('create synthetic internal customer', $a, 'POST', $base . '/contacts',
	['name' => 'Synthetic cooperative ' . $tag, 'kind' => 'customer'], 201);
$chart = [];
foreach ($t->check('read synthetic chart of accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'] ?? [] as $acc) {
	$chart[(string)$acc['code']] = (int)$acc['id'];
}
$income = $t->check('create synthetic production income category', $a, 'POST', $base . '/categories',
	['code' => 'LFCPI' . strtoupper($tag), 'name' => 'Synthetic production ' . $tag, 'kind' => 'income', 'color' => '#336699', 'accountId' => $chart['4000']], 201);
$expense = $t->check('create synthetic expense category', $a, 'POST', $base . '/categories',
	['code' => 'LFCPE' . strtoupper($tag), 'name' => 'Synthetic expense ' . $tag, 'kind' => 'expense', 'color' => '#996633', 'accountId' => $chart['5000']], 201);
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
// Optional link of a member to a Nextcloud account (synthetic test accounts).
$t->checkModule('a member starts without a Nextcloud account', $a, $app, 'GET', $member, null, 200,
	static fn (array $v): bool => array_key_exists('userId', $v['member'] ?? []) && $v['member']['userId'] === null);
$t->checkModule('an unknown Nextcloud account is refused', $a, $app, 'PUT', $member . '/user',
	['userId' => 'lf-synthetic-nobody-' . $tag], 404, static fn (array $v): bool => ($v['error'] ?? null) === 'user_not_found');
$t->checkModule('link the member to a Nextcloud account', $a, $app, 'PUT', $member . '/user', ['userId' => $b], 200,
	static fn (array $v): bool => ($v['member']['userId'] ?? null) === $b && count($v['versions'] ?? []) === 1);
$t->checkModule('an account links at most one member of the workspace', $a, $app, 'PUT',
	$base . '/members/' . (int)($cnpjMember['member']['id'] ?? 0) . '/user', ['userId' => $b], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'member_user_conflict');
$t->checkModule('the list shows the account link', $a, $app, 'GET', $base . '/members', null, 200,
	static fn (array $v): bool => in_array($b, array_map(static fn (array $e): ?string => $e['member']['userId'] ?? null,
		$v['members'] ?? []), true));
$t->checkModule('unlink the member', $a, $app, 'PUT', $member . '/user', ['userId' => null], 200,
	static fn (array $v): bool => array_key_exists('userId', $v['member'] ?? []) && $v['member']['userId'] === null);
$t->checkModule('the account can then link another member', $a, $app, 'PUT',
	$base . '/members/' . (int)($cnpjMember['member']['id'] ?? 0) . '/user', ['userId' => $b], 200,
	static fn (array $v): bool => ($v['member']['userId'] ?? null) === $b);
$t->checkModule('and be unlinked again', $a, $app, 'PUT',
	$base . '/members/' . (int)($cnpjMember['member']['id'] ?? 0) . '/user', ['userId' => ''], 200,
	static fn (array $v): bool => array_key_exists('userId', $v['member'] ?? []) && $v['member']['userId'] === null);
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
$t->checkModule('Kimai customers are mapped in the Kimai connector app', $a, $app, 'PUT', $base . '/customer-mappings',
	['source' => 'kimai', 'externalId' => '41', 'contactId' => $cA], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'kimai_managed_by_connector');
$t->checkModule('map CSV customer reference', $a, $app, 'PUT', $base . '/customer-mappings',
	['source' => 'csv', 'externalId' => $ref, 'contactId' => $cA, 'externalName' => 'Synthetic'], 200);
$mapping = $t->checkModule('remap CSV customer reference', $a, $app, 'PUT', $base . '/customer-mappings',
	['source' => 'csv', 'externalId' => $ref, 'contactId' => $cB], 200,
	static fn (array $v): bool => ($v['contactId'] ?? null) === $cB && ($v['externalName'] ?? null) === null);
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
$t->checkModule('contract above the per-customer bound refused', $a, $app, 'PUT', $hours . '/2026-05/contracted',
	['contracts' => [['contactId' => $cB, 'seconds' => 100000 * 3600 + 1]]], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_contracted_seconds');
$t->checkModule('contract above one member month accepted', $a, $app, 'PUT', $hours . '/2026-05/contracted',
	['contracts' => [['contactId' => $cB, 'seconds' => 805 * 3600]]], 200,
	static fn (array $v): bool => in_array(805 * 3600, array_column($v['customers'] ?? [], 'contractedSeconds'), true));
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

if (!$withKimai) {
	$t->checkModule('Kimai import without the Kimai connector app', $a, $app, 'POST', $hours . '/2026-05/kimai', [], 422,
		static fn (array $v): bool => ($v['error'] ?? null) === 'hours_source_unavailable');
}
$t->checkModule('remove customer mapping', $a, $app, 'DELETE', $base . '/customer-mappings/' . (int)($mapping['id'] ?? 0), null, 200);
$t->checkModule('removed mapping is gone', $a, $app, 'DELETE', $base . '/customer-mappings/' . (int)($mapping['id'] ?? 0), null, 404,
	static fn (array $v): bool => ($v['error'] ?? null) === 'mapping_not_found');
$t->checkModule('hours of unknown workspace', $a, $app, 'GET', '/spaces/99999999/hours/2026-05', null, 404);

$t->checkModule('unknown member', $a, $app, 'GET', $base . '/members/99999999', null, 404);
$t->checkModule('unknown workspace', $a, $app, 'GET', '/spaces/99999999/members', null, 404);
$t->checkModule('non-member user cannot see hours', $b, $app, 'GET', $hours . '/2026-05', null, 404);
$t->checkModule('non-member user cannot see the workspace', $b, $app, 'GET', $base . '/settings', null, 404);
$t->checkModule('non-member user cannot see the capabilities', $b, $app, 'GET', $base . '/capabilities', null, 404);
$t->check('grant B viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer cannot read members', $b, $app, 'GET', $base . '/members', null, 403);
$t->checkModule('viewer cannot read hours', $b, $app, 'GET', $hours . '/2026-05', null, 403);
$t->checkModule('viewer cannot import hours', $b, $app, 'POST', $hours . '/2026-05/csv', ['csv' => $csv], 403);
$t->checkModule('viewer cannot read settings', $b, $app, 'GET', $base . '/settings', null, 403);
$t->checkModule('viewer cannot read the capabilities', $b, $app, 'GET', $base . '/capabilities', null, 403);
$t->checkModule('viewer cannot change settings', $b, $app, 'PUT', $base . '/settings', $settings, 403);
$t->checkModule('viewer cannot add versions', $b, $app, 'POST', $member . '/versions',
	['effectiveFrom' => '2026-12', 'weight' => '1', 'contractedHours' => 1, 'activeFrom' => '2026-01'], 403);
$t->check('grant B operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->checkModule('operator cannot read member pay terms', $b, $app, 'GET', $member, null, 403);
$t->checkModule('operator cannot import hours', $b, $app, 'POST', $hours . '/2026-05/csv', ['csv' => $csv], 403);
$t->checkModule('operator cannot read the capabilities', $b, $app, 'GET', $base . '/capabilities', null, 403);
$t->checkModule('operator cannot map customers', $b, $app, 'PUT', $base . '/customer-mappings',
	['source' => 'csv', 'externalId' => 'X', 'contactId' => $cA], 403);
$t->check('grant B manager', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$t->checkModule('manager can read members', $b, $app, 'GET', $member . '/competences/2026-06', null, 200);
$t->checkModule('manager can read the capabilities', $b, $app, 'GET', $base . '/capabilities', null, 200);
$t->check('disable cooperative production', $a, 'PUT', $base . '/modules/' . $app, ['enabled' => false], 200);
$t->checkModule('disabled module denies access', $a, $app, 'GET', $base . '/members', null, 403);
$t->checkModule('disabled module denies the capabilities', $a, $app, 'GET', $base . '/capabilities', null, 403);
$t->checkModule('disabled module denies hours import', $a, $app, 'POST', $hours . '/2026-05/csv', ['csv' => $csv], 403);
$t->check('reactivate cooperative production', $a, 'PUT', $base . '/modules/' . $app, ['enabled' => true], 200);

// Slice 5: production runs from LibreFinance data, calculation memory and historical closings (synthetic).
$intExp = $t->check('create synthetic internal expense category', $a, 'POST', $base . '/categories',
	['code' => 'LFCPD' . strtoupper($tag), 'name' => 'Synthetic internal expenses ' . $tag, 'kind' => 'expense', 'color' => '#663399', 'accountId' => $chart['5000']], 201);
$custCost = $t->check('create synthetic customer cost category', $a, 'POST', $base . '/categories',
	['code' => 'LFCPC' . strtoupper($tag), 'name' => 'Synthetic customer costs ' . $tag, 'kind' => 'expense', 'color' => '#339966', 'accountId' => $chart['5000']], 201);
$capital = $t->check('create synthetic capital category', $a, 'POST', $base . '/categories',
	['code' => 'LFCPK' . strtoupper($tag), 'name' => 'Synthetic capital ' . $tag, 'kind' => 'income', 'color' => '#999933', 'accountId' => $chart['4000']], 201);
$roles = ['customerCostCategoryIds' => [(int)$custCost['id']], 'internalExpenseCategoryIds' => [(int)$intExp['id']],
	'surplusCategoryIds' => [], 'capitalCategoryIds' => [(int)$capital['id']]];
$t->checkModule('save settings with category roles', $a, $app, 'PUT', $base . '/settings', $settings + $roles, 200,
	static fn (array $v): bool => ($v['customerCostCategoryIds'] ?? null) === [(int)$custCost['id']]
		&& ($v['internalExpenseCategoryIds'] ?? null) === [(int)$intExp['id']]
		&& ($v['capitalCategoryIds'] ?? null) === [(int)$capital['id']] && ($v['surplusCategoryIds'] ?? null) === []);
$t->checkModule('income category cannot be an internal expense role', $a, $app, 'PUT', $base . '/settings',
	$settings + array_replace($roles, ['internalExpenseCategoryIds' => [(int)$income['id']]]), 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'category_kind_mismatch');
$t->checkModule('unknown role category refused', $a, $app, 'PUT', $base . '/settings',
	$settings + array_replace($roles, ['capitalCategoryIds' => [99999999]]), 404);
$t->checkModule('roles kept after refused saves', $a, $app, 'GET', $base . '/settings', null, 200,
	static fn (array $v): bool => ($v['customerCostCategoryIds'] ?? null) === [(int)$custCost['id']]);

// Screens of this app on the LibreFinance page (a core with LoadModuleScreensEvent dispatches it).
$screensEvent = 'OCA\\LibreFinance\\PublicAPI\\LoadModuleScreensEvent';
if (class_exists($screensEvent)) {
	$event = new $screensEvent();
	\OCP\Server::get(\OCP\EventDispatcher\IEventDispatcher::class)->dispatchTyped($event);
	$t->record('the screens script is added to the LibreFinance page',
		($event->scripts()[$app] ?? null) === 'librefinance_coop_production-screens', 'screens', $event->scripts());
}

if (!$withLibreCode) {
	$t->checkModule('without the LibreCode app a revenue workspace blocks its runs', $a, $app, 'POST',
		$base . '/competences/2026-06/runs', [], 201,
		static fn (array $v): bool => ($v['run']['status'] ?? null) === 'blocked'
			&& array_column($v['run']['blockers'] ?? [], 'code') === ['production_model_unavailable']
			&& ($v['members'] ?? null) === []);
	$t->finish();
	return;
}
$internalId = (int)$internal['id'];
$t->checkModule('import hours of the worked month June', $a, $app, 'POST', $hours . '/2026-06/csv',
	['csv' => "member_id,customer_contact_id,competence,seconds\n$memberId,$cA,2026-06,360000\n"
		. "$cnpjMemberId,$cA,2026-06,180000\n$memberId,$internalId,2026-06,72000\n$cnpjMemberId,$cB,2026-06,36000\n"], 201);
$journal = static function (string $label, string $date, int $debit, int $credit, int $minor, int $category)
	use ($t, $a, $base, $tag): int {
	return (int)($t->check('post synthetic journal ' . $label, $a, 'POST', $base . '/journals', ['debitId' => $debit,
		'creditId' => $credit, 'amountMinor' => $minor, 'date' => $date, 'memo' => 'Synthetic ' . $label,
		'externalKey' => 'lfcp:' . str_replace(' ', '-', $label) . ':' . $tag, 'categoryId' => $category], 201)['id'] ?? 0);
};
// Revenue month July 2026: a customer receipt, general income, capital, internal expenses and customer costs.
$receiptJ = $journal('customer receipt', '2026-07-10', $chart['1000'], $chart['4000'], 2000000, (int)$income['id']);
$generalJ = $journal('general income', '2026-07-11', $chart['1000'], $chart['4000'], 100000, (int)$income['id']);
$capitalJ = $journal('capital', '2026-07-12', $chart['1000'], $chart['4000'], 500000, (int)$capital['id']);
$journal('internal expense', '2026-07-13', $chart['5000'], $chart['1000'], 300000, (int)$intExp['id']);
$costJ = $journal('customer cost', '2026-07-14', $chart['5000'], $chart['1000'], 50000, (int)$custCost['id']);
$runs = $base . '/runs';
$calc = $base . '/competences/2026-06/runs';
$blockedCost = $t->checkModule('customer cost without a customer blocks the run', $a, $app, 'POST', $calc, [], 201,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'blocked'
		&& ($v['run']['blockers'][0]['code'] ?? null) === 'customer_cost_without_customer'
		&& ($v['run']['blockers'][0]['reference'] ?? null) === 'journal:' . $costJ
		&& ($v['members'] ?? null) === [] && ($v['indicators'] ?? null) === []);
$t->checkModule('override: customer of the receipt journal', $a, $lc, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $receiptJ, 'customerContactId' => $cA], 200,
	static fn (array $v): bool => ($v['customerContactId'] ?? null) === $cA && ($v['entityKey'] ?? null) === 'journal:' . $receiptJ);
$costOverride = $t->checkModule('override: customer of the cost journal', $a, $lc, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $costJ, 'customerContactId' => $cA], 200);
$t->checkModule('override: include pending only for documents', $a, $lc, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $costJ, 'treatment' => 'include_pending'], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_treatment');
$t->checkModule('override: unknown customer refused', $a, $lc, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $costJ, 'customerContactId' => 99999999], 404);
$t->checkModule('override: list', $a, $lc, 'GET', $base . '/overrides', null, 200,
	static fn (array $v): bool => count($v['overrides'] ?? []) === 2);
$hasLine = static fn (array $v, string $key, string $kind, ?string $reason = null): bool => count(array_filter($v['lines'] ?? [],
	static fn (array $l): bool => $l['key'] === $key && $l['kind'] === $kind
		&& ($reason === null || ($l['detail']['reason'] ?? null) === $reason))) === 1;
$first = $t->checkModule('calculate June from July money', $a, $app, 'POST', $calc, [], 201,
	static function (array $v) use ($hasLine, $receiptJ, $generalJ, $capitalJ, $cB, $cnpjMemberId, $memberId, $blockedCost): bool {
		$ind = array_column($v['indicators'] ?? [], 'value', 'key');
		$members = array_column($v['members'] ?? [], null, 'memberId');
		return ($v['run']['status'] ?? null) === 'calculated' && ($v['run']['revenueCompetence'] ?? null) === '2026-07'
			&& ($ind['total_receipts'] ?? null) === '2100000' && ($ind['customer_costs'] ?? null) === '50000'
			&& ($ind['internal_expenses'] ?? null) === '300000' && ($ind['administrative_fee'] ?? null) === '615000'
			&& ($ind['production_base'] ?? null) === '1435000'
			&& $hasLine($v, 'journal:' . $receiptJ, 'receipt') && $hasLine($v, 'journal:' . $generalJ, 'general_income')
			&& $hasLine($v, 'journal:' . $capitalJ, 'excluded', 'capital')
			&& $hasLine($v, 'work:' . $cB . ':' . $cnpjMemberId, 'excluded', 'no_countable_income')
			&& isset($members[$memberId], $members[$cnpjMemberId])
			&& $members[$memberId]['productionCents'] + $members[$cnpjMemberId]['productionCents'] === (int)$ind['distributed_total']
			&& $members[$memberId]['inssCents'] > 0 && $members[$cnpjMemberId]['inssCents'] === 0
			&& $members[$memberId]['netCents'] === $members[$memberId]['grossCents'] - $members[$memberId]['inssCents']
				- $members[$memberId]['irpfCents'] + $members[$memberId]['allowanceCents']
			&& $members[$memberId]['taxYear'] === 2026 && $members[$memberId]['taxMonth'] === 6
			&& $members[$memberId]['capitalCents'] === 0 && $members[$cnpjMemberId]['capitalCents'] === 5000
			&& $members[$cnpjMemberId]['otherDiscountsCents'] === 5000 && ($ind['capital_total'] ?? null) === '5000'
			&& ($blockedCost['run']['id'] ?? 0) < ($v['run']['id'] ?? 0);
	});
$firstId = (int)($first['run']['id'] ?? 0);
$t->checkModule('the blocked run was superseded by the new calculation', $a, $app, 'GET', $runs . '/' . (int)($blockedCost['run']['id'] ?? 0),
	null, 200, static fn (array $v): bool => ($v['run']['status'] ?? null) === 'superseded' && ($v['run']['supersededBy'] ?? null) === $firstId);
$t->checkModule('same inputs return the same run', $a, $app, 'POST', $calc, [], 200,
	static fn (array $v): bool => ($v['run']['id'] ?? null) === $firstId
		&& ($v['run']['inputHash'] ?? null) === ($first['run']['inputHash'] ?? ''));
$t->checkModule('member statement', $a, $app, 'GET', $runs . '/' . $firstId . '/members/' . $memberId, null, 200,
	static fn (array $v): bool => ($v['member']['memberId'] ?? null) === $memberId && ($v['member']['dependents'] ?? null) === 2
		&& count($v['work'] ?? []) === 2 && isset($v['formulas']['net']));
$t->checkModule('statement of a member outside the run', $a, $app, 'GET', $runs . '/' . $firstId . '/members/99999999', null, 404);
$t->checkModule('unknown run', $a, $app, 'GET', $runs . '/99999999', null, 404,
	static fn (array $v): bool => ($v['error'] ?? null) === 'run_not_found');
$t->checkModule('approve the June run', $a, $app, 'POST', $runs . '/' . $firstId . '/approve', [], 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved' && ($v['run']['approvedBy'] ?? null) === $a);
$t->checkModule('override of an entry the approved run read is refused', $a, $lc, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $receiptJ, 'discountPercent' => '5'], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'competence_closed');
$t->checkModule('override into the approved revenue month is refused', $a, $lc, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:99999999', 'competence' => '2026-07'], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'competence_closed');
$t->checkModule('approved competence refuses hours imports', $a, $app, 'POST', $hours . '/2026-06/csv',
	['csv' => "member_id,customer_contact_id,competence,seconds\n$memberId,$cA,2026-06,60\n"], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'competence_closed');
$t->checkModule('hours summary shows the closed competence', $a, $app, 'GET', $hours . '/2026-06', null, 200,
	static fn (array $v): bool => ($v['closed'] ?? null) === true);
$t->checkModule('an approved run is not approved again', $a, $app, 'POST', $runs . '/' . $firstId . '/approve',
	['supersede' => true], 409, static fn (array $v): bool => ($v['error'] ?? null) === 'run_already_approved');
$journal('late general income', '2026-07-20', $chart['1000'], $chart['4000'], 10000, (int)$income['id']);
$second = $t->checkModule('recalculate after new money', $a, $app, 'POST', $calc, [], 201,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'calculated' && ($v['run']['id'] ?? 0) !== $firstId
		&& (array_column($v['indicators'] ?? [], 'value', 'key')['total_receipts'] ?? null) === '2110000');
$secondId = (int)($second['run']['id'] ?? 0);
$t->checkModule('the approved run stays until an explicit supersede', $a, $app, 'POST', $runs . '/' . $secondId . '/approve',
	[], 409, static fn (array $v): bool => ($v['error'] ?? null) === 'competence_already_approved');
$t->checkModule('approve with supersede', $a, $app, 'POST', $runs . '/' . $secondId . '/approve', ['supersede' => true], 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved');
$t->checkModule('the first run is superseded', $a, $app, 'GET', $runs . '/' . $firstId, null, 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'superseded' && ($v['run']['supersededBy'] ?? null) === $secondId
		&& count($v['members'] ?? []) === 2);
$t->checkModule('a month without money is blocked', $a, $app, 'POST', $base . '/competences/2026-08/runs', [], 201,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'blocked'
		&& ($v['run']['blockers'][0]['code'] ?? null) === 'no_eligible_receipts'
		&& is_string($v['run']['blockers'][0]['message'] ?? null) && ($v['members'] ?? null) === []);
$t->checkModule('list runs of June', $a, $app, 'GET', $runs . '?competence=2026-06', null, 200,
	static fn (array $v): bool => array_column($v['runs'] ?? [], 'status') === ['approved', 'superseded', 'superseded']);
$t->checkModule('invalid run competence refused', $a, $app, 'POST', $base . '/competences/2026-13/runs', [], 422);
$t->checkModule('removing an override the approved run read is refused', $a, $lc, 'DELETE',
	$base . '/overrides/' . (int)($costOverride['id'] ?? 0), null, 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'competence_closed');
$openOverride = $t->checkModule('override of an entry no approved run read', $a, $lc, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:99999998', 'competence' => '2026-10'], 200);
$t->checkModule('remove an override', $a, $lc, 'DELETE', $base . '/overrides/' . (int)($openOverride['id'] ?? 0), null, 200);
$distinct = $t->checkModule('distinct is allowed on an entry the approved run read', $a, $lc, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $capitalJ, 'treatment' => 'distinct'], 200,
	static fn (array $v): bool => ($v['treatment'] ?? null) === 'distinct');
$t->checkModule('a distinct override can be removed', $a, $lc, 'DELETE', $base . '/overrides/' . (int)($distinct['id'] ?? 0), null, 200);

$formatted = substr($cpf, 0, 3) . '.' . substr($cpf, 3, 3) . '.' . substr($cpf, 6, 3) . '-' . substr($cpf, 9);
$closingCsv = "Competência;Cooperado;Plantões;Horas;Produção;Descontos;Líquido;Repasse;Cota parte\n"
	. "2026-01;$formatted;4;48;1.200,00;200,00;1.000,00;950,00;50,00\n2026-01;$cnpjMemberId;;12,5;300,00;0,00;300,00;300,00;\n";
$imported = $t->checkModule('import a historical closing', $a, $app, 'POST', $base . '/closings/import',
	['source' => 'coop-na-mao', 'csv' => $closingCsv], 201,
	static fn (array $v): bool => ($v['closings'][0]['competence'] ?? null) === '2026-01'
		&& ($v['closings'][0]['replayed'] ?? null) === false && ($v['closings'][0]['memberCount'] ?? null) === 2);
$t->checkModule('replay of the same closing', $a, $app, 'POST', $base . '/closings/import',
	['source' => 'coop-na-mao', 'csv' => $closingCsv], 200,
	static fn (array $v): bool => ($v['closings'][0]['replayed'] ?? null) === true
		&& ($v['closings'][0]['status'] ?? null) === 'approved'
		&& ($v['closings'][0]['runId'] ?? null) === ($imported['closings'][0]['runId'] ?? -1));
$t->checkModule('different content under the same key conflicts', $a, $app, 'POST', $base . '/closings/import',
	['source' => 'coop-na-mao', 'csv' => str_replace('950,00', '951,00', $closingCsv)], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'import_conflict');
$t->checkModule('closing with an unknown member refused whole', $a, $app, 'POST', $base . '/closings/import',
	['source' => 'coop-na-mao', 'closings' => [['competence' => '2026-02', 'members' => [
		['memberId' => $memberId, 'hours' => '1', 'production' => '10', 'net' => '10'],
		['memberId' => 99999999, 'hours' => '1', 'production' => '10', 'net' => '10']]]]], 422,
	static fn (array $v): bool => $hasError($v, 2, 'member_not_found'));
$t->checkModule('closing with inconsistent net refused', $a, $app, 'POST', $base . '/closings/import',
	['source' => 'coop-na-mao', 'closings' => [['competence' => '2026-02', 'members' => [
		['memberId' => $memberId, 'hours' => '1', 'production' => '10', 'discounts' => '1', 'net' => '10']]]]], 422,
	static fn (array $v): bool => $hasError($v, 1, 'inconsistent_net'));
$t->checkModule('closing with capital above the discounts refused', $a, $app, 'POST', $base . '/closings/import',
	['source' => 'coop-na-mao', 'closings' => [['competence' => '2026-02', 'members' => [
		['memberId' => $memberId, 'hours' => '1', 'production' => '10', 'discounts' => '1', 'net' => '9',
			'capital' => '1.01']]]]], 422,
	static fn (array $v): bool => $hasError($v, 1, 'capital_above_discounts'));
$t->checkModule('imported closing is an approved run', $a, $app, 'GET', $runs . '/' . (int)($imported['closings'][0]['runId'] ?? 0), null, 200,
	static fn (array $v): bool => ($v['run']['source'] ?? null) === 'imported' && ($v['run']['status'] ?? null) === 'approved'
		&& ($v['run']['importSource'] ?? null) === 'coop-na-mao'
		&& (array_column($v['indicators'] ?? [], 'value', 'key')['imported_transfer'] ?? null) === '125000'
		&& array_column($v['members'] ?? [], 'transferCents', 'memberId') === [$memberId => 95000, $cnpjMemberId => 30000]
		&& array_column($v['members'] ?? [], 'capitalCents', 'memberId') === [$memberId => 5000, $cnpjMemberId => 0]
		&& array_column($v['members'] ?? [], 'netCents', 'memberId') === [$memberId => 100000, $cnpjMemberId => 30000]
		&& (array_column($v['indicators'] ?? [], 'value', 'key')['capital_total'] ?? null) === '5000');
$t->checkModule('imported member statement carries the capital', $a, $app, 'GET',
	$runs . '/' . (int)($imported['closings'][0]['runId'] ?? 0) . '/members/' . $memberId, null, 200,
	static fn (array $v): bool => ($v['member']['capitalCents'] ?? null) === 5000 && ($v['member']['discountsCents'] ?? null) === 20000
		&& isset($v['formulas']['capital']));
$t->checkModule('imported competence refuses hours imports', $a, $app, 'POST', $hours . '/2026-01/csv',
	['csv' => "member_id,customer_contact_id,competence,seconds\n$memberId,$cA,2026-01,60\n"], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'competence_closed');
$t->check('grant B viewer again', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer cannot read runs', $b, $app, 'GET', $runs, null, 403);
$t->checkModule('viewer cannot calculate', $b, $app, 'POST', $calc, [], 403);
$t->checkModule('viewer cannot import closings', $b, $app, 'POST', $base . '/closings/import',
	['source' => 'coop-na-mao', 'csv' => $closingCsv], 403);
$t->checkModule('runs of an unknown workspace', $a, $app, 'GET', '/spaces/99999999/runs', null, 404);

// Slice 6: publication of an approved run as LibreFinance bills (synthetic contacts, categories and money).
$pubSettings = $base . '/settings/publication';
$t->checkModule('publication settings default to the legacy numbering', $a, $app, 'GET', $pubSettings, null, 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === false && ($v['productionPrefix'] ?? null) === 'PDC_'
		&& ($v['frraPrefix'] ?? null) === 'FRRA_' && ($v['country'] ?? null) === 'BR'
		&& ($v['paymentBusinessDays'] ?? null) === 5 && ($v['frraPaymentMonth'] ?? null) === 12);
$billRoot = $t->check('create synthetic bill parent category', $a, 'POST', $base . '/categories',
	['code' => 'LFCPB' . strtoupper($tag), 'name' => 'Synthetic production payables ' . $tag, 'kind' => 'expense',
		'accountId' => $chart['5000']], 201);
$leaf = static fn (string $code, string $name): int => (int)($t->check('create synthetic ' . $name . ' bill category', $a,
	'POST', $base . '/categories', ['code' => $code . strtoupper($tag), 'name' => 'Synthetic ' . $name . ' ' . $tag,
		'kind' => 'expense', 'parentId' => (int)$billRoot['id']], 201)['id'] ?? 0);
$pdcCat = $leaf('LFCPP', 'member production');
$frraCat = $leaf('LFCPF', 'reserve');
$taxCat = $leaf('LFCPT', 'withheld tax');
$inssGov = (int)($t->check('create synthetic INSS authority', $a, 'POST', $base . '/contacts',
	['name' => 'Synthetic INSS authority ' . $tag, 'kind' => 'vendor'], 201)['id'] ?? 0);
$irpfGov = (int)($t->check('create synthetic IRPF authority', $a, 'POST', $base . '/contacts',
	['name' => 'Synthetic IRPF authority ' . $tag, 'kind' => 'vendor'], 201)['id'] ?? 0);
$runPath = $runs . '/' . $secondId;
$t->checkModule('publishing before the publication settings is refused', $a, $app, 'POST', $runPath . '/publish', [], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'publication_not_configured');
$pub = ['inssContactId' => $inssGov, 'irpfContactId' => $irpfGov, 'productionCategoryId' => $pdcCat,
	'frraCategoryId' => $frraCat, 'taxCategoryId' => $taxCat];
$t->checkModule('a parent category cannot classify bills', $a, $app, 'PUT', $pubSettings,
	array_replace($pub, ['productionCategoryId' => (int)$billRoot['id']]), 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'category_not_leaf');
$t->checkModule('an income category cannot classify bills', $a, $app, 'PUT', $pubSettings,
	array_replace($pub, ['taxCategoryId' => (int)$income['id']]), 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'category_kind_mismatch');
$t->checkModule('an unknown government contact is refused', $a, $app, 'PUT', $pubSettings,
	array_replace($pub, ['inssContactId' => 99999999]), 404);
$t->checkModule('equal number prefixes are refused', $a, $app, 'PUT', $pubSettings,
	$pub + ['frraPrefix' => 'PDC_'], 422, static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_bill_prefix');
$t->checkModule('save the publication settings', $a, $app, 'PUT', $pubSettings, $pub, 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === true && ($v['taxCategoryId'] ?? null) === $taxCat
		&& ($v['inssContactId'] ?? null) === $inssGov && ($v['productionPrefix'] ?? null) === 'PDC_');
$t->checkModule('production settings saves keep the publication settings', $a, $app, 'PUT', $base . '/settings',
	$settings + $roles, 200);
$t->checkModule('publication settings persisted', $a, $app, 'GET', $pubSettings, null, 200,
	static fn (array $v): bool => ($v['frraCategoryId'] ?? null) === $frraCat && ($v['irpfContactId'] ?? null) === $irpfGov);
$t->checkModule('a superseded run is not published', $a, $app, 'POST', $runs . '/' . $firstId . '/publish', [], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'run_not_approved');
$t->checkModule('an imported closing is not published', $a, $app, 'POST',
	$runs . '/' . (int)($imported['closings'][0]['runId'] ?? 0) . '/publish', [], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'run_imported');
$runMembers = $t->checkModule('read the approved run to publish', $a, $app, 'GET', $runPath, null, 200)['members'] ?? [];
$expected = static function (int $revision) use ($runMembers): array {
	$suffix = $revision > 1 ? '-R' . $revision : '';
	$out = ['numbers' => [], 'totals' => []];
	$inss = $irpf = 0;
	foreach ($runMembers as $m) {
		$out['numbers'][] = 'PDC_' . $m['taxId'] . '-2026-07' . $suffix;
		$out['totals'][] = $m['netCents'];
		$inss += $m['inssCents'] ?? 0;
		$irpf += $m['irpfCents'] ?? 0;
	}
	foreach ($runMembers as $m) {
		if (($m['frraCents'] ?? 0) > 0) {
			$out['numbers'][] = 'FRRA_' . $m['taxId'] . '-2026-07-M' . $suffix;
			$out['totals'][] = $m['frraCents'];
		}
	}
	foreach (['INSS_' => $inss, 'IRRF_' => $irpf] as $prefix => $cents) {
		if ($cents > 0) {
			$out['numbers'][] = $prefix . '2026-07' . $suffix;
			$out['totals'][] = $cents;
		}
	}
	return $out;
};
$first6 = $expected(1);
$published = $t->checkModule('publish the approved June run', $a, $app, 'POST', $runPath . '/publish', [], 201,
	static fn (array $v): bool => ($v['status'] ?? null) === 'published' && ($v['revision'] ?? null) === 1
		&& ($v['idempotencyKey'] ?? null) === 'lfcp:run:' . $secondId . ':r1'
		&& array_column($v['bills'] ?? [], 'number') === $first6['numbers']
		&& array_column($v['bills'] ?? [], 'totalCents') === $first6['totals']
		&& count(array_filter(array_column($v['bills'] ?? [], 'invoiceId'))) === count($first6['numbers'])
		&& array_unique(array_column($v['bills'] ?? [], 'status')) === ['issued']
		&& in_array('inss', array_column($v['bills'] ?? [], 'kind'), true));
$pdc = $published['bills'][0] ?? [];
$t->checkModule('publishing again returns the same bills', $a, $app, 'POST', $runPath . '/publish', [], 200,
	static fn (array $v): bool => array_column($v['bills'] ?? [], 'invoiceId') === array_column($published['bills'] ?? [], 'invoiceId'));
$t->checkModule('the publication is listed with the run', $a, $app, 'GET', $runPath . '/publication', null, 200,
	static fn (array $v): bool => ($v['runId'] ?? null) === $secondId && count($v['publications'] ?? []) === 1
		&& ($v['publications'][0]['status'] ?? null) === 'published');
$inv = 'librefinance_invoicing';
$t->checkModule('a published member bill is a native open bill', $a, $inv, 'GET', $base . '/invoices/' . (int)($pdc['invoiceId'] ?? 0),
	null, 200, static fn (array $r): bool => ($r['invoice']['status'] ?? null) === 'issued'
		&& (int)($r['invoice']['category_id'] ?? 0) === $pdcCat && (int)($r['invoice']['total_minor'] ?? 0) === ($pdc['totalCents'] ?? -1)
		&& (int)($r['invoice']['withheld_minor'] ?? -1) === ($pdc['withheldCents'] ?? -2)
		&& ($r['obligationId'] ?? null) === ($pdc['obligationId'] ?? -1));
$t->checkModule('unpublish needs a reason', $a, $app, 'POST', $runPath . '/unpublish', ['reason' => ' '], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_reason');
$t->checkModule('unpublish voids every bill', $a, $app, 'POST', $runPath . '/unpublish', ['reason' => 'Synthetic recalculation'], 200,
	static fn (array $v): bool => ($v['status'] ?? null) === 'voided' && ($v['voidReason'] ?? null) === 'Synthetic recalculation'
		&& array_unique(array_column($v['bills'] ?? [], 'status')) === ['cancelled']);
$t->checkModule('the voided member bill is cancelled in LibreFinance', $a, $inv, 'GET',
	$base . '/invoices/' . (int)($pdc['invoiceId'] ?? 0), null, 200,
	static fn (array $r): bool => ($r['invoice']['status'] ?? null) === 'cancelled');
$t->checkModule('nothing left to unpublish', $a, $app, 'POST', $runPath . '/unpublish', ['reason' => 'again'], 404,
	static fn (array $v): bool => ($v['error'] ?? null) === 'publication_not_found');
$second6 = $expected(2);
$republished = $t->checkModule('republishing uses the next revision and new numbers', $a, $app, 'POST', $runPath . '/publish', [], 201,
	static fn (array $v): bool => ($v['revision'] ?? null) === 2 && ($v['idempotencyKey'] ?? null) === 'lfcp:run:' . $secondId . ':r2'
		&& array_column($v['bills'] ?? [], 'number') === $second6['numbers']
		&& array_unique(array_column($v['bills'] ?? [], 'status')) === ['issued']);
$paidBill = (int)($republished['bills'][0]['invoiceId'] ?? 0);
$payment = (int)($t->check('post a synthetic partial payment', $a, 'POST', $base . '/journals', ['debitId' => $chart['5000'],
	'creditId' => $chart['1000'], 'amountMinor' => 100, 'date' => date('Y-m-d'), 'memo' => 'Synthetic partial payment',
	'externalKey' => 'lfcp:pay:' . $tag], 201)['id'] ?? 0);
$t->checkModule('allocate the partial payment to the member bill', $a, $inv, 'POST', $base . '/invoices/' . $paidBill . '/allocations',
	['journalId' => $payment, 'bankAccountId' => $chart['1000'], 'amountMinor' => 100], 201);
$t->checkModule('a paid bill blocks the unpublish', $a, $app, 'POST', $runPath . '/unpublish', ['reason' => 'Synthetic'], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invoice_not_cancellable');
$t->checkModule('the refused unpublish changed nothing', $a, $app, 'GET', $runPath . '/publication', null, 200,
	static fn (array $v): bool => array_column($v['publications'] ?? [], 'status') === ['published', 'voided']
		&& array_column($v['publications'] ?? [], 'revision') === [2, 1]);
// Payment batch of the published run (draft only; no bank connection exists here, so the core refuses at the connection).
$pdcBills = array_values(array_filter($republished['bills'] ?? [], static fn (array $bill): bool => ($bill['kind'] ?? '') === 'production'));
$batchPath = $runPath . '/payment-batch';
$t->checkModule('the payment batch preview lists every production bill without a destination', $a, $app, 'GET',
	$batchPath . '/preview', null, 200, static fn (array $v): bool => array_column($v['members'] ?? [], 'invoiceId')
		=== array_column($pdcBills, 'invoiceId')
		&& ($v['members'][0]['openCents'] ?? null) === ($pdcBills[0]['totalCents'] ?? 0) - 100
		&& ($v['members'][0]['billStatus'] ?? null) === 'partially_paid'
		&& ($v['payableCount'] ?? null) === count($pdcBills) && ($v['withoutDestinationCount'] ?? null) === count($pdcBills)
		&& ($v['totalCents'] ?? null) === 0 && array_key_exists('batch', $v) && $v['batch'] === null);
$batchBody = ['connectionId' => 99999999, 'counterAccountId' => $chart['5000'], 'scheduledAt' => time() + 3600];
$t->checkModule('members without a destination refuse the batch', $a, $app, 'POST', $batchPath, $batchBody, 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'members_without_destination'
		&& array_column($v['members'] ?? [], 'contactId') === array_column($pdcBills, 'contactId'));
$t->checkModule('leaving them all out leaves nothing to pay', $a, $app, 'POST', $batchPath,
	$batchBody + ['excludeWithoutDestination' => true], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'payment_batch_empty');
$destinationContact = (int)($pdcBills[0]['contactId'] ?? 0);
$t->check('add a synthetic Pix destination to a member', $a, 'POST', $base . '/contacts/' . $destinationContact
	. '/payment-destinations', ['method' => 'pix_key', 'keyType' => 'evp', 'pixKey' => '123e4567-e89b-42d3-a456-426614174000'], 201);
$t->checkModule('the preview shows the masked destination', $a, $app, 'GET', $batchPath . '/preview', null, 200,
	static fn (array $v): bool => ($v['members'][0]['destination']['method'] ?? null) === 'pix_key'
		&& !str_contains(json_encode($v), '426614174000') && ($v['withoutDestinationCount'] ?? null) === count($pdcBills) - 1);
$t->checkModule('the batch reaches the core, which needs a paying bank connection', $a, $app, 'POST', $batchPath,
	$batchBody + ['excludeWithoutDestination' => true], 404,
	static fn (array $v): bool => ($v['error'] ?? null) === 'connection_not_found');
$t->checkModule('the refused batch left nothing stored', $a, $app, 'GET', $batchPath . '/preview', null, 200,
	static fn (array $v): bool => array_key_exists('batch', $v) && $v['batch'] === null);
$t->checkModule('viewer cannot preview the payment batch', $b, $app, 'GET', $batchPath . '/preview', null, 403);
$t->checkModule('viewer cannot create the payment batch', $b, $app, 'POST', $batchPath,
	$batchBody + ['excludeWithoutDestination' => true], 403);
$t->checkModule('a superseded run has no payment batch', $a, $app, 'GET', $runs . '/' . $firstId . '/payment-batch/preview',
	null, 409, static fn (array $v): bool => ($v['error'] ?? null) === 'run_not_approved');
$t->checkModule('payment batch of an unknown run', $a, $app, 'GET', $runs . '/99999999/payment-batch/preview', null, 404,
	static fn (array $v): bool => ($v['error'] ?? null) === 'run_not_found');
$t->checkModule('viewer cannot publish', $b, $app, 'POST', $runPath . '/publish', [], 403);
$t->checkModule('viewer cannot read publications', $b, $app, 'GET', $runPath . '/publication', null, 403);
$t->checkModule('viewer cannot change publication settings', $b, $app, 'PUT', $pubSettings, $pub, 403);
$t->checkModule('publication of an unknown run', $a, $app, 'GET', $runs . '/99999999/publication', null, 404,
	static fn (array $v): bool => ($v['error'] ?? null) === 'run_not_found');
// Slice 7: capital retained in a closing, posted as non-cash journals attributed to the members (synthetic).
$capSettings = $base . '/settings/capital-retention';
$importedRun = $runs . '/' . (int)($imported['closings'][0]['runId'] ?? 0);
$capAccount = static fn (string $code, string $name, string $class): int => (int)($t->check('create synthetic account ' . $code,
	$a, 'POST', $base . '/accounts', ['code' => $code . substr($tag, 0, 4), 'name' => $name . ' ' . $tag, 'class' => $class,
		'isBank' => false], 201)['id'] ?? 0);
$capDebit = $capAccount('2810', 'Synthetic imported payroll to regularise', 'liability');
$capCredit = $capAccount('3810', 'Synthetic retained capital to regularise', 'equity');
$t->checkModule('capital retention starts unconfigured', $a, $app, 'GET', $capSettings, null, 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === false && array_key_exists('debitAccountId', $v)
		&& $v['debitAccountId'] === null);
$t->checkModule('retaining before the accounts are configured is refused', $a, $app, 'POST', $importedRun . '/capital-retention',
	[], 422, static fn (array $v): bool => ($v['error'] ?? null) === 'capital_retention_not_configured');
$t->checkModule('equal retention accounts are refused', $a, $app, 'PUT', $capSettings,
	['debitAccountId' => $capDebit, 'creditAccountId' => $capDebit], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_retention_accounts');
$t->checkModule('a bank account is refused when posting', $a, $app, 'PUT', $capSettings,
	['debitAccountId' => $chart['1000'], 'creditAccountId' => $capCredit], 200);
$t->checkModule('the core refuses a retention on a bank account', $a, $app, 'POST', $importedRun . '/capital-retention', [], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'bank_account_not_allowed');
$t->checkModule('the refused retention left nothing behind', $a, $app, 'GET', $importedRun . '/capital-retention', null, 200,
	static fn (array $v): bool => ($v['retentions'] ?? null) === []);
$t->checkModule('save the retention accounts', $a, $app, 'PUT', $capSettings,
	['debitAccountId' => $capDebit, 'creditAccountId' => $capCredit], 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === true && ($v['debitAccountId'] ?? null) === $capDebit
		&& ($v['creditAccountId'] ?? null) === $capCredit);
$importedBefore = $t->checkModule('read the imported closing before the retention', $a, $app, 'GET', $importedRun, null, 200);
$db = \OCP\Server::get(\OCP\IDBConnection::class);
$positions = static fn (): int => (int)$db->executeQuery('SELECT COUNT(*) FROM `*PREFIX*lf_member_capital_positions` WHERE `space_id` = ?',
	[(int)$space['id']])->fetchOne();
$positionsBefore = $positions();
$retained = $t->checkModule('retain the capital of the imported closing', $a, $app, 'POST', $importedRun . '/capital-retention', [], 201,
	static fn (array $v): bool => ($v['status'] ?? null) === 'posted' && ($v['revision'] ?? null) === 1
		&& ($v['idempotencyKey'] ?? null) === 'lfcp:cap:' . (int)($imported['closings'][0]['runId'] ?? 0) . ':r1'
		&& ($v['totalCents'] ?? null) === 5000 && count($v['entries'] ?? []) === 1
		&& ($v['entries'][0]['memberId'] ?? null) === $memberId && ($v['entries'][0]['capitalCents'] ?? null) === 5000
		&& ($v['entries'][0]['date'] ?? null) === '2026-01-31' && ($v['entries'][0]['journalId'] ?? 0) > 0);
$capJournal = (int)($retained['entries'][0]['journalId'] ?? 0);
$postings = static fn (int $journal): array => $db->executeQuery('SELECT p.`account_id`, p.`amount_minor`, a.`is_bank`, m.`contact_id`, m.`classification`'
	. ' FROM `*PREFIX*lf_postings` p JOIN `*PREFIX*lf_accounts` a ON a.`id` = p.`account_id`'
	. ' LEFT JOIN `*PREFIX*lf_member_equity` m ON m.`posting_id` = p.`id` WHERE p.`journal_id` = ? ORDER BY p.`id`',
	[$journal])->fetchAllAssociative();
$lines = $postings($capJournal);
// The core attributes only the member's capital leg (the equity account), so the member's retained_pending sums
// to the retention; the liability counter leg carries no attribution.
$t->record('the retention debits and credits the configured accounts, attributed to the member, without cash',
	count($lines) === 2 && (int)$lines[0]['account_id'] === $capDebit && (int)$lines[0]['amount_minor'] === 5000
	&& (int)$lines[1]['account_id'] === $capCredit && (int)$lines[1]['amount_minor'] === -5000
	&& !array_filter(array_column($lines, 'is_bank'))
	&& $lines[0]['contact_id'] === null && $lines[0]['classification'] === null
	&& (int)$lines[1]['contact_id'] === (int)($retained['entries'][0]['contactId'] ?? -1)
	&& $lines[1]['classification'] === 'retained_pending', 'postings', ['postings' => $lines]);
$t->checkModule('retaining again returns the same journals', $a, $app, 'POST', $importedRun . '/capital-retention', [], 200,
	static fn (array $v): bool => array_column($v['entries'] ?? [], 'journalId') === [$capJournal]);
$t->checkModule('the retention changes nothing in the closing', $a, $app, 'GET', $importedRun, null, 200,
	static fn (array $v): bool => ($v['members'] ?? null) === ($importedBefore['members'] ?? false));
$t->record('the retention changes no capital position', $positions() === $positionsBefore, 'positions', []);
$t->checkModule('viewer cannot retain capital', $b, $app, 'POST', $importedRun . '/capital-retention', [], 403);
$t->checkModule('viewer cannot read retentions', $b, $app, 'GET', $importedRun . '/capital-retention', null, 403);
$t->checkModule('void needs a reason', $a, $app, 'POST', $importedRun . '/capital-retention/void', ['reason' => ''], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_reason');
$voided = $t->checkModule('void the retention', $a, $app, 'POST', $importedRun . '/capital-retention/void',
	['reason' => 'Synthetic correction'], 200,
	static fn (array $v): bool => ($v['status'] ?? null) === 'voided' && ($v['voidReason'] ?? null) === 'Synthetic correction'
		&& ($v['entries'][0]['reversalJournalId'] ?? 0) > 0);
$reversal = $postings((int)($voided['entries'][0]['reversalJournalId'] ?? 0));
$t->record('the reversal cancels the retention and keeps the attribution', count($reversal) === 2
	&& (int)$reversal[0]['amount_minor'] + (int)$lines[0]['amount_minor'] === 0
	&& array_values(array_filter(array_column($reversal, 'classification'))) === ['retained_pending'], 'reversal', ['postings' => $reversal]);
$t->checkModule('nothing left to void', $a, $app, 'POST', $importedRun . '/capital-retention/void', ['reason' => 'again'], 404,
	static fn (array $v): bool => ($v['error'] ?? null) === 'capital_retention_not_found');
$t->checkModule('retaining again uses the next revision and new journals', $a, $app, 'POST', $importedRun . '/capital-retention', [], 201,
	static fn (array $v): bool => ($v['revision'] ?? null) === 2 && ($v['status'] ?? null) === 'posted'
		&& ($v['entries'][0]['journalId'] ?? 0) > 0 && ($v['entries'][0]['journalId'] ?? 0) !== $capJournal);
$t->checkModule('the retentions are listed newest first', $a, $app, 'GET', $importedRun . '/capital-retention', null, 200,
	static fn (array $v): bool => array_column($v['retentions'] ?? [], 'status') === ['posted', 'voided']);
$capitalOf = array_filter(array_column($runMembers, 'capitalCents', 'memberId'));
ksort($capitalOf);
$t->checkModule('the calculated run retains its own competence', $a, $app, 'POST', $runPath . '/capital-retention', [], 201,
	static fn (array $v): bool => $capitalOf !== [] && ($v['totalCents'] ?? null) === array_sum($capitalOf)
		&& array_column($v['entries'] ?? [], 'capitalCents', 'memberId') === $capitalOf
		&& array_unique(array_column($v['entries'] ?? [], 'date')) === ['2026-06-30']);
$t->checkModule('a superseded run cannot retain capital', $a, $app, 'POST', $runs . '/' . $firstId . '/capital-retention', [], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'run_not_approved');
// 0.6.1: a workspace that only imports historical closings (no production settings) configures the
// retention accounts, replaces an imported closing without retention, and cannot replace it once retained.
$space2 = $t->check('create synthetic closings-only workspace', $a, 'POST', '/spaces',
	['name' => 'Synthetic historical closings ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base2 = '/spaces/' . (int)($space2['id'] ?? 0);
$runs2 = $base2 . '/runs';
$t->checkModule('the closings-only workspace has no production settings', $a, $app, 'GET', $base2 . '/settings', null, 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === false);
$account2 = static fn (string $code, string $name, string $class): int => (int)($t->check('create synthetic account ' . $code
	. ' in the closings-only workspace', $a, 'POST', $base2 . '/accounts', ['code' => $code . substr($tag, 0, 4),
		'name' => $name . ' ' . $tag, 'class' => $class, 'isBank' => false], 201)['id'] ?? 0);
$debit2 = $account2('2820', 'Synthetic imported payroll to regularise', 'liability');
$credit2 = $account2('3820', 'Synthetic retained capital to regularise', 'equity');
$t->checkModule('retention accounts are saved without production settings', $a, $app, 'PUT', $base2 . '/settings/capital-retention',
	['debitAccountId' => $debit2, 'creditAccountId' => $credit2], 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === true && ($v['debitAccountId'] ?? null) === $debit2
		&& ($v['creditAccountId'] ?? null) === $credit2);
$t->checkModule('the retention accounts are read back', $a, $app, 'GET', $base2 . '/settings/capital-retention', null, 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === true && ($v['creditAccountId'] ?? null) === $credit2);
$t->checkModule('the production settings stay unconfigured', $a, $app, 'GET', $base2 . '/settings', null, 200,
	static fn (array $v): bool => ($v['configured'] ?? null) === false);
$person2 = $t->check('create synthetic member contact in the closings-only workspace', $a, 'POST', $base2 . '/contacts',
	['name' => 'Synthetic historical member ' . $tag, 'kind' => 'vendor'], 201);
$cpf2 = $checkDigits('8' . $seed);
$member2 = (int)($t->checkModule('register a member in the closings-only workspace', $a, $app, 'POST', $base2 . '/members',
	['contactId' => (int)($person2['id'] ?? 0), 'taxId' => $cpf2, 'weight' => '1', 'contractedHours' => 160,
		'activeFrom' => '2026-01', 'dependents' => 0, 'capitalDeductionMinor' => 0], 201)['member']['id'] ?? 0);
$historical = static fn (string $capital): array => ['source' => 'coop-na-mao', 'closings' => [['competence' => '2026-02',
	'externalKey' => 'cnm-2026-02', 'members' => [['memberId' => $member2, 'hours' => '40', 'production' => '1000',
		'discounts' => '100', 'net' => '900', 'capital' => $capital]]]]];
$closing0 = $t->checkModule('import a historical closing without capital', $a, $app, 'POST', $base2 . '/closings/import',
	$historical('0'), 201, static fn (array $v): bool => ($v['closings'][0]['replayed'] ?? null) === false
		&& array_key_exists('replacedRunId', $v['closings'][0] ?? []) && $v['closings'][0]['replacedRunId'] === null);
$oldRun = (int)($closing0['closings'][0]['runId'] ?? 0);
$t->checkModule('nothing to retain while the closing has no capital', $a, $app, 'POST', $runs2 . '/' . $oldRun . '/capital-retention',
	[], 422, static fn (array $v): bool => ($v['error'] ?? null) === 'nothing_to_retain');
$t->checkModule('a corrected closing without replace still conflicts', $a, $app, 'POST', $base2 . '/closings/import',
	$historical('40'), 409, static fn (array $v): bool => ($v['error'] ?? null) === 'import_conflict');
$closing40 = $t->checkModule('replace the imported closing with the capital', $a, $app, 'POST', $base2 . '/closings/import',
	$historical('40') + ['replace' => true], 201,
	static fn (array $v): bool => ($v['closings'][0]['replayed'] ?? null) === false && ($v['closings'][0]['status'] ?? null) === 'approved'
		&& ($v['closings'][0]['replacedRunId'] ?? null) === $oldRun && ($v['closings'][0]['runId'] ?? $oldRun) !== $oldRun);
$newRun = (int)($closing40['closings'][0]['runId'] ?? 0);
$t->checkModule('the replaced closing is superseded by the new one', $a, $app, 'GET', $runs2 . '/' . $oldRun, null, 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'superseded' && ($v['run']['supersededBy'] ?? null) === $newRun);
$t->checkModule('the new closing carries the capital', $a, $app, 'GET', $runs2 . '/' . $newRun, null, 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved' && ($v['run']['source'] ?? null) === 'imported'
		&& array_column($v['members'] ?? [], 'capitalCents', 'memberId') === [$member2 => 4000]);
$t->checkModule('the identical replacement is a replay', $a, $app, 'POST', $base2 . '/closings/import',
	$historical('40') + ['replace' => true], 200,
	static fn (array $v): bool => ($v['closings'][0]['replayed'] ?? null) === true && ($v['closings'][0]['runId'] ?? null) === $newRun
		&& array_key_exists('replacedRunId', $v['closings'][0] ?? []) && $v['closings'][0]['replacedRunId'] === null);
$t->checkModule('retain the capital of the replacing closing without production settings', $a, $app, 'POST',
	$runs2 . '/' . $newRun . '/capital-retention', [], 201,
	static fn (array $v): bool => ($v['status'] ?? null) === 'posted' && ($v['totalCents'] ?? null) === 4000
		&& ($v['debitAccountId'] ?? null) === $debit2 && ($v['entries'][0]['date'] ?? null) === '2026-02-28'
		&& ($v['entries'][0]['journalId'] ?? 0) > 0);
$t->checkModule('a retained closing cannot be replaced', $a, $app, 'POST', $base2 . '/closings/import',
	$historical('45') + ['replace' => true], 409, static fn (array $v): bool => ($v['error'] ?? null) === 'closing_has_retention');
$t->checkModule('the refused replacement changed nothing', $a, $app, 'GET', $runs2 . '/' . $newRun, null, 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved'
		&& array_column($v['members'] ?? [], 'capitalCents', 'memberId') === [$member2 => 4000]);
$t->checkModule('the superseded closing cannot retain capital', $a, $app, 'POST', $runs2 . '/' . $oldRun . '/capital-retention',
	[], 409, static fn (array $v): bool => ($v['error'] ?? null) === 'run_not_approved');
$withLedger = static fn (array $appropriations): array => ['source' => 'coop-na-mao', 'closings' => [['competence' => '2026-03',
	'externalKey' => 'cnm-2026-03', 'members' => [['memberId' => $member2, 'hours' => '40', 'production' => '1000',
		'net' => '1000']], 'appropriations' => $appropriations]]];
$ledgerRun = (int)($t->checkModule('import a historical closing with appropriations', $a, $app, 'POST',
	$base2 . '/closings/import', $withLedger([['eventKey' => 'journal:999999901', 'cents' => 100000]]), 201)['closings'][0]['runId'] ?? 0);
$t->checkModule('a replacement without the appropriations is refused', $a, $app, 'POST', $base2 . '/closings/import',
	$withLedger([]) + ['replace' => true], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'closing_appropriations_changed');
$t->checkModule('the closing with appropriations stays approved', $a, $app, 'GET', $runs2 . '/' . $ledgerRun, null, 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved');
$t->check('grant B viewer in the closings-only workspace', $a, 'POST', $base2 . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer cannot replace a closing', $b, $app, 'POST', $base2 . '/closings/import',
	$historical('45') + ['replace' => true], 403);
$t->checkModule('viewer cannot change the retention accounts', $b, $app, 'PUT', $base2 . '/settings/capital-retention',
	['debitAccountId' => $credit2, 'creditAccountId' => $debit2], 403);
// Slice 8: legacy entry adjustments kept in core custom fields (as the data import writes them), read as default
// overrides below the module's own overrides (synthetic fields, tax ids and money).
$cfDefs = $base . '/custom-fields/journal';
$cfField = static fn (string $key, string $type, array $extra = []): int => (int)($t->check('core journal custom field ' . $key,
	$a, 'POST', $cfDefs, ['key' => $key, 'label' => 'Synthetic ' . $key, 'type' => $type] + $extra, 201)['id'] ?? 0);
$cfMonth = $cfField('transaction_of_month', 'text');
$cfCnpj = $cfField('customer_cnpj', 'text');
$cfTreatment = $cfField('production_treatment', 'select',
	['options' => ['Automático (quando recebido)', 'Incluir mesmo sem pagamento', 'Ignorar na produção']]);
$cfTax = $checkDigits($seed . '0002');
$cfTaxInput = substr($cfTax, 0, 2) . '.' . substr($cfTax, 2, 3) . '.' . substr($cfTax, 5, 3) . '/' . substr($cfTax, 8, 4)
	. '-' . substr($cfTax, 12);
$cfCustomer = (int)($t->check('customer named by a synthetic tax id', $a, 'POST', $base . '/contacts',
	['name' => 'Synthetic tax id customer ' . $tag, 'kind' => 'customer', 'taxId' => $cfTaxInput], 201)['id'] ?? 0);
$t->checkModule('hours of the worked month May 2027', $a, $app, 'POST', $hours . '/2027-05/csv',
	['csv' => "member_id,customer_contact_id,competence,seconds\n$cnpjMemberId,$cfCustomer,2027-05,360000\n"], 201);
$cfJournal = static function (string $label, string $date, int $debit, int $credit, int $minor, int $category,
	array $fields) use ($t, $a, $base, $tag): int {
	return (int)($t->check('post synthetic journal with custom fields: ' . $label, $a, 'POST', $base . '/journals',
		['debitId' => $debit, 'creditId' => $credit, 'amountMinor' => $minor, 'date' => $date,
			'memo' => 'Synthetic ' . $label, 'externalKey' => 'lfcp:cf:' . str_replace(' ', '-', $label) . ':' . $tag,
			'categoryId' => $category, 'customFields' => $fields], 201)['id'] ?? 0);
};
// Booked in May, counted in June by its custom field, as a receipt of the customer named by its tax id.
$cfReceipt = $cfJournal('moved receipt', '2027-05-28', $chart['1000'], $chart['4000'], 1000000, (int)$income['id'],
	[(string)$cfMonth => '2027-06', (string)$cfCnpj => $cfTaxInput]);
$journal('june internal expense', '2027-06-10', $chart['5000'], $chart['1000'], 200000, (int)$intExp['id']);
$cfIgnored = $cfJournal('ignored income', '2027-06-12', $chart['1000'], $chart['4000'], 300000, (int)$income['id'],
	[(string)$cfTreatment => 'Ignorar na produção']);
$cfCost = $cfJournal('cost of an unknown customer', '2027-06-13', $chart['5000'], $chart['1000'], 50000, (int)$custCost['id'],
	[(string)$cfCnpj => '00.000.000/0001-91']);
$cfCalc = $base . '/competences/2027-05/runs';
$t->checkModule('a cost naming an unknown customer tax id blocks', $a, $app, 'POST', $cfCalc, [], 201,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'blocked'
		&& array_map(static fn (array $b): string => $b['code'] . ':' . $b['reference'], $v['run']['blockers'] ?? [])
			=== ['customer_cnpj_unknown:journal:' . $cfCost . '|customer_cnpj']
		&& !str_contains(json_encode($v['run']['blockers']), '00000000000191'));
$t->checkModule('an explicit override names the customer of the cost', $a, $lc, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $cfCost, 'customerContactId' => $cfCustomer], 200);
$adjusted = static fn (array $v, string $key, array $expected): bool => array_map(static fn (array $x): string =>
	$x['field'] . ':' . $x['source'] . ':' . $x['value'], array_values(array_filter($v['lines'] ?? [],
		static fn (array $l): bool => $l['key'] === $key))[0]['detail']['adjustments'] ?? []) === $expected;
$cfRun = $t->checkModule('custom fields and overrides apply, each line saying its source', $a, $app, 'POST', $cfCalc, [], 201,
	static function (array $v) use ($hasLine, $adjusted, $cfReceipt, $cfIgnored, $cfCost, $cfCustomer): bool {
		$ind = array_column($v['indicators'] ?? [], 'value', 'key');
		$receipt = array_values(array_filter($v['lines'] ?? [], static fn (array $l): bool => $l['key'] === 'journal:' . $cfReceipt))[0] ?? [];
		return ($v['run']['status'] ?? null) === 'calculated' && ($ind['total_receipts'] ?? null) === '1000000'
			&& ($ind['customer_costs'] ?? null) === '50000' && ($ind['internal_expenses'] ?? null) === '200000'
			&& $hasLine($v, 'journal:' . $cfReceipt, 'receipt') && ($receipt['contactId'] ?? null) === $cfCustomer
			&& $adjusted($v, 'journal:' . $cfReceipt, ['competence:custom_field:2027-06', 'customerContactId:custom_field:' . $cfCustomer])
			&& $hasLine($v, 'journal:' . $cfIgnored, 'excluded', 'ignored')
			&& $adjusted($v, 'journal:' . $cfIgnored, ['treatment:custom_field:ignore'])
			&& $hasLine($v, 'journal:' . $cfCost, 'customer_cost')
			&& $adjusted($v, 'journal:' . $cfCost, ['customerContactId:override:' . $cfCustomer]);
	});
$cfRunId = (int)($cfRun['run']['id'] ?? 0);
$treatmentDef = ['label' => 'Synthetic production_treatment', 'required' => false];
$t->check('deactivate the treatment field after the calculation', $a, 'PUT', $cfDefs . '/' . $cfTreatment,
	$treatmentDef + ['active' => false], 200);
$t->checkModule('a custom field changed after the calculation refuses the approval', $a, $app, 'POST',
	$runs . '/' . $cfRunId . '/approve', [], 409, static fn (array $v): bool => ($v['error'] ?? null) === 'inputs_changed');
$t->check('reactivate the treatment field', $a, 'PUT', $cfDefs . '/' . $cfTreatment, $treatmentDef + ['active' => true], 200);
$t->checkModule('with the same custom fields the run is approved', $a, $app, 'POST', $runs . '/' . $cfRunId . '/approve', [], 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved');
$t->check('deactivate the treatment field after the approval', $a, 'PUT', $cfDefs . '/' . $cfTreatment,
	$treatmentDef + ['active' => false], 200);
$t->checkModule('a custom field changed after the approval only makes a new run', $a, $app, 'POST', $cfCalc, [], 201,
	static fn (array $v): bool => ($v['run']['id'] ?? 0) !== $cfRunId
		&& ($v['run']['inputHash'] ?? null) !== ($cfRun['run']['inputHash'] ?? null)
		&& $hasLine($v, 'journal:' . $cfIgnored, 'general_income'));
$t->checkModule('the approved run never changes', $a, $app, 'GET', $runs . '/' . $cfRunId, null, 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved' && ($v['lines'] ?? null) === ($cfRun['lines'] ?? false)
		&& ($v['run']['inputHash'] ?? null) === ($cfRun['run']['inputHash'] ?? null));
// Slice 8b: legacy customers `<tax id>|<sector>` (customer_cnpj + sector custom fields) resolve through the
// workspace's sector contacts; an unmapped sector keeps blocking (synthetic tax id, sectors and money).
$cfSector = $cfField('sector', 'text');
$scUrl = $base . '/sector-contacts';
$sectorCustomer = (int)($t->check('contact of one sector of the synthetic tax id', $a, 'POST', $base . '/contacts',
	['name' => 'Synthetic sector customer ' . $tag, 'kind' => 'customer'], 201)['id'] ?? 0);
$t->checkModule('no sector contacts at first', $a, $lc, 'GET', $scUrl, null, 200,
	static fn (array $v): bool => ($v['sectorContacts'] ?? null) === []);
$t->checkModule('operator cannot map sectors', $b, $lc, 'PUT', $scUrl,
	['sectorContacts' => [['taxId' => $cfTaxInput, 'sector' => 'North', 'contactId' => $sectorCustomer]]], 403);
$t->checkModule('sector mapped to an unknown contact refused', $a, $lc, 'PUT', $scUrl,
	['sectorContacts' => [['taxId' => $cfTaxInput, 'sector' => 'North', 'contactId' => 99999999]]], 404,
	static fn (array $v): bool => ($v['error'] ?? null) === 'contact_not_found');
$t->checkModule('sector with an invalid tax id refused', $a, $lc, 'PUT', $scUrl,
	['sectorContacts' => [['taxId' => 'not#a#tax#id', 'sector' => 'North', 'contactId' => $sectorCustomer]]], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_tax_id');
$t->checkModule('a sector given twice refused', $a, $lc, 'PUT', $scUrl,
	['sectorContacts' => [['taxId' => $cfTaxInput, 'sector' => 'North', 'contactId' => $sectorCustomer],
		['taxId' => $cfTax, 'sector' => ' NORTH ', 'contactId' => $cfCustomer]]], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'duplicate_sector_contact');
$t->checkModule('missing list refused', $a, $lc, 'PUT', $scUrl, [], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_sector_contacts');
$t->checkModule('hours of the worked month August 2027', $a, $app, 'POST', $hours . '/2027-08/csv',
	['csv' => "member_id,customer_contact_id,competence,seconds\n$cnpjMemberId,$sectorCustomer,2027-08,360000\n"], 201);
$scNorth = $cfJournal('receipt of the north sector', '2027-09-08', $chart['1000'], $chart['4000'], 800000, (int)$income['id'],
	[(string)$cfCnpj => $cfTaxInput, (string)$cfSector => 'Synthetic North']);
$scSouth = $cfJournal('receipt of the south sector', '2027-09-09', $chart['1000'], $chart['4000'], 100000, (int)$income['id'],
	[(string)$cfCnpj => $cfTaxInput, (string)$cfSector => 'Synthetic South']);
$journal('september internal expense', '2027-09-10', $chart['5000'], $chart['1000'], 100000, (int)$intExp['id']);
$scCalc = $base . '/competences/2027-08/runs';
$scCodes = static fn (array $v): array => array_map(static fn (array $b): string => $b['code'] . ':' . $b['reference'],
	$v['run']['blockers'] ?? []);
$t->checkModule('unmapped sectors block', $a, $app, 'POST', $scCalc, [], 201,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'blocked' && $scCodes($v) === [
		'customer_sector_unresolved:journal:' . $scNorth . '|sector', 'customer_sector_unresolved:journal:' . $scSouth . '|sector']);
$t->checkModule('map the north sector', $a, $lc, 'PUT', $scUrl,
	['sectorContacts' => [['taxId' => $cfTaxInput, 'sector' => '  Synthetic NORTH ', 'contactId' => $sectorCustomer]]], 200,
	static fn (array $v): bool => array_map(static fn (array $r): array => [$r['taxId'], $r['sector'], $r['contactId']],
		$v['sectorContacts'] ?? []) === [[$cfTax, 'synthetic north', $sectorCustomer]]);
$t->checkModule('the unmapped sector still blocks', $a, $app, 'POST', $scCalc, [], 201,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'blocked'
		&& $scCodes($v) === ['customer_sector_unresolved:journal:' . $scSouth . '|sector']
		&& !str_contains(json_encode($v['run']['blockers']), $cfTax));
$t->checkModule('an explicit override settles the unmapped sector', $a, $lc, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $scSouth, 'treatment' => 'ignore'], 200);
$scRun = $t->checkModule('the mapped sector names the customer of the receipt', $a, $app, 'POST', $scCalc, [], 201,
	static function (array $v) use ($hasLine, $adjusted, $scNorth, $scSouth, $sectorCustomer): bool {
		$receipt = array_values(array_filter($v['lines'] ?? [], static fn (array $l): bool => $l['key'] === 'journal:' . $scNorth))[0] ?? [];
		$ind = array_column($v['indicators'] ?? [], 'value', 'key');
		return ($v['run']['status'] ?? null) === 'calculated' && ($ind['total_receipts'] ?? null) === '800000'
			&& $hasLine($v, 'journal:' . $scNorth, 'receipt') && ($receipt['contactId'] ?? null) === $sectorCustomer
			&& $adjusted($v, 'journal:' . $scNorth, ['customerContactId:sector_mapping:' . $sectorCustomer])
			&& $hasLine($v, 'journal:' . $scSouth, 'excluded', 'ignored');
	});
$scRunId = (int)($scRun['run']['id'] ?? 0);
$t->checkModule('remap the north sector after the calculation', $a, $lc, 'PUT', $scUrl,
	['sectorContacts' => [['taxId' => $cfTax, 'sector' => 'synthetic north', 'contactId' => $cfCustomer]]], 200);
$t->checkModule('a changed sector contact refuses the approval', $a, $app, 'POST', $runs . '/' . $scRunId . '/approve', [], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'inputs_changed');
$t->checkModule('restore the north sector contact', $a, $lc, 'PUT', $scUrl,
	['sectorContacts' => [['taxId' => $cfTax, 'sector' => 'Synthetic North', 'contactId' => $sectorCustomer]]], 200);
$t->checkModule('with the same sector contacts the run is approved', $a, $app, 'POST', $runs . '/' . $scRunId . '/approve', [],
	200, static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved');
$t->checkModule('remove the north sector contact', $a, $lc, 'DELETE', $scUrl . '?taxId=' . rawurlencode($cfTaxInput)
	. '&sector=' . rawurlencode('Synthetic North'), null, 200, static fn (array $v): bool => ($v['deleted'] ?? null) === true);
$t->checkModule('removed sector contact is gone', $a, $lc, 'DELETE', $scUrl . '?taxId=' . $cfTax . '&sector=synthetic%20north',
	null, 404, static fn (array $v): bool => ($v['error'] ?? null) === 'mapping_not_found');
$t->checkModule('the approved run never changes after the mapping is removed', $a, $app, 'GET', $runs . '/' . $scRunId, null, 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved' && ($v['lines'] ?? null) === ($scRun['lines'] ?? false)
		&& ($v['run']['inputHash'] ?? null) === ($scRun['run']['inputHash'] ?? null));
// Slice 8c: draft customer invoices (core documents read with status 'draft'). A draft of a production category
// whose treatment is include_pending (override or production_treatment custom field) counts like an issued
// unpaid invoice; other drafts and cancelled invoices never count (synthetic numbers, contacts and money).
$invoiceTreatment = (int)($t->check('core invoice custom field production_treatment', $a, 'POST', $base . '/custom-fields/invoice',
	['key' => 'production_treatment', 'label' => 'Synthetic invoice production_treatment', 'type' => 'select',
		'options' => ['Automático (quando recebido)', 'Incluir mesmo sem pagamento', 'Ignorar na produção']], 201)['id'] ?? 0);
$draftInvoice = static function (string $label, string $due, int $minor, array $fields = []) use ($t, $a, $inv, $base, $tag,
	$cfCustomer, $income): int {
	$id = (int)($t->checkModule('create synthetic draft invoice: ' . $label, $a, $inv, 'POST', $base . '/invoices', [
		'number' => 'LFCP-DRAFT-' . strtoupper(str_replace(' ', '-', $label)) . '-' . strtoupper($tag), 'kind' => 'invoice',
		'contactId' => $cfCustomer, 'issueOn' => $due, 'dueOn' => $due, 'country' => 'BR',
		'lines' => [['description' => 'Synthetic ' . $label, 'quantity' => 1, 'unitPriceMinor' => $minor]],
		'customFields' => $fields], 201)['id'] ?? 0);
	$version = (int)($t->checkModule('read synthetic draft invoice: ' . $label, $a, $inv, 'GET', $base . '/invoices/' . $id, null, 200,
		static fn (array $v): bool => ($v['invoice']['status'] ?? null) === 'draft')['invoice']['version'] ?? 0);
	$t->checkModule('classify synthetic draft invoice: ' . $label, $a, $inv, 'PUT', $base . '/invoices/' . $id . '/category',
		['categoryId' => (int)$income['id'], 'expectedVersion' => $version], 200);
	return $id;
};
$t->checkModule('hours of the worked month March 2028', $a, $app, 'POST', $hours . '/2028-03/csv',
	['csv' => "member_id,customer_contact_id,competence,seconds\n$cnpjMemberId,$cfCustomer,2028-03,360000\n"], 201);
$journal('april 2028 internal expense', '2028-04-10', $chart['5000'], $chart['1000'], 100000, (int)$intExp['id']);
$draftOverride = $draftInvoice('include pending by override', '2028-04-11', 500000);
$draftField = $draftInvoice('include pending by custom field', '2028-04-12', 300000,
	[(string)$invoiceTreatment => 'Incluir mesmo sem pagamento']);
$draftPlain = $draftInvoice('without treatment', '2028-04-13', 200000);
$draftCancelled = $draftInvoice('cancelled', '2028-04-14', 100000);
$t->checkModule('issue the invoice to cancel', $a, $inv, 'POST', $base . '/invoices/' . $draftCancelled . '/issue', [], 200);
$cancelVersion = (int)($t->checkModule('read the issued invoice', $a, $inv, 'GET', $base . '/invoices/' . $draftCancelled, null, 200)
	['invoice']['version'] ?? 0);
$t->checkModule('cancel the issued invoice', $a, $inv, 'POST', $base . '/invoices/' . $draftCancelled . '/cancel',
	['expectedVersion' => $cancelVersion, 'reason' => 'Synthetic cancellation'], 200);
foreach ([$draftOverride, $draftCancelled] as $docId) {
	$t->checkModule('include pending on document ' . $docId, $a, $lc, 'PUT', $base . '/overrides',
		['entityKind' => 'document', 'entityKey' => (string)$docId, 'treatment' => 'include_pending'], 200);
}
$dpCalc = $base . '/competences/2028-03/runs';
$dpRun = $t->checkModule('drafts with include pending count, other drafts and cancelled invoices do not', $a, $app, 'POST', $dpCalc,
	[], 201, static function (array $v) use ($hasLine, $draftOverride, $draftField, $draftPlain, $draftCancelled, $cfCustomer): bool {
		$ind = array_column($v['indicators'] ?? [], 'value', 'key');
		$lines = array_column($v['lines'] ?? [], null, 'key');
		return ($v['run']['status'] ?? null) === 'calculated' && ($ind['total_receipts'] ?? null) === '800000'
			&& $hasLine($v, 'document-pending:' . $draftOverride, 'receipt')
			&& ($lines['document-pending:' . $draftOverride]['amountCents'] ?? null) === 500000
			&& ($lines['document-pending:' . $draftOverride]['contactId'] ?? null) === $cfCustomer
			&& $hasLine($v, 'document-pending:' . $draftField, 'receipt')
			&& ($lines['document-pending:' . $draftField]['amountCents'] ?? null) === 300000
			&& $hasLine($v, 'document-due:' . $draftPlain, 'excluded', 'draft')
			&& $hasLine($v, 'document-due:' . $draftCancelled, 'excluded', 'cancelled');
	});
$dpRunId = (int)($dpRun['run']['id'] ?? 0);
$t->checkModule('approve the month with the counted drafts', $a, $app, 'POST', $runs . '/' . $dpRunId . '/approve', [], 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved');
$t->checkModule('a counted draft is read by the approved run: its treatment is closed', $a, $lc, 'PUT', $base . '/overrides',
	['entityKind' => 'document', 'entityKey' => (string)$draftOverride, 'treatment' => 'ignore'], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'competence_closed');
// Slice 8d: member deductions (legacy atualizaDescontosLiquido / atualizaAdiantamentos). Liquid discount bills
// (the member's own, or a supplier's naming the member in a line) and paid advance bills of the revenue month, plus
// an advance paid by a standalone journal naming the member, are deducted from the net only; the PDC carries one
// negative line each (synthetic contacts, tax ids, numbers and money).
$mdCpf = $checkDigits('8' . $seed);
$mdContact = (int)($t->check('create synthetic member with deductions', $a, 'POST', $base . '/contacts',
	['name' => 'Synthetic deductions member ' . $tag, 'kind' => 'vendor'], 201)['id'] ?? 0);
$mdMember = (int)($t->checkModule('register the member with deductions', $a, $app, 'POST', $base . '/members',
	['contactId' => $mdContact, 'taxId' => $mdCpf, 'weight' => '1', 'contractedHours' => 160, 'activeFrom' => '2026-09',
		'dependents' => 0, 'capitalDeductionMinor' => 0, 'userId' => $a], 201,
	static fn (array $v): bool => ($v['member']['userId'] ?? null) === $a)['member']['id'] ?? 0);
$mdSupplier = (int)($t->check('create synthetic health plan supplier', $a, 'POST', $base . '/contacts',
	['name' => 'Synthetic health plan ' . $tag, 'kind' => 'vendor'], 201)['id'] ?? 0);
$mdCategory = static fn (string $code, string $name): int => (int)($t->check('create synthetic ' . $name . ' category', $a,
	'POST', $base . '/categories', ['code' => $code . strtoupper($tag), 'name' => 'Synthetic ' . $name . ' ' . $tag,
		'kind' => 'expense', 'accountId' => $chart['5000']], 201)['id'] ?? 0);
$ldCat = $mdCategory('LFCPL', 'liquid discount');
$advCat = $mdCategory('LFCPA', 'member advance');
$mdRoles = $roles + ['liquidDiscountCategoryIds' => [$ldCat], 'memberAdvanceCategoryIds' => [$advCat]];
$t->checkModule('a deduction role cannot overlap another role', $a, $app, 'PUT', $base . '/settings',
	$settings + array_replace($mdRoles, ['memberAdvanceCategoryIds' => [(int)$intExp['id']]]), 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'overlapping_category_roles');
$t->checkModule('save the member deduction roles', $a, $app, 'PUT', $base . '/settings', $settings + $mdRoles, 200,
	static fn (array $v): bool => ($v['liquidDiscountCategoryIds'] ?? null) === [$ldCat]
		&& ($v['memberAdvanceCategoryIds'] ?? null) === [$advCat] && ($v['capitalCategoryIds'] ?? null) === [(int)$capital['id']]);
$t->checkModule('hours of the worked month September 2026', $a, $app, 'POST', $hours . '/2026-09/csv',
	['csv' => "member_id,customer_contact_id,competence,seconds\n$mdMember,$cfCustomer,2026-09,360000\n"], 201);
$cfJournal('october 2026 receipt', '2026-10-08', $chart['1000'], $chart['4000'], 1000000, (int)$income['id'],
	[(string)$cfCnpj => $cfTaxInput]);
$journal('october 2026 internal expense', '2026-10-09', $chart['5000'], $chart['1000'], 100000, (int)$intExp['id']);
$mdBill = static function (string $label, int $contact, string $due, array $lines, int $category, bool $issue)
	use ($t, $a, $inv, $base, $tag): int {
	$id = (int)($t->checkModule('create synthetic bill: ' . $label, $a, $inv, 'POST', $base . '/invoices', [
		'number' => 'LFCP-MD-' . strtoupper(str_replace(' ', '-', $label)) . '-' . strtoupper($tag), 'kind' => 'bill',
		'contactId' => $contact, 'issueOn' => $due, 'dueOn' => $due, 'country' => 'BR',
		'lines' => array_map(static fn (array $l): array => ['description' => $l[0], 'quantity' => 1, 'unitPriceMinor' => $l[1]],
			$lines)], 201)['id'] ?? 0);
	$version = (int)($t->checkModule('read synthetic bill: ' . $label, $a, $inv, 'GET', $base . '/invoices/' . $id, null, 200)
		['invoice']['version'] ?? 0);
	$t->checkModule('classify synthetic bill: ' . $label, $a, $inv, 'PUT', $base . '/invoices/' . $id . '/category',
		['categoryId' => $category, 'expectedVersion' => $version], 200);
	if ($issue) {
		$t->checkModule('issue synthetic bill: ' . $label, $a, $inv, 'POST', $base . '/invoices/' . $id . '/issue', [], 200);
	}
	return $id;
};
$mdPay = static function (string $label, int $bill, string $date, int $minor) use ($t, $a, $inv, $base, $tag, $chart): void {
	$journalId = (int)($t->check('post synthetic payment of ' . $label, $a, 'POST', $base . '/journals',
		['debitId' => $chart['5000'], 'creditId' => $chart['1000'], 'amountMinor' => $minor, 'date' => $date,
			'memo' => 'Synthetic payment of ' . $label, 'externalKey' => 'lfcp:md-pay:' . str_replace(' ', '-', $label) . ':' . $tag],
		201)['id'] ?? 0);
	$t->checkModule('allocate the payment of ' . $label, $a, $inv, 'POST', $base . '/invoices/' . $bill . '/allocations',
		['journalId' => $journalId, 'bankAccountId' => $chart['1000'], 'amountMinor' => $minor], 201);
};
$ldOwn = $mdBill('own liquid discount', $mdContact, '2026-10-10', [['Synthetic discount', 30000]], $ldCat, true);
// A supplier's bill naming the member in a line; still a draft (the legacy read every status).
$ldPlan = $mdBill('health plan', $mdSupplier, '2026-10-11', [['Cooperado: Synthetic, CPF: ' . $mdCpf, 12345],
	['Synthetic administrative fee', 1000]], $ldCat, false);
$advPaid = $mdBill('paid advance', $mdContact, '2026-10-05', [['Synthetic advance', 50000]], $advCat, true);
$mdPay('paid advance', $advPaid, '2026-10-05', 50000);
$advOpen = $mdBill('unpaid advance', $mdContact, '2026-10-12', [['Synthetic advance', 7000]], $advCat, true);
$advIdle = $mdBill('advance of a member without production', (int)$company['id'], '2026-10-13',
	[['Synthetic advance', 2000]], $advCat, true);
$mdPay('advance of a member without production', $advIdle, '2026-10-13', 2000);
$advJournal = $journal('october 2026 advance', '2026-10-20', $chart['5000'], $chart['1000'], 20000, $advCat);
$mdCalc = $base . '/competences/2026-09/runs';
$t->checkModule('an advance journal without its member blocks', $a, $app, 'POST', $mdCalc, [], 201,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'blocked'
		&& array_map(static fn (array $b): string => $b['code'] . ':' . $b['reference'], $v['run']['blockers'] ?? [])
			=== ['deduction_without_member:advance:event:journal:' . $advJournal]);
$t->checkModule('the advance journal names the member', $a, $lc, 'PUT', $base . '/overrides',
	['entityKind' => 'event', 'entityKey' => 'journal:' . $advJournal, 'customerContactId' => $mdContact], 200);
$mdRun = $t->checkModule('liquid discounts and advances are deducted from the net only', $a, $app, 'POST', $mdCalc, [], 201,
	static function (array $v) use ($hasLine, $mdMember, $ldOwn, $ldPlan, $advPaid, $advOpen, $advIdle, $advJournal): bool {
		$m = array_column($v['members'] ?? [], null, 'memberId')[$mdMember] ?? [];
		$ind = array_column($v['indicators'] ?? [], 'value', 'key');
		$lines = array_column($v['lines'] ?? [], null, 'key');
		return ($v['run']['status'] ?? null) === 'calculated'
			&& ($m['liquidDiscountCents'] ?? null) === 30000 + 12345 && ($m['advancesCents'] ?? null) === 50000 + 20000
			&& ($m['otherDiscountsCents'] ?? null) === 112345 && ($m['capitalCents'] ?? null) === 0
			&& ($m['taxableCents'] ?? null) === ($m['grossCents'] ?? -1) && ($m['inssCents'] ?? 0) > 0
			&& ($m['netCents'] ?? null) === $m['grossCents'] - $m['inssCents'] - $m['irpfCents'] + $m['allowanceCents'] - 112345
			&& ($ind['liquid_discount_total'] ?? null) === '42345' && ($ind['advances_total'] ?? null) === '70000'
			&& $hasLine($v, 'liquid-discount:document:' . $ldOwn, 'liquid_discount')
			&& ($lines['liquid-discount:document:' . $ldPlan . ':1']['amountCents'] ?? null) === 12345
			&& ($lines['liquid-discount:document:' . $ldPlan . ':1']['memberId'] ?? null) === $mdMember
			&& !isset($lines['liquid-discount:document:' . $ldPlan . ':2'])
			&& $hasLine($v, 'advance:document:' . $advPaid, 'member_advance')
			&& $hasLine($v, 'advance:document:' . $advOpen, 'excluded', 'unpaid')
			&& $hasLine($v, 'advance:document:' . $advIdle, 'excluded', 'member_without_production')
			&& ($lines['advance:event:journal:' . $advJournal]['detail']['adjustments'][0]['source'] ?? null) === 'override'
			&& in_array('deduction_member_without_production:advance:document:' . $advIdle, array_map(static fn (array $w): string =>
				$w['code'] . ':' . $w['reference'], $v['run']['warnings'] ?? []), true);
	});
$mdRunId = (int)($mdRun['run']['id'] ?? 0);
$t->checkModule('the member statement lists the deductions apart from the work', $a, $app, 'GET',
	$runs . '/' . $mdRunId . '/members/' . $mdMember, null, 200,
	static fn (array $v): bool => count($v['work'] ?? []) === 1 && array_column($v['deductions'] ?? [], 'key') === [
		'liquid-discount:document:' . $ldOwn, 'liquid-discount:document:' . $ldPlan . ':1', 'advance:document:' . $advPaid,
		'advance:document:' . $advOpen, 'advance:event:journal:' . $advJournal]
		&& ($v['member']['advancesCents'] ?? null) === 70000 && isset($v['formulas']['liquid_discount']));
$t->checkModule('approve the month with deductions', $a, $app, 'POST', $runs . '/' . $mdRunId . '/approve', [], 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved');
$t->checkModule('a deduction read by the approved run is closed', $a, $lc, 'PUT', $base . '/overrides',
	['entityKind' => 'document', 'entityKey' => (string)$advPaid, 'treatment' => 'ignore'], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'competence_closed');
$mdPub = $t->checkModule('publish the month with deductions', $a, $app, 'POST', $runs . '/' . $mdRunId . '/publish', [], 201,
	static fn (array $v): bool => ($v['status'] ?? null) === 'published'
		&& ($v['bills'][0]['number'] ?? null) === 'PDC_' . $mdCpf . '-2026-10'
		&& ($v['bills'][0]['totalCents'] ?? null) === (array_column($mdRun['members'] ?? [], 'netCents', 'memberId')[$mdMember] ?? -1));
$t->checkModule('the PDC has one negative line per liquid discount and advance', $a, $inv, 'GET',
	$base . '/invoices/' . (int)($mdPub['bills'][0]['invoiceId'] ?? 0), null, 200,
	static function (array $r): bool {
		$negative = array_values(array_filter($r['lines'] ?? [], static fn (array $l): bool => $l['total_minor'] < 0
			|| $l['quantity'] < 0));
		$descriptions = array_column($negative, 'description');
		return count($negative) === 4
			&& str_starts_with($descriptions[0] ?? '', 'Desconto líquido - Número: LFCP-MD-OWN-LIQUID-DISCOUNT-')
			&& str_starts_with($descriptions[1] ?? '', 'Desconto líquido - Número: LFCP-MD-HEALTH-PLAN-')
			&& str_starts_with($descriptions[2] ?? '', 'Adiantamento - Número: LFCP-MD-PAID-ADVANCE-')
			&& str_starts_with($descriptions[3] ?? '', 'Adiantamento - Lançamento: ')
			&& !in_array('Descontos (adiantamentos, desconto líquido)', array_column($r['lines'] ?? [], 'description'), true);
	});
// Slice 9: valued production entries posted by a source app (production model valued_entries), in a workspace of
// its own; the settlement, publication and capital retention of the run are the usual ones (synthetic data only).
$veSpace = $t->check('create synthetic valued-production workspace', $a, 'POST', '/spaces',
	['name' => 'Synthetic valued production', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$veBase = '/spaces/' . (int)$veSpace['id'];
$veChart = [];
foreach ($t->check('read the valued workspace chart', $a, 'GET', $veBase . '/accounts', null, 200)['accounts'] ?? [] as $acc) {
	$veChart[(string)$acc['code']] = (int)$acc['id'];
}
$veContact = static fn (string $name, string $kind): int => (int)($t->check('valued workspace contact ' . $name, $a, 'POST',
	$veBase . '/contacts', ['name' => 'Synthetic ' . $name . ' ' . $tag, 'kind' => $kind], 201)['id'] ?? 0);
$veClientA = $veContact('client A', 'customer');
$veClientB = $veContact('client B', 'customer');
$vePerson = $veContact('valued member', 'vendor');
$veCompany = $veContact('valued member company', 'vendor');
$veSeed = (string)random_int(10000000, 99999999);
$veCpf = $checkDigits('7' . $veSeed);
$veCnpj = $checkDigits($veSeed . '0003');
$veMember = (int)($t->checkModule('valued workspace member (CPF)', $a, $app, 'POST', $veBase . '/members',
	['contactId' => $vePerson, 'taxId' => $veCpf, 'weight' => '1', 'contractedHours' => 160, 'activeFrom' => '2026-01',
		'dependents' => 1, 'capitalDeductionMinor' => 5000], 201)['member']['id'] ?? 0);
$veCnpjMember = (int)($t->checkModule('valued workspace member (CNPJ)', $a, $app, 'POST', $veBase . '/members',
	['contactId' => $veCompany, 'taxId' => $veCnpj, 'weight' => '1', 'contractedHours' => 160, 'activeFrom' => '2026-01',
		'dependents' => 0, 'capitalDeductionMinor' => 0], 201)['member']['id'] ?? 0);
$veEntries = $veBase . '/competences/2026-08/production-entries';
$veEntry = static fn (string $key, int $member, int $contact, int $cents, array $extra = []): array => $extra + [
	'externalKey' => $key, 'memberId' => $member, 'contactId' => $contact, 'units' => '1', 'unitsKind' => 'shifts',
	'amountCents' => $cents];
$veBatch = [
	$veEntry('shift-0001', $veMember, $veClientA, 900000, ['contractRef' => 'contract-A', 'evidenceRef' => 'check:0001']),
	$veEntry('shift-0002', $veMember, $veClientA, 250050, ['contractRef' => 'contract-A']),
	$veEntry('shift-0003', $veMember, $veClientB, 90000, ['units' => '6.00', 'unitsKind' => 'hours']),
	$veEntry('shift-0004', $veCnpjMember, $veClientB, 400000),
];
$t->checkModule('entries are refused while the model is the revenue distribution', $a, $app, 'POST', $veEntries,
	['source' => 'source-app', 'entries' => $veBatch], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'valued_entries_disabled');
$t->checkModule('settings default to the revenue distribution model', $a, $app, 'GET', $veBase . '/settings', null, 200,
	static fn (array $v): bool => ($v['productionModel'] ?? null) === 'revenue_distribution');
$t->checkModule('unknown production model refused', $a, $app, 'PUT', $veBase . '/settings', ['productionModel' => 'hours'], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_production_model');
$t->checkModule('choose the valued entries model', $a, $app, 'PUT', $veBase . '/settings', ['productionModel' => 'valued_entries'],
	200, static fn (array $v): bool => ($v['productionModel'] ?? null) === 'valued_entries');
$t->checkModule('an invalid entry refuses the whole post', $a, $app, 'POST', $veEntries,
	['source' => 'source-app', 'entries' => [$veBatch[0], $veEntry('bad key', $veMember, $veClientA, -1)]], 422,
	static fn (array $v): bool => ($v['error'] ?? null) === 'invalid_import'
		&& array_map(static fn (array $e): string => $e['row'] . ':' . $e['column'] . ':' . $e['code'], $v['errors'] ?? [])
			=== ['2:externalKey:invalid_external_key', '2:amountCents:invalid_amount']);
$t->checkModule('an unknown client contact refuses the post', $a, $app, 'POST', $veEntries,
	['source' => 'source-app', 'entries' => [$veEntry('x-1', $veMember, 99999999, 100)]], 422,
	static fn (array $v): bool => ($v['errors'][0]['code'] ?? null) === 'contact_not_found');
$t->checkModule('a member of another workspace is refused', $a, $app, 'POST', $veEntries,
	['source' => 'source-app', 'entries' => [$veEntry('x-2', $memberId, $veClientA, 100)]], 422,
	static fn (array $v): bool => ($v['errors'][0]['code'] ?? null) === 'member_not_found');
$t->checkModule('nothing was stored by the refused posts', $a, $app, 'GET', $veEntries, null, 200,
	static fn (array $v): bool => ($v['entryCount'] ?? null) === 0 && ($v['closed'] ?? null) === false);
$vePosted = $t->checkModule('post the valued entries of August', $a, $app, 'POST', $veEntries,
	['source' => 'source-app', 'entries' => $veBatch], 201,
	static fn (array $v): bool => ($v['inserted'] ?? null) === 4 && ($v['entryCount'] ?? null) === 4
		&& ($v['totalCents'] ?? null) === 1640050 && strlen((string)($v['batchHash'] ?? '')) === 64);
$t->checkModule('an identical replay changes nothing', $a, $app, 'POST', $veEntries,
	['source' => 'source-app', 'entries' => $veBatch], 200,
	static fn (array $v): bool => ($v['inserted'] ?? null) === 0 && ($v['unchanged'] ?? null) === 4
		&& ($v['batchHash'] ?? null) === ($vePosted['batchHash'] ?? false));
$veChanged = $veBatch;
$veChanged[1]['amountCents'] = 250051;
$t->checkModule('a different content for a stored key conflicts', $a, $app, 'POST', $veEntries,
	['source' => 'source-app', 'entries' => $veChanged], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'entry_conflict'
		&& ($v['errors'] ?? null) === [['row' => 2, 'column' => 'externalKey', 'code' => 'entry_conflict', 'reference' => 'shift-0002']]);
$t->checkModule('a stored key cannot move to another competence', $a, $app, 'POST', $veBase . '/competences/2026-09/production-entries',
	['source' => 'source-app', 'entries' => [$veBatch[0]], 'replace' => true], 409,
	static fn (array $v): bool => ($v['errors'][0]['code'] ?? null) === 'entry_in_other_competence');
$t->checkModule('another source adds its own entries', $a, $app, 'POST', $veEntries,
	['source' => 'other-app', 'entries' => [$veEntry('shift-0001', $veMember, $veClientA, 1)]], 201);
$t->checkModule('remove the other source', $a, $app, 'DELETE', $veEntries . '?source=other-app', null, 200,
	static fn (array $v): bool => ($v['removed'] ?? null) === 1);
$veList = $t->checkModule('the list totals per member and source', $a, $app, 'GET', $veEntries, null, 200,
	static fn (array $v): bool => ($v['entryCount'] ?? null) === 4 && ($v['totalCents'] ?? null) === 1640050
		&& array_column($v['members'] ?? [], 'amountCents', 'memberId') === [$veMember => 1240050, $veCnpjMember => 400000]
		&& array_column($v['sources'] ?? [], 'source') === ['source-app']);
$t->record('the listed entries are ordered by key, units canonical and references kept',
	array_column($veList['entries'] ?? [], 'externalKey') === ['shift-0001', 'shift-0002', 'shift-0003', 'shift-0004']
	&& ($veList['entries'][2]['units'] ?? null) === '6' && ($veList['entries'][0]['evidenceRef'] ?? null) === 'check:0001',
	'entries', ['entries' => $veList['entries'] ?? null]);
$t->checkModule('informational hours of the month', $a, $app, 'POST', $veBase . '/hours/2026-08/csv',
	['csv' => "member_id,customer_contact_id,competence,seconds\n$veMember,$veClientA,2026-08,36000\n"], 201);
$veRuns = $veBase . '/runs';
$veRun = $t->checkModule('calculate August from the valued entries', $a, $app, 'POST', $veBase . '/competences/2026-08/runs', [], 201,
	static function (array $v) use ($veMember, $veCnpjMember): bool {
		$ind = array_column($v['indicators'] ?? [], 'value', 'key');
		$members = array_column($v['members'] ?? [], null, 'memberId');
		$kinds = array_count_values(array_column($v['lines'] ?? [], 'kind'));
		return ($v['run']['status'] ?? null) === 'calculated' && ($v['run']['kernelVersion'] ?? null) === 'lfcp-valued-1'
			&& ($v['run']['revenueCompetence'] ?? null) === '2026-09'
			&& ($ind['valued_production_total'] ?? null) === '1640050' && ($ind['valued_entry_count'] ?? null) === '4'
			&& ($ind['valued_source_total:source-app'] ?? null) === '1640050' && ($ind['worked_seconds'] ?? null) === '36000'
			&& !isset($ind['administrative_fee']) && $kinds === ['valued_entry' => 4, 'work_info' => 1]
			&& ($members[$veMember]['productionCents'] ?? null) === 1240050
			&& ($members[$veMember]['inssCents'] ?? 0) > 0 && ($members[$veMember]['irpfCents'] ?? 0) > 0
			&& ($members[$veMember]['capitalCents'] ?? null) === 5000 && ($members[$veMember]['seconds'] ?? null) === 36000
			&& ($members[$veMember]['netCents'] ?? null) === $members[$veMember]['grossCents'] - $members[$veMember]['inssCents']
				- $members[$veMember]['irpfCents'] + $members[$veMember]['allowanceCents'] - 5000
			&& ($members[$veCnpjMember]['productionCents'] ?? null) === 400000
			&& ($members[$veCnpjMember]['netCents'] ?? null) === 400000;
	});
$veRunId = (int)($veRun['run']['id'] ?? 0);
$t->checkModule('the member statement sums the entries per client and contract', $a, $app, 'GET',
	$veRuns . '/' . $veRunId . '/members/' . $veMember, null, 200,
	static fn (array $v): bool => array_map(static fn (array $g): string => $g['contactId'] . ':' . ($g['contractRef'] ?? '-') . ':'
		. $g['unitsKind'] . ':' . $g['units'] . ':' . $g['amountCents'], $v['valued'] ?? [])
		=== [$veClientA . ':contract-A:shifts:2:1150050', $veClientB . ':-:hours:6:90000']);
$t->checkModule('same entries return the same run', $a, $app, 'POST', $veBase . '/competences/2026-08/runs', [], 200,
	static fn (array $v): bool => ($v['run']['id'] ?? null) === $veRunId);
$t->checkModule('an entry posted after the calculation', $a, $app, 'POST', $veEntries,
	['source' => 'source-app', 'entries' => [$veEntry('shift-0005', $veCnpjMember, $veClientA, 1000)]], 201);
$t->checkModule('changed entries refuse the approval', $a, $app, 'POST', $veRuns . '/' . $veRunId . '/approve', [], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'inputs_changed');
$t->checkModule('withdraw the late entry by replacing the batch', $a, $app, 'POST', $veEntries,
	['source' => 'source-app', 'entries' => $veBatch, 'replace' => true], 201,
	static fn (array $v): bool => ($v['removed'] ?? null) === 1 && ($v['unchanged'] ?? null) === 4);
$t->checkModule('approve the valued run', $a, $app, 'POST', $veRuns . '/' . $veRunId . '/approve', [], 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved');
$t->checkModule('the approved competence refuses new entries', $a, $app, 'POST', $veEntries,
	['source' => 'source-app', 'entries' => [$veEntry('shift-0006', $veMember, $veClientA, 1)]], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'competence_closed');
$t->checkModule('the approved competence refuses deletions', $a, $app, 'DELETE', $veEntries . '?source=source-app', null, 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'competence_closed');
$t->checkModule('an identical replay after the approval is answered', $a, $app, 'POST', $veEntries,
	['source' => 'source-app', 'entries' => $veBatch], 200, static fn (array $v): bool => ($v['unchanged'] ?? null) === 4);
// Publication and capital retention are unchanged on a valued run.
$veBillRoot = (int)($t->check('valued workspace bill parent category', $a, 'POST', $veBase . '/categories',
	['code' => 'LFVB' . strtoupper($tag), 'name' => 'Synthetic valued payables ' . $tag, 'kind' => 'expense',
		'accountId' => $veChart['5000']], 201)['id'] ?? 0);
$veLeaf = static fn (string $code, string $name): int => (int)($t->check('valued workspace ' . $name . ' category', $a, 'POST',
	$veBase . '/categories', ['code' => $code . strtoupper($tag), 'name' => 'Synthetic valued ' . $name . ' ' . $tag,
		'kind' => 'expense', 'parentId' => $veBillRoot], 201)['id'] ?? 0);
$t->checkModule('valued workspace publication settings', $a, $app, 'PUT', $veBase . '/settings/publication',
	['inssContactId' => $veContact('INSS authority', 'vendor'), 'irpfContactId' => $veContact('IRPF authority', 'vendor'),
		'productionCategoryId' => $veLeaf('LFVP', 'production'), 'frraCategoryId' => $veLeaf('LFVF', 'reserve'),
		'taxCategoryId' => $veLeaf('LFVT', 'tax')], 200);
$t->checkModule('publish the valued run as bills', $a, $app, 'POST', $veRuns . '/' . $veRunId . '/publish', [], 201,
	static fn (array $v): bool => ($v['status'] ?? null) === 'published'
		&& in_array('PDC_' . $veCpf . '-2026-09', array_column($v['bills'] ?? [], 'number'), true)
		&& in_array('PDC_' . $veCnpj . '-2026-09', array_column($v['bills'] ?? [], 'number'), true)
		&& in_array('inss', array_column($v['bills'] ?? [], 'kind'), true));
$veCapAccount = static fn (string $code, string $name, string $class): int => (int)($t->check('valued workspace account ' . $code,
	$a, 'POST', $veBase . '/accounts', ['code' => $code . substr($tag, 0, 4), 'name' => $name . ' ' . $tag, 'class' => $class,
		'isBank' => false], 201)['id'] ?? 0);
$t->checkModule('valued workspace retention accounts', $a, $app, 'PUT', $veBase . '/settings/capital-retention',
	['debitAccountId' => $veCapAccount('2820', 'Synthetic valued payroll to regularise', 'liability'),
		'creditAccountId' => $veCapAccount('3820', 'Synthetic valued retained capital', 'equity')], 200);
$t->checkModule('retain the capital of the valued run', $a, $app, 'POST', $veRuns . '/' . $veRunId . '/capital-retention', [], 201,
	static fn (array $v): bool => ($v['status'] ?? null) === 'posted' && ($v['totalCents'] ?? null) === 5000
		&& array_column($v['entries'] ?? [], 'capitalCents', 'memberId') === [$veMember => 5000]
		&& ($v['entries'][0]['date'] ?? null) === '2026-08-31');

// Slice 10: annual FRRA settlement (legacy applyAnnualFrra). In a workspace of its own (valued entries model, FRRA
// paid in December), the monthly runs of July to September are approved and published (one FRRA bill each), June
// is an imported closing with its FRRA; October, paid in December, releases the year's reserve inside the taxed
// production bill and counts the published FRRA bills as paid (synthetic data only).
$afSpace = $t->check('create synthetic FRRA settlement workspace', $a, 'POST', '/spaces',
	['name' => 'Synthetic FRRA settlement', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$afBase = '/spaces/' . (int)$afSpace['id'];
$afChart = [];
foreach ($t->check('read the FRRA workspace chart', $a, 'GET', $afBase . '/accounts', null, 200)['accounts'] ?? [] as $acc) {
	$afChart[(string)$acc['code']] = (int)$acc['id'];
}
$afContact = static fn (string $name, string $kind): int => (int)($t->check('FRRA workspace contact ' . $name, $a, 'POST',
	$afBase . '/contacts', ['name' => 'Synthetic ' . $name . ' ' . $tag, 'kind' => $kind], 201)['id'] ?? 0);
$afClient = $afContact('client', 'customer');
$afSeed = (string)random_int(10000000, 99999999);
$afCpf = $checkDigits('6' . $afSeed);
$afCnpj = $checkDigits($afSeed . '0004');
$afMember = (int)($t->checkModule('FRRA workspace member (CPF)', $a, $app, 'POST', $afBase . '/members',
	['contactId' => $afContact('reserve member', 'vendor'), 'taxId' => $afCpf, 'weight' => '1', 'contractedHours' => 160,
		'activeFrom' => '2026-01', 'dependents' => 0, 'capitalDeductionMinor' => 0], 201)['member']['id'] ?? 0);
$afCompany = (int)($t->checkModule('FRRA workspace member (CNPJ)', $a, $app, 'POST', $afBase . '/members',
	['contactId' => $afContact('reserve company', 'vendor'), 'taxId' => $afCnpj, 'weight' => '1', 'contractedHours' => 160,
		'activeFrom' => '2026-01', 'dependents' => 0, 'capitalDeductionMinor' => 0], 201)['member']['id'] ?? 0);
$t->checkModule('FRRA workspace valued entries model', $a, $app, 'PUT', $afBase . '/settings',
	['productionModel' => 'valued_entries'], 200);
$afBillRoot = (int)($t->check('FRRA workspace bill parent category', $a, 'POST', $afBase . '/categories',
	['code' => 'LFAB' . strtoupper($tag), 'name' => 'Synthetic settlement payables ' . $tag, 'kind' => 'expense',
		'accountId' => $afChart['5000']], 201)['id'] ?? 0);
$afLeaf = static fn (string $code, string $name): int => (int)($t->check('FRRA workspace ' . $name . ' category', $a, 'POST',
	$afBase . '/categories', ['code' => $code . strtoupper($tag), 'name' => 'Synthetic settlement ' . $name . ' ' . $tag,
		'kind' => 'expense', 'parentId' => $afBillRoot], 201)['id'] ?? 0);
$t->checkModule('FRRA workspace publication settings (FRRA paid in December)', $a, $app, 'PUT', $afBase . '/settings/publication',
	['inssContactId' => $afContact('INSS authority', 'vendor'), 'irpfContactId' => $afContact('IRPF authority', 'vendor'),
		'productionCategoryId' => $afLeaf('LFAP', 'production'), 'frraCategoryId' => $afLeaf('LFAF', 'reserve'),
		'taxCategoryId' => $afLeaf('LFAT', 'tax'), 'frraPaymentMonth' => 12], 200,
	static fn (array $v): bool => ($v['frraPaymentMonth'] ?? null) === 12);
$t->checkModule('June closed elsewhere with its FRRA reserve', $a, $app, 'POST', $afBase . '/closings/import',
	['source' => 'coop-na-mao', 'closings' => [['competence' => '2026-06', 'members' => [
		['memberId' => $afMember, 'hours' => '40', 'production' => '3000', 'net' => '2500', 'frra' => '250']]]]], 201,
	static fn (array $v): bool => ($v['closings'][0]['status'] ?? null) === 'approved');
$afRuns = $afBase . '/runs';
$afMonth = static function (string $worked, array $amounts, bool $publish) use ($t, $a, $app, $afBase, $afRuns, $afClient): int {
	$entries = [];
	foreach ($amounts as $member => $cents) {
		$entries[] = ['externalKey' => 'af-' . $worked . '-' . $member, 'memberId' => $member, 'contactId' => $afClient,
			'units' => '1', 'unitsKind' => 'shifts', 'amountCents' => $cents];
	}
	$t->checkModule('valued entries of ' . $worked, $a, $app, 'POST', $afBase . '/competences/' . $worked . '/production-entries',
		['source' => 'source-app', 'entries' => $entries], 201);
	$run = $t->checkModule('calculate ' . $worked, $a, $app, 'POST', $afBase . '/competences/' . $worked . '/runs', [], 201,
		static fn (array $v): bool => ($v['run']['status'] ?? null) === 'calculated');
	$id = (int)($run['run']['id'] ?? 0);
	$t->checkModule('approve ' . $worked, $a, $app, 'POST', $afRuns . '/' . $id . '/approve', [], 200,
		static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved');
	if ($publish) {
		$t->checkModule('publish ' . $worked . ' with its FRRA bill', $a, $app, 'POST', $afRuns . '/' . $id . '/publish', [], 201,
			static fn (array $v): bool => ($v['status'] ?? null) === 'published'
				&& in_array('frra', array_column($v['bills'] ?? [], 'kind'), true));
	}
	return $id;
};
$afJuly = $afMonth('2026-07', [$afMember => 1200000, $afCompany => 100000], true);
$afMonth('2026-08', [$afMember => 600000], true);
$afSeptember = $afMonth('2026-09', [$afMember => 360000], false);
$t->checkModule('valued entries of October, the settlement month', $a, $app, 'POST',
	$afBase . '/competences/2026-10/production-entries', ['source' => 'source-app', 'entries' => [
		['externalKey' => 'af-2026-10-1', 'memberId' => $afMember, 'contactId' => $afClient, 'units' => '1',
			'unitsKind' => 'shifts', 'amountCents' => 1200000],
		['externalKey' => 'af-2026-10-2', 'memberId' => $afCompany, 'contactId' => $afClient, 'units' => '1',
			'unitsKind' => 'shifts', 'amountCents' => 100000]]], 201);
$afSettlement = $t->checkModule('October releases the year\'s FRRA reserve, taxed in December', $a, $app, 'POST',
	$afBase . '/competences/2026-10/runs', [], 201, static function (array $v) use ($afMember, $afCompany): bool {
		$m = array_column($v['members'] ?? [], null, 'memberId');
		$cpf = $m[$afMember] ?? [];
		$release = array_values(array_filter($v['lines'] ?? [], static fn (array $l): bool => $l['kind'] === 'frra_release'));
		$warnings = array_map(static fn (array $w): string => $w['code'] . ':' . $w['reference'], $v['run']['warnings'] ?? []);
		return ($v['run']['status'] ?? null) === 'calculated'
			&& array_map(static fn (array $l): string => $l['detail']['competence'] . ':' . $l['detail']['source'] . ':'
				. $l['amountCents'], $release) === ['2026-06:imported:25000', '2026-07:calculated:100000',
				'2026-08:calculated:50000', '2026-09:calculated:30000']
			&& ($cpf['frraCents'] ?? null) === 100000 && ($cpf['annualFrraCents'] ?? null) === 305000
			&& ($cpf['grossCents'] ?? null) === 1200000 - 240000 - 100000
			&& ($cpf['taxableCents'] ?? null) === $cpf['grossCents'] + 305000
			&& [$cpf['taxYear'] ?? null, $cpf['taxMonth'] ?? null] === [2026, 12]
			&& ($cpf['netCents'] ?? null) === $cpf['grossCents'] + 305000 - $cpf['inssCents'] - $cpf['irpfCents'] + 240000
			&& array_key_exists('annualFrraCents', $m[$afCompany] ?? []) && $m[$afCompany]['annualFrraCents'] === null && ($m[$afCompany]['netCents'] ?? null) === 100000
			&& (array_column($v['indicators'] ?? [], 'value', 'key')['frra_release_total'] ?? null) === '305000'
			&& in_array('frra_source_missing:2025-11', $warnings, true) && in_array('frra_source_missing:2026-05', $warnings, true)
			&& !in_array('frra_source_missing:2026-06', $warnings, true);
	});
$afSettlementId = (int)($afSettlement['run']['id'] ?? 0);
$afCpfStatement = array_column($afSettlement['members'] ?? [], null, 'memberId')[$afMember] ?? [];
$t->checkModule('approve the settlement month', $a, $app, 'POST', $afRuns . '/' . $afSettlementId . '/approve', [], 200,
	static fn (array $v): bool => ($v['run']['status'] ?? null) === 'approved');
$t->checkModule('the settlement waits for the FRRA bill of every earlier month', $a, $app, 'POST',
	$afRuns . '/' . $afSettlementId . '/publish', [], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'frra_source_not_published');
$t->checkModule('publish September', $a, $app, 'POST', $afRuns . '/' . $afSeptember . '/publish', [], 201);
$t->checkModule('publish the settlement: the release is in the production bill, the FRRA bills count as paid', $a, $app,
	'POST', $afRuns . '/' . $afSettlementId . '/publish', [], 201,
	static function (array $v) use ($afCpf, $afCpfStatement): bool {
		$bills = array_column($v['bills'] ?? [], null, 'number');
		$pdc = $bills['PDC_' . $afCpf . '-2026-11'] ?? [];
		return ($v['status'] ?? null) === 'published'
			&& array_column($v['bills'] ?? [], 'kind') === ['production', 'production', 'inss', 'irpf']
			&& ($pdc['totalCents'] ?? null) === ($afCpfStatement['netCents'] ?? 0) - 100000 - 50000 - 30000
			&& ($pdc['withheldCents'] ?? null) === ($afCpfStatement['inssCents'] ?? 0) + ($afCpfStatement['irpfCents'] ?? 0);
	});
$t->checkModule('a month whose FRRA bill the settlement counts as paid cannot be unpublished', $a, $app, 'POST',
	$afRuns . '/' . $afJuly . '/unpublish', ['reason' => 'Synthetic redo'], 409,
	static fn (array $v): bool => ($v['error'] ?? null) === 'frra_year_settled');
$t->finish();
