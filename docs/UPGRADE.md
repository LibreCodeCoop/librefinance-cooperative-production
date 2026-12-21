<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Upgrading to 0.9

From 0.9 the module is the core of the cooperative production. Two apps
provide what it no longer contains:

| App | Provides | Takes over at install |
| --- | --- | --- |
| `librefinance_coop_librecode` | Model `revenue_distribution` (legacy kernel, input classification, legacy custom fields), entry overrides, sector contacts, legacy time tracker rules | `lfcp_overrides`, `lfcp_sector_contacts` |
| `librefinance_kimai` | Hours source `kimai`, Kimai connection, user links, Kimai customer mappings | `lfcp_kimai`, `lfcp_member_links`, Kimai rows of `lfcp_customer_map` (the token stays in the credentials manager) |

A workspace using `valued_entries` (with the CSV import) needs neither app.
A workspace using `revenue_distribution` needs the LibreCode app; one that
imports hours from Kimai needs the Kimai app.

## Procedure

Install the three apps in the same maintenance window, so no request runs
with the module upgraded and the apps missing:

1. Back up the database.
2. `occ maintenance:mode --on`.
3. Replace the module with 0.9 and put `librefinance_coop_librecode` and
   `librefinance_kimai` next to it (release packages, or `composer install
   --no-dev` in each checkout).
4. `occ upgrade`, then enable the two apps for the same users or groups as
   the module (`occ app:enable --groups=<group> librefinance_coop_librecode
   librefinance_kimai`). Their install copies the module's rows once, into
   their own tables, for every workspace they hold no data for yet.
5. Reload PHP (PHP-FPM or the web server), so its opcode cache drops the
   module's removed files.
6. `occ setupchecks`: "LibreFinance Cooperative Production models" must
   report every configured model installed.
7. `occ maintenance:mode --off`.

Upgrading the module from 0.8.4 or earlier straight to 0.9 is the same
procedure: the module's own migrations run in step 4 before the apps copy.

## Checks after the upgrade

For each workspace using `revenue_distribution`, take a competence that is
calculated and not approved (or calculate one before the upgrade and note
its run):

1. Before the upgrade, note the run's `inputHash` and its member statements
   (`GET /runs/{runId}`).
2. After the upgrade, calculate the same competence again
   (`POST /competences/{YYYY-MM}/runs`): the answer must be `200` with the
   same run (same `inputHash`); a new run (`201`) means an input differs.
3. Check the overrides (`GET /apps/librefinance_coop_librecode/api/spaces/{spaceId}/overrides`)
   and sector contacts (`.../sector-contacts`) list what the module had.
4. With Kimai, check the connection and links in the Kimai app
   (`GET /apps/librefinance_kimai/api/spaces/{spaceId}/connection`, `/links`).
   Which Kimai entries count and the contracts derived from the time budgets
   are the LibreCode app's time tracker policy: import Kimai hours again only
   with both apps enabled (without a policy every entry counts).

Approved runs, their memory, statements and publications never change.
Nothing is approved or published by the upgrade.

## What stays in the module's tables

`lfcp_overrides`, `lfcp_sector_contacts`, `lfcp_kimai`, `lfcp_member_links`
and the Kimai rows of `lfcp_customer_map` stay as read-only history: the
module neither reads nor writes them, and the apps copied them only once. A
later release drops them. The LibreCode settings (reference percent, cap
multiplier, internal contacts, production categories, category roles) and
the contracted hours stay in the module's settings and hours, read by the
LibreCode app through the module.

## Disabling an app later

The apps copy only at their first install. If an app is disabled and enabled
again, changes made through the module in between are not copied (the
module 0.9 makes none). Without the LibreCode app the workspace's runs block
with `production_model_unavailable`; without the Kimai app
`POST /hours/{competence}/kimai` answers `422 hours_source_unavailable` and
the hours already imported stay.
