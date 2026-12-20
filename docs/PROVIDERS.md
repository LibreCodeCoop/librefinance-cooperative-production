<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Production providers

The module is the core of cooperative production: members and their terms,
runs (calculate, approve, supersede), the settlement of each member (INSS,
IRPF, FRRA, allowance, capital, liquid discounts and advances), the annual
FRRA and the publication. How a cooperative obtains each member's
production of a month is a **production model**; other apps can add models,
hours sources and settings screens through the PHP API in
`lib/PublicAPI` (namespace `OCA\LibreFinanceCooperativeProduction\PublicAPI`).

## Registering

Listen to `RegisterProductionProvidersEvent` in the app's `register()`:

```php
$context->registerEventListener(RegisterProductionProvidersEvent::class, MyProvidersListener::class);
```

and in the listener call `registerModel()`, `registerHoursSource()` or
`registerSettings()`. The module dispatches the event at most once per
request; the first registration of an id wins. A model id the module owns
(`revenue_distribution`) is accepted only from its owners: the module's own
class and the LibreCode model app (classes under
`OCA\LibreFinanceCoopLibreCode\`); another app's model of that id is
ignored, and so is any anonymous class.

## Production model

`ProductionModel` (contract version `ProductionModel::CONTRACT_VERSION`, 1):

| Method | Called |
| --- | --- |
| `id()` | The value of the workspace setting `productionModel` that selects it |
| `kernelVersion()` | Stored on every run it calculates |
| `assemble(ProductionContext, competence)` | On every calculation and again at approval; returns a `ProductionInput` |
| `calculate(ProductionContext, ProductionInput)` | Only when the input has no blockers; returns a `ProductionOutcome` |
| `approvalDigest(ProductionContext, competence)` | At approval, under the competence lock, compared with `ProductionInput::$approvalDigest` (`inputs_changed` when it differs) |
| `assertApprovable(ProductionContext, runId)` | At approval, under the lock, after the module checks that no document is appropriated over its face value; a `DomainException` refuses it with its message |

The module adds to the input the annual FRRA release lines of the
settlement month, hashes `hashHead`, the lines, blockers and warnings,
`hashTail` and the FRRA sources (the run's `inputHash`: equal inputs return
the same run), settles each member of the outcome with the member terms of
the input and stores the outcome's `memory` followed by `distributed_total`,
`capital_total`, `liquid_discount_total` and `advances_total` (these two when
a member has any, or always with `deductionTotals`), then the outcome's
`memoryAfter`. `lineDetails` (by index in `ProductionInput::$lines`) adds
fields to the detail of the stored input lines. A `DomainException` of
`calculate()` stores a blocked run.

A model reads only through `ProductionContext` (workspace settings, member
terms of the competence, imported hours, and the LibreFinance core readers
with the module's id, after the module gate); it never writes. A workspace
whose model has no provider (app missing or disabled, or written for
another contract version) gets blocked runs: `production_model_unavailable`.

The module registers its own models this way: `revenue_distribution`
(`RevenueDistributionModel`, the LibreCode kernel, see
[CALCULATION.md](CALCULATION.md); its approval digest covers the explicit
overrides) and `valued_entries` (`ValuedEntriesModel`, see
[PRODUCTION-ENTRIES.md](PRODUCTION-ENTRIES.md)). `valued_entries` is
registered before the event is dispatched, so another app's model of that id
never replaces it. `revenue_distribution` is registered after the event, only
when the LibreCode model app (`librefinance_coop_librecode`) did not register
it: that app's model has the same kernel version, hashes the same inputs and
calculates the same results, so runs calculated before it was installed keep
their hash. While the app is installed it owns the entry overrides and the
sector contacts (copied once from the module when it is installed), and the
module's own routes that change them (`PUT`/`DELETE /overrides`,
`PUT`/`DELETE /settings/sector-contacts`) answer `409 librecode_managed_by_app`;
reading them keeps working. Without the app the module's own model reads the
overrides, sector contacts and earlier appropriations through the module's
own services.

## Hours sources

`WorkHoursSource` reads the hours worked per member and client contact of a
competence. The module registers its own: `csv` (`CsvHoursSource`, the
uploaded file of `POST /hours/{competence}/csv`, option `csv`) and `kimai`
(`KimaiHoursSource`, `POST /hours/{competence}/kimai`, option `contracted`).
An import of a source (`HoursImportService::import`):

1. refuses a closed competence (`competence_closed`) before calling the source;
2. calls `fetch(spaceId, competence, options)`; returned `errors` refuse the
   whole import (`invalid_import`, 422 with the rows);
3. refuses hours of a member that is not an active member of the competence
   (column `member`) and entries with negative seconds or more than one
   entry's bound (`invalid_seconds`);
4. checks that every contact of the hours and of the returned `contracts` is
   an active LibreFinance contact (`contact_not_found`);
5. replaces, in one transaction, the competence's hours of that source (and
   its contracts, when `contracts` is not null) and records a batch.

Hours are stored under the source id, which must have 1..8 characters
`[a-z0-9_]` (others are not offered); the other sources' rows stay, and the
production model reads them all. A manual contract takes precedence over a
source's; between sources, the lowest id. The module's `csv` source is
registered before the event, so another app's source of that id never
replaces it. Its `kimai` source is registered after the event, only when no
app registered one: the Kimai connector app (`librefinance_kimai`) replaces
it. While the connector is installed it owns the Kimai connection, the user
links and the Kimai customer mappings, and the module's own routes that
change them answer `409 kimai_managed_by_connector` (reading them and the
import route `POST /hours/{competence}/kimai`, which uses the connector's
source, keep working).

## Connector services

An hours source of another app reads its own data and checks the module's
through two services of `lib/PublicAPI`, always after `ProductionGate`:

- `ProductionDirectory`: `requireMember()`, `requireActiveContact()` and
  `members(spaceId, competence)` (member ID → active in the competence), read
  with the module's id, so the connector needs no LibreFinance module of its
  own and never calls `FinanceApi`.
- `TimeTrackerRules::apply()`: for a time tracker's entries mapped to
  members and contacts (with their tracker project, customer and user), which
  entries count and the contracts derived from the time budgets, as the
  module's `kimai` source applies them (today the legacy LibreCode rules, see
  [CALCULATION.md](CALCULATION.md)). Project and customer details are read
  through the callbacks the connector passes, once each.

## Model services

A production model of another app reads its own inputs and checks the
module's through these services of `lib/PublicAPI`, always after
`ProductionGate`, and never calls `FinanceApi` itself:

- `ProductionContexts::of(spaceId)`: the `ProductionContext` of a workspace
  outside a run (the one the model gets when it calculates), for the app's
  screens; `ProductionContext::roles()` gives the category roles of the
  settings.
- `ProductionRuns`: `lockWorkspace()` (the lock of the module's runs, taken
  before a change that must not race an approval), `inApprovedRun()`,
  `approvedRevenueMonths()` and `appropriated()` (what approved runs of other
  competences took of each receipt), and `concurrent()` to report a lost
  race as `concurrent_change`.
- `ProductionRules`: `businessDays()`, `taxTablesReference()`, `shift()`,
  `taxIdDigits()` and `memberDeductions()`, the rules the module's own
  revenue model uses.

## Settings screens and capabilities

`SettingsContribution` names the screens an app adds (`capabilities(spaceId)`,
ids `[a-z0-9_]`, up to 32 characters). `GET /api/spaces/{spaceId}/capabilities`
returns, behind the module gate, the offered model ids, the hours source ids
and each contribution's screens, sorted by id, so the pages show only what is
installed.

## Gate

`ProductionGate::require($spaceId)` applies the module's access rule (the
LibreFinance module gate of this module with the manager role, and a
signed-in user) and returns the user ID. Routes of extending apps call it
before any work.
