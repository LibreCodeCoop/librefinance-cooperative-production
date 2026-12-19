<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# LibreFinance Cooperative Production

Optional [LibreFinance](https://github.com/LibreCodeCoop/librefinance) extension for worker cooperatives: it calculates the monthly cooperative production (produção cooperativista) from paid receipts, costs and worked hours, keeps the calculation memory and prepares each member's withdrawal.

It replaces the LibreCode [`producao-cooperativista`](https://github.com/LibreCodeCoop/producao-cooperativista) ETL with the same economic rules, now reading and writing LibreFinance data instead of Akaunting.

**Development preview.** This version contains the exact calculation kernel, the module settings and the cooperative members; it does not read workspace financial data or publish documents yet.

## What is calculated

See [docs/CALCULATION.md](docs/CALCULATION.md) for every rule and formula:

- administrative fee `max(D, min(A × P/100, 2D))`, customer costs per customer, production base per receipt;
- distribution by weighted hours with largest-remainder cents, fixed-discount customers, general income and under-worked contracts;
- month surplus and its distribution;
- each member's withdrawal: FRRA, allowance, gross, INSS, IRPF, discounts, advances and net.

## Settings and members

The module requires the workspace **manager** role (declared in its `ModuleDescriptor`, enforced by the core gate on every route): members' terms and the production memory reveal each member's pay, so viewers, auditors and operators get 403.

JSON API under `/apps/librefinance_coop_production/api/spaces/{spaceId}` ([openapi.json](openapi.json)):

| Route | Purpose |
| --- | --- |
| `GET`, `PUT /settings` | Reference percent (25), fee cap multiplier (2), hours per day (8), FRRA divisor (12), allowance percent (20), internal customer contacts, production categories, payment day. `PUT` replaces all settings; omitted fields take the defaults |
| `GET /members[?competence=YYYY-MM]` | Members with the terms valid in the competence (or the latest terms) |
| `POST /members` | Register a member linked to an active LibreFinance contact, with CPF or numeric/alphanumeric CNPJ (check digits verified) and its first terms |
| `GET /members/{memberId}` | Member and the full history of its terms |
| `POST /members/{memberId}/versions` | New terms effective from a competence after every existing version (append-only) |
| `GET /members/{memberId}/competences/{YYYY-MM}` | Terms valid in a competence and whether the membership covers it |

Terms: dependents, weight (decimal string), contracted hours per month, active from/through competence and a fixed capital deduction in minor units. Data lives in the module's `lfcp_*` tables only.

## Requirements

Nextcloud 35–36, PHP 8.3–8.5 with `bcmath`, and the LibreFinance core app.

## Development

```sh
composer install
composer run lint
composer run test:unit
composer install --working-dir=vendor-bin/openapi-extractor
composer run openapi        # regenerate openapi.json with the official extractor
composer run openapi:check  # fail when openapi.json is stale
```

The unit suite includes the legacy golden vectors (`tests/fixtures/calculation-v1.json`) and 400 member statements computed by the legacy `Values` class (`tests/fixtures/settlement-legacy-v1.json`, regenerated with `tools/generate-legacy-settlement-vectors.php`). Expected values are never edited by hand.

`tests/integration.php` runs inside an installed Nextcloud with the LibreFinance core next to this app.
