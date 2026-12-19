<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Capital retained in a closing

The capital (cota parte) retained from each member in an approved closing (`capitalCents` of the member
statement, of a calculated or an imported run) can be recorded in LibreFinance as one **journal per member**
through `FinanceApi::postModuleJournals` (LibreFinance core with the module journal write API; an older core
answers `422 core_journal_api_unavailable`). The module never writes core tables.

The entry only records that the capital was withheld from the member's production and is still to be
regularised. It changes **nothing else**:

- not the run: production, discounts, net and the member statements stay as approved;
- not cash: journals with a bank account are refused by the core, so there is no cash event and no bank
  balance changes;
- not the members' capital positions (the cota parte report, fed by the core's capital position import).
  The core attributes each line to the member with the classification `retained_pending`, which the member
  equity report counts neither as capital nor as reserve; the regularisation that turns it into paid capital
  is a separate, later decision.

## Settings

`GET`, `PUT /settings/capital-retention` (stored in `lfcp_retention_settings`, independent of the production
settings: a workspace that only imports historical closings configures the accounts and posts retentions without
percentages, payment day or categories; calculation runs still need the production settings).

| Field | Meaning | Suggested account |
| --- | --- | --- |
| `debitAccountId` | Account debited with each member's retention | "Folha importada a regularizar" (clearing account of the imported payroll) |
| `creditAccountId` | Account credited with each member's retention | "Integralização retida em folha a regularizar" |

Two different account ids (`422 invalid_retention_accounts`). LibreFinance checks them when posting: active
leaf accounts of the book currency (`account_not_postable`, `account_currency_mismatch`, `404 account_not_found`),
never a bank account (`bank_account_not_allowed`).

## Routes

| Route | Purpose |
| --- | --- |
| `POST /runs/{runId}/capital-retention` | Post the retention of an approved run (`201`, then `200` unchanged) |
| `POST /runs/{runId}/capital-retention/void` | Reverse its journals (`reason` required) |
| `GET /runs/{runId}/capital-retention` | The run's retentions (newest first) and their journals |

## Entries

- One journal for each member whose `capitalCents` is positive, in member id order; a run without any answers
  `422 nothing_to_retain`. A member must have a contact (`422 member_not_found`).
- Date: the last day of the competence. Description `Integralização de capital retida na folha YYYY-MM`,
  reference `run:<runId>:member:<memberId>`.
- Two lines, both attributed to the member's contact: debit `debitAccountId`, credit `creditAccountId`, the
  member's `capitalCents`.
- A closed fiscal period refuses the whole request (`fiscal_period_closed`); the core posts all or nothing.

## Idempotency and recovery

- One active (pending or posted) retention per competence: retaining another run of the same competence
  answers `409 competence_already_retained` until the first is voided.
- Key `lfcp:cap:<runId>:r<revision>`. The planned request is stored first (status `pending`) under the
  competence's guard row, the core is called after that commit, and its answer is recorded (`posted`). After a
  lost answer, the next call sends the same request under the same key, which the core replays. A refusal of the
  request drops the pending row; errors that say nothing about the key (permissions, `account_reference_busy`,
  `idempotency_conflict`) keep it for a retry.
- Void reverses each journal (a reversal journal dated the day of the void, which needs the `ledger.reverse`
  capability: manager or owner) and moves the member attributions to the reversals. A repeated void changes
  nothing. A later retention of the competence uses the next revision.

A posted (or pending) retention also keeps its imported closing from being replaced
(`409 closing_has_retention`, see [HISTORICAL-CLOSINGS.md](HISTORICAL-CLOSINGS.md)); void it first.

## Upgrade

0.6.0 adds the table `lfcp_capital_retentions` and the settings columns; nothing is posted until the accounts
are configured and a retention is requested.

0.6.1 moves the accounts to the table `lfcp_retention_settings`: accounts saved in 0.6.0 are copied by the
migration (the `cap_*` columns of `lfcp_settings` are no longer read), and `PUT /settings/capital-retention` no
longer answers `422 settings_not_configured`.
