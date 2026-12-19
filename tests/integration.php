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
$t->checkModule('register CNPJ member', $a, $app, 'POST', $base . '/members',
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
$t->checkModule('unknown member', $a, $app, 'GET', $base . '/members/99999999', null, 404);
$t->checkModule('unknown workspace', $a, $app, 'GET', '/spaces/99999999/members', null, 404);
$t->checkModule('non-member user cannot see the workspace', $b, $app, 'GET', $base . '/settings', null, 404);
$t->check('grant B viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer cannot read members', $b, $app, 'GET', $base . '/members', null, 403);
$t->checkModule('viewer cannot read settings', $b, $app, 'GET', $base . '/settings', null, 403);
$t->checkModule('viewer cannot change settings', $b, $app, 'PUT', $base . '/settings', $settings, 403);
$t->checkModule('viewer cannot add versions', $b, $app, 'POST', $member . '/versions',
	['effectiveFrom' => '2026-12', 'weight' => '1', 'contractedHours' => 1, 'activeFrom' => '2026-01'], 403);
$t->check('grant B operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->checkModule('operator cannot read member pay terms', $b, $app, 'GET', $member, null, 403);
$t->check('grant B manager', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$t->checkModule('manager can read members', $b, $app, 'GET', $member . '/competences/2026-06', null, 200);
$t->check('disable cooperative production', $a, 'PUT', $base . '/modules/' . $app, ['enabled' => false], 200);
$t->checkModule('disabled module denies access', $a, $app, 'GET', $base . '/members', null, 403);
$t->check('reactivate cooperative production', $a, 'PUT', $base . '/modules/' . $app, ['enabled' => true], 200);
$t->finish();
