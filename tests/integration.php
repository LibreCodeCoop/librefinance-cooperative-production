<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
// Installed-Nextcloud regression suite: run from apps/librefinance_cooperative_production
// with LibreFinance core installed next to it. Synthetic data only.
if (!defined('OC_CONSOLE')) {
	define('OC_CONSOLE', 1);
}
require_once dirname(__DIR__, 3) . '/lib/base.php';
require_once dirname(__DIR__, 2) . '/librefinance/tests/integration/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$app = 'librefinance_cooperative_production';
$space = $t->check('create synthetic cooperative workspace', $a, 'POST', '/spaces',
	['name' => 'Synthetic cooperative production', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$t->check('discover cooperative production module', $a, 'GET', $base . '/modules', null, 200,
	static fn (array $v): bool => count(array_filter($v['modules'] ?? [],
		static fn (array $m): bool => ($m['id'] ?? null) === $app)) === 1);
$t->finish();
