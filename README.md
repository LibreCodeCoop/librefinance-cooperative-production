<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# LibreFinance Cooperative Production

Optional [LibreFinance](https://github.com/LibreCodeCoop/librefinance) extension for worker cooperatives: it calculates the monthly cooperative production (produção cooperativista) from paid receipts, costs and worked hours, keeps the calculation memory and prepares each member's withdrawal.

It replaces the LibreCode [`producao-cooperativista`](https://github.com/LibreCodeCoop/producao-cooperativista) ETL with the same economic rules, now reading and writing LibreFinance data instead of Akaunting.

**Development preview.** This version is the core of the cooperative production: the module settings, the cooperative members, the worked hours (CSV import, and Kimai through the Kimai connector app), the production runs with their calculation memory read from the workspace's LibreFinance data, the import of historical closings, the valued production entries posted by a source app ([docs/PRODUCTION-ENTRIES.md](docs/PRODUCTION-ENTRIES.md)), the API through which other apps add production models ([docs/PROVIDERS.md](docs/PROVIDERS.md)), and the publication of approved runs as LibreFinance bills ([docs/PUBLICATION.md](docs/PUBLICATION.md)).

The production models come from apps: the module provides `valued_entries`; LibreCode's revenue distribution (`revenue_distribution`, the legacy kernel, entry overrides, sector contacts and the legacy time tracker rules) is the app [`librefinance_coop_librecode`](https://github.com/LibreCodeCoop/librefinance-coop-librecode), and the Kimai hours source is the app [`librefinance_kimai`](https://github.com/LibreCodeCoop/librefinance-kimai). Without the LibreCode app a workspace using `revenue_distribution` gets blocked runs (`production_model_unavailable`) and the setup check warns.

## What is calculated

See [docs/CALCULATION.md](docs/CALCULATION.md) for every rule and formula (the revenue distribution is calculated by the LibreCode app):

- administrative fee `max(D, min(A × P/100, 2D))`, customer costs per customer, production base per receipt;
- distribution by weighted hours with largest-remainder cents, fixed-discount customers, general income and under-worked contracts;
- month surplus and its distribution;
- each member's withdrawal: FRRA, allowance, gross, INSS, IRPF, discounts, advances and net.

## Settings and members

The module requires the workspace **manager** role (declared in its `ModuleDescriptor`, enforced by the core gate on every route): members' terms and the production memory reveal each member's pay, so viewers, auditors and operators get 403.

JSON API under `/apps/librefinance_coop_production/api/spaces/{spaceId}` ([openapi.json](openapi.json)):

| Route | Purpose |
| --- | --- |
| `GET`, `PUT /settings` | Reference percent (25), fee cap multiplier (2), hours per day (8), FRRA divisor (12), allowance percent (20), internal customer contacts, production categories, payment day, the category roles (customer costs, internal expenses, surplus, capital, liquid discount, member advance; each the root of a subtree) and the production model (`revenue_distribution`, default, or `valued_entries`). `PUT` replaces all settings; omitted fields take the defaults |
| `GET /members[?competence=YYYY-MM]` | Members with the terms valid in the competence (or the latest terms) |
| `POST /members` | Register a member linked to an active LibreFinance contact, with CPF or numeric/alphanumeric CNPJ (check digits verified) and its first terms; optionally (`userId`) linked to an existing Nextcloud account |
| `PUT /members/{memberId}/user` | Link the member to an existing Nextcloud account (`userId`, at most one member per account in a workspace: `409 member_user_conflict`; unknown account: `404 user_not_found`), or remove the link (`userId` null or empty) |
| `GET /members/{memberId}` | Member and the full history of its terms |
| `POST /members/{memberId}/versions` | New terms effective from a competence after every existing version (append-only) |
| `GET /members/{memberId}/competences/{YYYY-MM}` | Terms valid in a competence and whether the membership covers it |

Terms: dependents, weight (decimal string), contracted hours per month, active from/through competence and a fixed capital deduction in minor units. Data lives in the module's `lfcp_*` tables only.

## Worked hours

Hours are stored per competence, member and customer contact in seconds, with the source (`csv` or `kimai`) and the import batch. An import validates every row first and refuses the whole competence on any error (`422 {error: invalid_import, errors: [{row, column, code, reference?}]}`); a successful import replaces the competence's rows of the same source only. Imports and contract changes call `HoursService::isCompetenceClosed()`, which returns false until production runs exist.

| Route | Purpose |
| --- | --- |
| `GET /hours/{YYYY-MM}` | Totals per member and per customer, rows per source, current batch per source and contracted seconds per customer |
| `POST /hours/{YYYY-MM}/csv` | CSV as `csv` text (JSON) or multipart `file`: `member_id` or `member_tax_id`; `customer_contact_id` or `customer_ref`; `date` or `competence`; `seconds` or `duration` (`h:mm[:ss]`); `,` `;` or tab |
| `POST /hours/{YYYY-MM}/kimai` | Import the month's hours through the `kimai` hours source of the Kimai connector app (`422 hours_source_unavailable` without it) and, with `contracted` (default), the contracts the time tracker rules derive |
| `PUT /hours/{YYYY-MM}/contracted` | Manual contracted seconds per customer (take precedence over Kimai budgets; the Kimai-derived contract is kept and applies again when the manual one is removed) |
| `GET`, `PUT /customer-mappings`, `DELETE /customer-mappings/{id}` | CSV customer reference → active LibreFinance contact (Kimai customers are mapped in the Kimai connector app: `409 kimai_managed_by_connector`) |

Which Kimai entries count follows the workspace's time tracker rules (`TimeTrackerPolicy`, registered by the LibreCode app with the legacy ETL rules, see [docs/CALCULATION.md](docs/CALCULATION.md#worked-and-contracted-hours-kimai); without it every entry counts and no contract is derived): external customers' hours count only on projects with a time budget that are active in the month, internal customers' on every project; the contract of a project is the greatest of its worked time, its budget and its customer's budget, and a customer takes the contract of its first legacy row. Kimai's `budgetType` is ignored, as in the legacy.

## Production runs

A run calculates one worked competence from the revenue month's LibreFinance data (read-only `FinanceApi`: cash events, documents, categories), the overrides, the member terms and the hours; see [docs/CALCULATION.md](docs/CALCULATION.md#inputs-from-librefinance). Statuses: `calculated`, `blocked` (reason codes, no results), `approved` (immutable, closes the competence's hours), `superseded`.

| Route | Purpose |
| --- | --- |
| `POST /competences/{YYYY-MM}/runs` | Calculate; same inputs as an existing run return it (`200`), otherwise a new run (`201`) |
| `GET /runs[?competence=YYYY-MM]` | Runs, newest first |
| `GET /runs/{runId}` | Full calculation memory: indicators with formulas, input lines with their core ids, member statements |
| `GET /runs/{runId}/members/{memberId}` | One member's statement (hours, production, FRRA, allowance, gross, INSS, IRPF, discounts, net) |
| `POST /runs/{runId}/approve` | Approve (inputs re-checked; `supersede: true` to replace an approved run) |
| `POST /closings/import` | Import closings of another system as approved runs; `replace: true` replaces an imported closing without active capital retention ([docs/HISTORICAL-CLOSINGS.md](docs/HISTORICAL-CLOSINGS.md#replacing-an-imported-closing)) |

The entry overrides and the sector contacts of the revenue distribution are routes of the LibreCode app (`/apps/librefinance_coop_librecode/api/spaces/{spaceId}/overrides`, `/sector-contacts`).

## Valued production entries

For cooperatives that pay each member the work validated in the month at a contract price, whatever the clients paid: with the production model `valued_entries`, a source app posts the valued entries of the worked month and a run settles each member's sum of entries (capital deduction, INSS, IRPF, FRRA, allowance) without reading revenue. See [docs/PRODUCTION-ENTRIES.md](docs/PRODUCTION-ENTRIES.md) and [docs/CALCULATION.md](docs/CALCULATION.md#valued-production-entries-model).

| Route | Purpose |
| --- | --- |
| `POST /competences/{YYYY-MM}/production-entries` | `{source, entries: [{externalKey, memberId, contactId, contractRef?, units, unitsKind, amountCents, evidenceRef?}], replace?}`: all or nothing, idempotent per `(source, externalKey)` (`201`, identical replay `200`, different content `409 entry_conflict` unless `replace` replaces the competence's batch of the source); refused once the competence is approved (`409 competence_closed`) |
| `GET /competences/{YYYY-MM}/production-entries[?source=]` | Entries with totals per member and per source |
| `DELETE /competences/{YYYY-MM}/production-entries?source=` | Remove a source's entries of an open competence |

## Publication

| Route | Purpose |
| --- | --- |
| `GET`, `PUT /settings/publication` | Government contacts (INSS, IRPF), leaf expense categories of the production, FRRA and tax bills, payment business days (5), FRRA month (12), country (`BR`) and number prefixes (`PDC_`, `FRRA_`, `INSS_`, `IRRF_`) |
| `POST /runs/{runId}/publish` | Publish an approved calculated run as bills, idempotently (`201`, then `200`) |
| `POST /runs/{runId}/unpublish` | Void its unpaid bills (`reason` required); a later publication uses the next revision (`-R2` numbers) |
| `GET /runs/{runId}/publication` | The run's publications and their bills |
| `GET /runs/{runId}/payment-batch/preview` | Each member's open production bill of the published run and its payment destination (masked) |
| `POST /runs/{runId}/payment-batch` | Create a **draft** LibreFinance payment batch that pays those bills (`201`, then `200` with the same batch) |

The payment batch is only a draft: it is submitted and approved on LibreFinance's payments screen (Finanças > Pagamentos) under the workspace's approval rule, and it needs `FinanceApi::createPaymentBatchFromPayables` and `payeeDestinationStatus` (LibreFinance 0.18.64 or later). See [docs/PUBLICATION.md](docs/PUBLICATION.md) for the bills, numbering, dates, recovery and deviations from the legacy publisher. Publication needs the core bill API (`FinanceApi::createModuleBills`, `voidModuleBills`); with an older core it answers `422 core_bill_api_unavailable`.

## Capital retention

| Route | Purpose |
| --- | --- |
| `GET`, `PUT /settings/capital-retention` | Accounts debited (`debitAccountId`) and credited (`creditAccountId`) with each member's retained capital; independent of `/settings`, so a workspace that only imports historical closings can configure them |
| `POST /runs/{runId}/capital-retention` | Post one journal per member with retained capital of an approved (calculated or imported) run, idempotently (`201`, then `200`) |
| `POST /runs/{runId}/capital-retention/void` | Reverse those journals (`reason` required) |
| `GET /runs/{runId}/capital-retention` | The run's retentions and their journals |

See [docs/CAPITAL-RETENTION.md](docs/CAPITAL-RETENTION.md). The entry changes neither the run, cash, bank balances nor the members' capital positions. It needs the core journal API (`FinanceApi::postModuleJournals`, `voidModuleJournals`); with an older core it answers `422 core_journal_api_unavailable`.

The runs need the LibreFinance core read API for modules (`FinanceApi::cashEvents`, `documents`, `categoryTree`); with an older core, calculation answers `422 core_read_api_unavailable`.

## Upgrade notes

- 0.9.2: optional link of a member to a Nextcloud account (`userId` on `POST /members`, `PUT /members/{memberId}/user`; new nullable column `lfcp_members.user_id`, unique per workspace). The liquid discounts of a supplier's bill are read from the document notes rows `Cooperado: …, CPF: …, Valor: …` as in the legacy, before the bill lines; a row with an unreadable amount blocks (`deduction_note_invalid`) and a liquid discount bill naming no member is now warned (`deduction_not_a_member`). Needs a core whose `FinanceApi::documents` exposes `notes`; with an older core the lines are read as before. Approved runs do not change.
- 0.9.1: payment batch of a published run (`GET /runs/{runId}/payment-batch/preview`, `POST /runs/{runId}/payment-batch`; see [docs/PUBLICATION.md](docs/PUBLICATION.md#payment-batch)). New table `lfcp_payment_batches`. Nothing else changes.
- 0.9.0: the module is the core only. The revenue distribution kernel, the entry overrides, the sector contacts and the legacy Kimai rules are removed from the module (they are in `librefinance_coop_librecode`), and so are its Kimai client, connection, user links and Kimai customer mappings (they are in `librefinance_kimai`). Their tables (`lfcp_overrides`, `lfcp_sector_contacts`, `lfcp_kimai`, `lfcp_member_links`, Kimai rows of `lfcp_customer_map`) stay as read-only history and are copied by those apps at install; a later release drops them. Install the three apps in the same maintenance window: see [docs/UPGRADE.md](docs/UPGRADE.md). New `TimeTrackerPolicy` (`lib/PublicAPI`), registered with `registerTimeTrackerPolicy()`; new setup check for configured models without a provider. Approved runs, their memory and their input hashes do not change.
- 0.8.5: the Kimai connector app (`librefinance_kimai`) can replace the module's `kimai` hours source: the module registers its own only when no app registered one, and while the connector is installed the module's routes that change the Kimai connection, user links or Kimai customer mappings answer `409 kimai_managed_by_connector`. New connector services in `lib/PublicAPI`: `ProductionDirectory` (members and contacts of a workspace) and `TimeTrackerRules` (which time tracker entries count and the contracts derived from budgets, the rules the module's own Kimai import uses). No schema change; without the connector nothing changes.
- 0.8.6: the LibreCode model app (`librefinance_coop_librecode`) can replace the module's `revenue_distribution` model: the module registers its own only when that app did not, and only the module and that app may register the id. While the app is installed the module's routes that change the entry overrides or the sector contacts answer `409 librecode_managed_by_app`. New model services in `lib/PublicAPI`: `ProductionContexts`, `ProductionRuns` and `ProductionRules`, and `ProductionContext::roles()`. No schema change; without the app nothing changes.
- 0.8.4: the CSV and Kimai hour imports are hours sources registered by the module itself (`WorkHoursSource` ids `csv` and `kimai`), with the same results and errors as before; other apps can register their own (ids of up to 8 characters), stored under their id beside the others. `WorkHoursSource::fetch()` now takes the import options and returns the entries with their rows, the skipped count, the derived contracts and the errors. The `source` of hour imports, batches and rows and the hours `contractSource` are now plain strings in the API. New `GET /api/spaces/{spaceId}/capabilities` lists the production models, hours sources and settings screens of the workspace (manager role, as every route). No schema change.
- 0.8.3: `revenue_distribution` is now a model registered by the module itself (`RevenueDistributionModel`), like `valued_entries`, with the same input hashes and results as before; the approval re-reads the explicit overrides through the model's approval digest. `ProductionOutcome` gains `memoryAfter`, `deductionTotals` and `lineDetails`. No schema change.
- 0.8.2: production models become providers (PHP API in `lib/PublicAPI`, see [docs/PROVIDERS.md](docs/PROVIDERS.md)): apps register production models, hours sources and settings screens on `RegisterProductionProvidersEvent`; `valued_entries` is now a model registered by the module itself, with the same input hashes and results as before. A workspace whose model has no provider gets blocked runs (`production_model_unavailable`). No schema change.
- 0.8.1: annual FRRA settlement (legacy `applyAnnualFrra`). The run of the worked month paid in the FRRA payment month (`frraPaymentMonth`, default December: the work of October) releases each natural person's reserve of the year (the approved runs of the eleven months before it, lines `frra_release`, plus its own), taxed with the production by the INSS/IRPF tables of the payment month; statements carry `annualFrraCents` (new column `lfcp_run_members.annual_frra_cents`) and the memory `frra_release_total`. Its publication puts the release in the production bill and counts the FRRA bills already published for the earlier months as paid (negative lines); such a month is no longer refused with `frra_annual_settlement` unless its run was calculated before 0.8.1 (calculate it again). New refusals: `409 frra_source_not_published` (publish the months of the year first), `409 frra_year_settled` (approving a reserve of a settled year, unpublishing a month whose FRRA bills the settlement counts as paid). Imported closings accept an optional `frra` field. Business days now skip the Brazilian national holidays of the legacy `br-national` list (payment and FRRA dates of new publications, `business_days`/`possible_hours` of new runs); other months' runs keep their input hash, and published bills never change. See [docs/CALCULATION.md](docs/CALCULATION.md#annual-frra-settlement).
- 0.8.0: member deductions (legacy liquid discounts and advances). Adds the settings `liquidDiscountCategoryIds` and `memberAdvanceCategoryIds` (columns of `lfcp_settings`; as every field of `PUT /settings`, omitted means none) and, per member statement, `liquidDiscountCents` and `advancesCents` (`lfcp_run_members`; null for statements stored before). With the roles configured, a run deducts from each member's net (never from the taxable gross) the liquid discount bills of the revenue month whose contact is the member or whose lines name the member's tax id, the paid advance bills of the member and the advance or discount journals whose customer is the member; each is a line of the calculation memory and of the statement (`deductions`), and the member's production bill carries one negative line per discount and advance instead of a single "Descontos" line. Without the roles nothing changes and runs keep their input hash; saving them gives every later run a new hash (a calculated run not yet approved answers `inputs_changed` at approval: calculate again); approved runs never change. New blocker `deduction_without_member`, warnings `deduction_member_without_production` and `deduction_not_a_member`. See [docs/CALCULATION.md](docs/CALCULATION.md#member-deductions).
- 0.7.3: a draft customer invoice of a production category whose treatment is `include_pending` (override or `production_treatment` custom field "Incluir mesmo sem pagamento") now counts like an issued unpaid invoice with that treatment (legacy parity); other drafts and cancelled documents stay excluded. Runs that read such a draft get a new input hash (a calculated run not yet approved answers `inputs_changed` at approval: calculate again); approved runs never change. Replacing the sector contacts now takes the workspace lock.
- 0.7.2: adds the table `lfcp_sector_contacts` and `/settings/sector-contacts`: an entry naming a legacy sector customer (`customer_cnpj` + `sector`) takes the mapped contact (memory source `sector_mapping`) instead of blocking; unmapped sectors still block. Runs whose entries name no sector contact keep their input hash. Kimai customers `<cnpj>|<sector>` are still mapped by Kimai customer ID (`/customer-mappings`); see [docs/CALCULATION.md](docs/CALCULATION.md#adjustments-kept-in-core-custom-fields).

- 0.7.0: adds the setting `productionModel` (stored settings keep `revenue_distribution`) and the table `lfcp_production_entries`. Revenue-model runs keep their input hash. As every field of `PUT /settings`, an omitted `productionModel` takes its default: a workspace using `valued_entries` must send it on every save.

- 0.6.1: the capital retention accounts move to the table `lfcp_retention_settings` (accounts saved in 0.6.0 are copied by the migration) and no longer need the production settings (`PUT /settings/capital-retention` no longer answers `422 settings_not_configured`); calculation runs still use the production settings. `POST /closings/import` accepts `replace: true` to replace an imported closing (the old run becomes `superseded`; refused with `409 closing_has_retention`, `closing_published`, `closing_not_imported` or `closing_appropriations_changed`); the response lists `replacedRunId`. The external key of imported runs is no longer a unique index (`lfcp_run_ext` becomes `lfcp_run_extkey`), so the superseded run keeps its key.

- 0.6.0: adds the capital retention settings and the table `lfcp_capital_retentions`; nothing is posted until the accounts are configured and a retention is requested.

- 0.5.0: document overrides are refused (`competence_closed`) whenever the document's effective month (its competence, else its due month) is an approved revenue month, also when the competence does not change (for example `include_pending` on an unpaid document of an approved month).

- Category roles may no longer overlap: saving the settings refuses a category that is given two roles, or that sits inside the subtree of another role's root (`422 overlapping_category_roles`). Settings saved before this check keep working until the next save, which has to remove the overlap first.

## Screens

The cooperative production screen (closings, hours, members, overrides and sector contacts with the LibreCode app, historical closings, settings, statements and the payment batch dialog) is part of this app. The LibreFinance page loads it through `LoadModuleScreensEvent` (LibreFinance docs/MODULE_SCREENS.md): the app adds `js/librefinance_coop_production-screens.js` and its style, and the shell shows the screen to workspace managers where the module is enabled. Every call goes through the shell's context to this app's routes, to the Kimai and LibreCode apps when their capabilities take over a tab, and to the core routes for contacts, categories, accounts and bank connections. A draft payment batch opens on LibreFinance's payments screen. With a core older than the event the screen is not shown; the API is unchanged.

## Requirements

Nextcloud 35–36, PHP 8.3–8.5 with `bcmath`, and the LibreFinance core app.

## Installation

The app needs its PHP dependencies (`librecodecoop/impostos`, the INSS and IRPF tables) in its `vendor/` directory. A release package already contains them and the built screens; build one with `make appstore` (`build/artifacts/librefinance_coop_production.tar.gz`: the screens built with `npm ci` and `npm run build`, then the app with `composer install --no-dev`, without sources, tests and development tools; needs Node.js 22.12 or later) and extract it into a Nextcloud apps directory.

From a git checkout, install the dependencies and build the screens before enabling the app:

```sh
cd apps/librefinance_coop_production   # or custom_apps/
composer install --no-dev
npm ci --include=dev && npm run build
occ app:enable librefinance_coop_production
```

Without `vendor/` the app still loads, but the Nextcloud setup check (administration overview, `occ setupchecks`) reports the missing packages and a calculation answers `500 {error: module_dependencies_missing, message}` instead of failing with a fatal error.

## Development

```sh
composer install
composer run lint
composer run test:unit
composer install --working-dir=vendor-bin/openapi-extractor
composer run openapi        # regenerate openapi.json with the official extractor
composer run openapi:check  # fail when openapi.json is stale
npm ci --include=dev
npm test                    # client, routing, dates, money and translations of the screens
npm run build               # js/ and css/ of the screens
```

The unit suite includes 400 member statements computed by the legacy `Values` class (`tests/fixtures/settlement-legacy-v1.json`, regenerated with `tools/generate-legacy-settlement-vectors.php`). Expected values are never edited by hand.

`tests/integration.php` runs inside an installed Nextcloud with the LibreFinance core next to this app; with the LibreCode and Kimai apps installed it also covers the runs, publication and retention of the revenue distribution, without them only what the module does alone. The legacy golden vectors of the kernel are in the LibreCode app.
