<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# LibreFinance Cooperative Production

Optional [LibreFinance](https://github.com/LibreCodeCoop/librefinance) extension for worker cooperatives: it calculates the monthly cooperative production (produção cooperativista) from paid receipts, costs and worked hours, keeps the calculation memory and prepares each member's withdrawal.

It replaces the LibreCode [`producao-cooperativista`](https://github.com/LibreCodeCoop/producao-cooperativista) ETL with the same economic rules, now reading and writing LibreFinance data instead of Akaunting.

**Development preview.** This version contains the exact calculation kernel and registers the module; it does not read workspace data or publish documents yet.

## What is calculated

See [docs/CALCULATION.md](docs/CALCULATION.md) for every rule and formula:

- administrative fee `max(D, min(A × P/100, 2D))`, customer costs per customer, production base per receipt;
- distribution by weighted hours with largest-remainder cents, fixed-discount customers, general income and under-worked contracts;
- month surplus and its distribution;
- each member's withdrawal: FRRA, allowance, gross, INSS, IRPF, discounts, advances and net.

## Requirements

Nextcloud 35–36, PHP 8.3–8.5 with `bcmath`, and the LibreFinance core app.

## Development

```sh
composer install
composer run lint
composer run test:unit
```

The unit suite includes the legacy golden vectors (`tests/fixtures/calculation-v1.json`) and 400 member statements computed by the legacy `Values` class (`tests/fixtures/settlement-legacy-v1.json`, regenerated with `tools/generate-legacy-settlement-vectors.php`). Expected values are never edited by hand.

`tests/integration.php` runs inside an installed Nextcloud with the LibreFinance core next to this app.
