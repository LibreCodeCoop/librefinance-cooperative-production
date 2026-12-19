<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
// Regenerates tests/fixtures/settlement-legacy-v1.json from the LEGACY
// producao-cooperativista `Values` class, on synthetic members only.
// Usage: php tools/generate-legacy-settlement-vectors.php <legacy checkout> > tests/fixtures/settlement-legacy-v1.json
// The legacy facade uses PHP 8.4 syntax, so a PHP 8.3 runtime loads a patched copy.
$legacy = $argv[1] ?? throw new InvalidArgumentException('legacy checkout path required');
require __DIR__ . '/../vendor/autoload.php';
require $legacy . '/akaunting-module/Domain/Calculation/DecimalAllocation.php';
$facade = (string)file_get_contents($legacy . '/src/Service/Calculation/DecimalAllocation.php');
$facade = str_replace('return new PortableDecimalAllocation()->allocate', 'return (new PortableDecimalAllocation())->allocate', $facade);
$patched = tempnam(sys_get_temp_dir(), 'lfcp-facade');
file_put_contents($patched, $facade);
require $patched;
unlink($patched);
eval('namespace App\Service; class Cooperado { public function __construct(public string $tax, public int $deps) {}
 public function getTaxNumber(): string { return $this->tax; } public function getDependentes(): int { return $this->deps; }
 public function getAkauntingContactId(): int { return 1; } public function getWeight(): float { return 1.0; } public function getName(): string { return "x"; } }');
require $legacy . '/src/Service/Akaunting/Document/Values.php';

use App\Service\Akaunting\Document\Values;

mt_srand(20261219);
$cases = [];
for ($i = 0; $i < 400; $i++) {
	$cpf = mt_rand(0, 4) !== 0;
	$tax = $cpf ? sprintf('%011d', mt_rand(1, 99999999)) : sprintf('%014d', mt_rand(1, 99999999));
	$deps = mt_rand(0, 3);
	$year = [2024, 2025, 2026][mt_rand(0, 2)];
	$month = mt_rand(1, 12);
	$base = mt_rand(0, 3) === 0 ? mt_rand(0, 300000) : mt_rand(300000, 3500000);
	$discount = mt_rand(0, 2) === 0 ? mt_rand(1, 90000) : 0;
	$advances = [];
	for ($a = mt_rand(0, 2); $a > 0; $a--) {
		$advances[] = mt_rand(100, 150000);
	}
	$annual = mt_rand(0, 5) === 0 ? mt_rand(10000, 2000000) : 0;
	$capital = $annual && mt_rand(0, 1) ? mt_rand(100, 50000) : 0;
	$payYear = $annual ? min(2026, $year + mt_rand(0, 1)) : null;
	$payMonth = $annual ? mt_rand(1, 12) : null;
	$v = new Values($year, $month, new App\Service\Cooperado($tax, $deps));
	$v->setBaseProducao($base / 100);
	$v->setLiquidDiscount($discount / 100);
	$v->setAdiantamento(array_map(fn ($c) => ['amount' => $c / 100], $advances));
	if ($annual) {
		$v->applyAnnualFrra($annual / 100, $capital / 100, new DateTime(sprintf('%04d-%02d-10', $payYear, $payMonth)), 'rev');
	}
	$r = $v->toArray();
	$c = fn ($x) => (int)round($x * 100);
	$cases[] = [
		'input' => compact('tax', 'deps', 'year', 'month', 'base', 'discount', 'advances', 'annual', 'capital', 'payYear', 'payMonth'),
		'expected' => [
			'frra' => $c($r['frra']), 'allowance' => $c($r['auxilio']), 'gross' => $c($r['bruto']),
			'inss' => $c($r['inss']), 'irpf_base' => $c($r['base_irpf']), 'irpf' => $c($r['irpf']), 'net' => $c($r['liquido']),
		],
	];
}
echo json_encode(['schema_version' => 1, 'source' => 'LibreCodeCoop/producao-cooperativista src/Service/Akaunting/Document/Values.php', 'source_revision' => trim((string)shell_exec('git -C ' . escapeshellarg($legacy) . ' rev-parse HEAD')), 'meaning' => 'Synthetic members computed by the legacy Values class; characterization of observed behavior, not approval of financial policy', 'cases' => $cases], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
