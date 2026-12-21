<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Cooperative production calculation

The rules below are those of the LibreCode `producao-cooperativista` ETL.
Since 0.9 the revenue distribution kernel, the classification of the
LibreFinance inputs, the entry overrides, the sector contacts and the
legacy time tracker rules are implemented by the LibreCode app
(`librefinance_coop_librecode`, model `revenue_distribution`, checked against
the legacy golden vectors); the module keeps the member settlement (FRRA,
allowance, INSS, IRPF, deductions, annual FRRA, checked against the legacy
`Values` class), the runs, the calculation memory, the publication and the
valued entries model. The kernel is pure: no database, HTTP or financial
writes.

## Competences

Three months are kept apart: the **worked** month (hours), the **revenue**
month (next month: receipts, costs and expenses counted by their financial
competence) and the **payment** month. A closing is identified by the worked
month; its receipts come from the revenue month.

## Inputs

| Input | Meaning |
| --- | --- |
| Receipts | Eligible customer receipts and general income of the revenue month. Each has a key, customer reference, amount, gross (before taxes), optional fixed discount percent, general flag and withheld/due taxes |
| Customer costs | Cost pool per customer reference |
| Internal expenses (D) | Cooperative expenses of the month |
| Work | Worked seconds per member × customer, member weight and the customer's contracted seconds |
| Internal members | Members with hours on internal customers; they receive the surplus |
| Surplus invoices | Amounts the cooperative decided to distribute as surplus in the month |
| P, multiplier | Reference percent (LibreCode: 25) and fee cap multiplier (2) |

## Calculation memory

| Indicator | Formula |
| --- | --- |
| `total_receipts` (T) | sum of receipt amounts |
| `total_fixed_receipts` (F) | receipts with a fixed discount |
| `total_variable_receipts` (M) | T − F |
| `customer_costs` (C) | sum of customer cost pools |
| `variable_base_after_costs` (A) | M − C |
| `internal_expenses` (D) | internal expenses |
| `minimum_fee`, `maximum_fee` | D, multiplier × D |
| `safety_value` | A × P / 100 |
| `administrative_fee` | max(D, min(safety, maximum)); P is a reference, not a ceiling |
| effective percent | fee × 100 / A (0 when D = 0); above 100% blocks |
| receipt base | (amount − cost allocated to the receipt) × (1 − discount / 100), discount = fixed percent or effective percent |
| `production_base` | sum of receipt bases |
| `total_fixed_discount` | Σ fixed amount × percent / 100 |
| `fixed_customers_surplus` | Σ (fixed discount − (gross − taxes − amount)) |
| `reserve` | fee − D (management reserve, not the legal reserve fund) |
| `month_surplus` | T − C − D − fixed discounts − production base − reserve + fixed surplus |
| `underwork_retained` | variable pool not distributed because contracts were worked less than contracted |

Customer costs are split across that customer's receipts in proportion to the
amounts; a customer's costs above its receipts block the closing, and costs of
customers without receipts are reported, never moved.

## Distribution

- A fixed-discount receipt goes to the members who worked for that customer,
  by weighted seconds (seconds × weight).
- Variable receipts are pooled. If the variable customers were worked less
  than contracted, only worked ÷ contracted of the pool is distributed.
- General income (no customer) goes to every member by weighted seconds.
- The surplus pool (month surplus + surplus invoices) goes to the internal
  members by their final weight.
- Cents are assigned by the largest remainder; ties go to the lexically
  smallest member identifier. The parts always add up to the total.

## Worked and contracted hours (Kimai)

The Kimai import and the kernel work rows reproduce the legacy ETL
(`producao-cooperativista`, `src/Service/ProducaoCooperativista.php`),
implemented in `lib/Domain/Hours/LegacyHoursRules.php`:

| Rule | Legacy |
| --- | --- |
| External customers count only hours on projects with a time budget > 0 that are active in the month (start empty or ≤ last day, end empty or ≥ first day); other entries are skipped | `projetosAtivosNoMes`, lines 321-341, joined at 384-387 |
| Internal customers count every project | lines 232-279 |
| Project contract = greatest of the month's worked time on the project (all members), the project budget and the customer budget | CASE, lines 350-355 |
| Customer contract = contract of the customer's first hours row: lowest Kimai customer ID, then smallest user alias, then (our tie-break) lowest project ID | order at lines 402-403; `akaunting-module/Domain/Calculation/ProductionDistributionPlanner.php:77` |
| The internal work is one contract equal to the month's total on all internal customers, counted once: each internal customer without a stored contract is contracted its own hours (a manual contract takes precedence), so internal work never lowers the worked ÷ contracted ratio | lines 242-250, 264; see below |
| Kimai `budgetType` (monthly or lifetime budget) is ignored: `timeBudget` is the month's budget | `src/Service/Kimai/Source/Projects.php:66-69`, `Customers.php:69-72` |
| Customer contract when a manual one exists: the manual contract takes precedence; the Kimai-derived one is kept underneath and applies again once the manual one is cleared (`lib/Domain/Hours/ContractedHours.php`) | not in the legacy (no manual contracts) |

Deviations from the legacy (intended):

| Rule | Legacy | Here |
| --- | --- | --- |
| Entry that begins in the month and ends after its last second (crosses the month end) | dropped: every hours query requires `t.begin >= first day` and `t.end <= last day 23:59:59` (lines 248-249, 270-271, 364-365, 391-392), so the hours are lost in both months | counted whole in the competence of its begin (`KimaiTimesheetMapper`) |
| Ordering of user aliases for the customer's first row | MariaDB `ORDER BY` with the table's case-insensitive collation (`*_general_ci`: case- and accent-insensitive weights) | `mb_strtoupper` (the collation compares uppercase weights) then byte order (`strcmp`), ties by user ID (`LegacyHoursRules::contracts`): same order for ASCII aliases, symbols such as `_` included; aliases that differ only by accents or by letters the collation folds differently may sort differently |

Revenue filter on external hours (legacy `clientesContabilizaveis`,
`ProducaoCooperativista.php:299-309`, used at line 390: `c.vat_id IN
(contabilizaveis)`): reproduced by the run assembler
(`lib/Service/Production/Model/RevenueDistributionModel.php`). External customers count hours
only when they have a customer receipt (not general income) in the revenue
month after the appropriation; internal customers always count. The hours
import keeps storing every external customer's countable hours; the excluded
work rows are kept in the run memory as `excluded` lines with reason
`no_countable_income`, so nothing disappears silently.

Internal customers and the underwork ratio (resolved, version 0.7.1). The
legacy computes a single internal total (subquery at lines 242-250) and puts
it on every internal hours row (line 264); its planner keys contracts by
customer reference (the Kimai `vat_id` string) and takes the first row's.
The internal total is therefore counted once when all internal work sits
under one reference, and once per distinct reference otherwise. The legacy
statements of real months show no production withheld on internal work,
that is the first case; the second would withhold most of the variable pool
although nobody worked less than contracted (with three internal customers,
about two thirds of it). Up to 0.7.0 the module reproduced the second case
for every internal contact (each carried the whole internal total), which
withheld that money as `underwork_retained`. Since 0.7.1 the internal work
is contracted once (`LegacyHoursRules::internalContracts`).

Internal customers are chosen by contact in the settings
(`internalContactIds`), not by tax id. The legacy matches the Kimai
`vat_id` against `CNPJ_CLIENTES_INTERNOS` as exact strings, so a tax id
written with punctuation on one side and digits only on the other is not
internal there (its hours then count only as an external customer with a
receipt and a budgeted project, else not at all). Reproducing that
accident with the real data does not reproduce the legacy statements
(fewer members than were paid), so the module keeps choosing the internal
contacts explicitly. To migrate, read `CNPJ_CLIENTES_INTERNOS` as the
legacy's dotenv parser reads it, not as the line is written: an unquoted
value ends at an inline ` #`, which starts a comment, so the entries
written after it are NOT part of the list and their customers are
external in the legacy. Select the contacts of the entries before the
comment only. A Kimai customer whose `vat_id` is `<cnpj>|<sector>` (the
legacy's sector customer) is its own customer, not the contact of the
tax id: map each one to its own contact, its hours through the
customer mappings (the Kimai connector's, by Kimai customer ID) and its
receipts and costs through the sector contacts (the LibreCode app's
`PUT /sector-contacts`, the same tax id and sector), so that the
hours and the money of one sector meet on one contact, as the legacy's
`<cnpj>|<sector>` reference made them meet.

Contracted hours per customer are bounded by 100,000 hours
(`ContractedHours::MAX_SECONDS`), not by the 744 hours of one entry or of one
member's month (`Duration::MAX_SECONDS`): a contract covers every member
working for the customer.

Questions for the maintainer (legacy kept as is until decided):

- A customer with several budgeted projects takes the contract of one
  project only (the first row's), not their sum; which project depends on
  the alphabetical order of the users' aliases, and when that user worked
  projects of different contracts the SQL order is undefined. Is that
  intended?
- A lifetime budget (`budgetType` empty) is used as if it were monthly.
- Hours of external customers on unbudgeted or inactive projects are not
  counted at all (neither for production nor for general income).

## Member withdrawal

For a natural person (CPF), with the LibreCode policy:

| Value | Rule |
| --- | --- |
| FRRA | base / 12 (annual rest fund reserve) |
| Allowance (auxílio) | base × 20% |
| Gross | base − allowance − FRRA |
| Taxable gross | gross + annual FRRA released in the settlement month (see [Annual FRRA settlement](#annual-frra-settlement)) |
| INSS, IRPF | official tables (`librecodecoop/impostos`) of the work year and month, or of the payment year and month in the annual FRRA settlement month |
| Net | gross − liquid discounts − advances − INSS − IRPF + allowance + annual FRRA − capital deduction |

Liquid discounts and advances (see "Member deductions" below) reduce the net
only: they never change the base, the gross, the taxable gross nor the INSS
and IRPF (legacy `Values::calculaLiquido`). The net may become negative; no
part of a deduction is carried to another month (the legacy has no
carry-over either), and the publication refuses a member whose net is not
positive.

A legal entity (CNPJ) receives the whole base as gross, with no FRRA,
allowance or withholding. Every value is rounded to cents, ties away from
zero, before it composes the next one.

## Inputs from LibreFinance

A run reads the revenue month (worked month + 1) through the core's
read-only `FinanceApi` (`cashEvents`, `documents`, `categoryTree`,
`customFieldValues`, `contactsByTaxIds`; module gate and capabilities
`ledger.read`, `invoice.read`, `obligations.read`, `categories.read`,
`custom_fields.read`, `contacts.read`). The pure classification is
`lib/Domain/Production/InputClassifier.php`; it reproduces
`Movimentacao::loadMovimentacao` (`src/Service/Movimentacao.php:100-415` of
the legacy).

Categories have roles: the production categories of the settings (customer
income, legacy `AKAUNTING_PARENT_ENTRADAS_CLIENTES_CATEGORY_ID`) and the
category roles customer costs (`…DISPENDIOS_CLIENTE…`), internal expenses
(`…DISPENDIOS_INTERNOS…`), surplus (`AKAUNTING_DISTRIBUICAO_SOBRAS_CATEGORY_ID`)
and capital (`AKAUNTING_CAPITAL_SOCIAL_CATEGORY_ID`), and, since 0.8.0, the
member deduction roles liquid discount (`AKAUNTING_PARENT_DESCONTO_LIQUIDO_CATEGORY_ID`)
and member advance (`AKAUNTING_ADIANTAMENTO_CATEGORY_ID`), see "Member
deductions". Each configured id is the root of a subtree: the category and
every descendant carry the role. Roles never overlap.

Overrides (the LibreCode app's `PUT /overrides`; until 0.8 the module's
`lfcp_overrides`) adjust entries of the
legacy kind, keyed by core ids: a cash event key (`alloc:`, `hist:`,
`journal:`) or a document id. Fields: competence (`transaction_of_month`),
fixed discount percent (`discount_percentage`), treatment
`include_pending` | `ignore` (`production_treatment`) or `distinct` (module
only, one treatment per entry: acknowledges a possible duplicate cash
pairing, below) and the contract customer.

### Adjustments kept in core custom fields

The legacy entry adjustments can be kept as LibreFinance core custom fields
of sales invoices (`invoice`), bills (`bill`) and journals (`journal`),
set by a data import or by hand. The core data import does not carry
journal custom fields today: a journal's fields are read when present, and a
document payment takes its document's fields anyway. A run reads them through
`FinanceApi::customFieldValues` (capability `custom_fields.read`; only
active, API-visible definitions) for every document and journal of the
window and applies them as **default overrides**: a document's fields to
`document:<id>` and, inherited, to every cash event that pays it (the legacy
counts a document's payments by the document's Field Studio values); a
journal's fields to every cash event of that journal (`event:<eventKey>`, its
own `journal:` event or a document payment it carries). The module never
reads the legacy system. The field keys are fixed
(`lib/Domain/Production/LegacyFields.php`):

| Field key | Type | Default override |
| --- | --- | --- |
| `transaction_of_month` | text `YYYY-MM` | competence |
| `discount_percentage` | percent | fixed discount percent (0 or empty: none) |
| `production_treatment` | select | `Automático (quando recebido)` or `automatico` → none, `Incluir mesmo sem pagamento` or `incluir_pendente` → `include_pending`, `Ignorar na produção` or `ignorar` → `ignore` (option labels or keys, compared trimmed, case-insensitive) |
| `customer_cnpj` | text (CNPJ or CPF, punctuation ignored, alphanumeric CNPJ accepted) | contract customer: the LibreFinance contact with that tax id (`FinanceApi::contactsByTaxIds`, inactive contacts included) |
| `archive` | boolean | legacy archived flag: `ignore` when `production_treatment` is empty; a filled treatment supersedes it (legacy `Transactions.php:251-255`) |
| `sector` | text | with `customer_cnpj`, the legacy customer identity was `<cnpj>\|<sector>` (`Transactions.php:229-236`, sector lower-cased), which no contact tax id can name (one tax id can be several customers, e.g. departments of one public body): the contract customer is the contact mapped to that tax id and sector in the workspace's sector contacts (the LibreCode app's `/sector-contacts`; sector compared trimmed and case-insensitive), never the contacts of the tax id; without a mapping, `customer_sector_unresolved` |
| `nfse` | — | not used by the production |

Precedence, per field: an explicit module override wins; else the entry's
own custom field (for a cash event, its journal's); else, for a document
payment, the document's custom field (unless the document's explicit
override sets that field); else the entry's own data (booking or due month,
document contact, no discount, automatic treatment). The competence of a
document payment follows, in this order: the payment's explicit override,
its journal's custom field, the document's explicit override, the
document's custom field, the booking month. A document's competence, set by
its override or its custom field, therefore moves its payments too (in the
legacy, editing a document's month moved its payments). The discount and
the customer of a document's money are always the document's (its explicit
override, else its custom field): a payment's own discount or customer
(an explicit override of the event or its journal's custom field) is not
applied, and the calculation memory does not list it. An explicit override
that sets only the treatment keeps the custom field competence, and so on.
The customer comes from the first of these that names a tax id: an unknown
journal customer never falls back to the document's. One exception: a custom
field `ignore` (also from `archive`) stays when the explicit override is
`distinct`, which only acknowledges a duplicate pairing and never counts an
ignored entry. An override cannot clear a custom field value; to clear one,
edit (empty) the field on the core entry.

Every counted or excluded line whose document or cash events carry an
adjustment lists them in `detail.adjustments`: `{entity, field, source,
value}` with `source` `override`, `custom_field` (the entity's own),
`document_custom_field` (a payment's value inherited from its document),
`sector_mapping` (the entity's own `customer_cnpj` and `sector`, resolved
through the sector contacts) or `document_sector_mapping` (the same,
inherited from the payment's document), so the calculation
memory says where each adjustment came from. The applied adjustments are
part of the lines, hence of the input hash: a custom field changed after a
calculation makes its approval `inputs_changed`, and one changed after an
approval only produces a new run; approved runs are never changed. (The
core does not take the module's workspace lock, so a custom field saved
between the approval's re-assembly and its commit is not seen; the next
calculation shows it.)

Custom field values that cannot be used safely block, but only where they
matter:

| Blocker | When |
| --- | --- |
| `invalid_custom_field_value` (reference `<kind>:<id>\|<field key>`) | an invalid month, a discount outside (0, 100] or a malformed tax id, on an entry read for the month |
| `unknown_production_treatment` (reference `<kind>:<id>`) | a treatment label not in the list, on an entry read for the month (it could mean "ignore") |
| `customer_cnpj_unknown` / `customer_cnpj_ambiguous` (reference `<kind>:<id>\|customer_cnpj`; tax ids are never written in references) | no contact, or more than one, has the tax id, and the customer is needed: a customer cost, a production income journal, a customer receipt of an invoice (never the document contact by accident) |
| `customer_sector_unresolved` (reference `<kind>:<id>\|sector`) | `customer_cnpj` with a `sector` that has no sector contact, when the customer is needed |
| `competence_out_of_window` (reference: the override key, `document:<id>` or `event:<eventKey>`) | the applied custom field competence (own or inherited) is more than 3 months from the entry's own month (booking month of a cash event, due month of a document), or a payment without a competence of its own counts in a document competence (explicit or custom field) more than 3 months from its booking month: runs read only 3 months around the revenue month, so the runs of that competence would never see the entry. It blocks every run that reads the entry, whatever month it calculates, until the competence is brought within the window (an explicit override on the entry, or on the payment for a document's competence). A document is checked only when its own competence can count money: no payment at all (`paidMinor` + `historicalPaymentsMinor` = 0), `include_pending`, or a surplus invoice; otherwise (also when none of its payments is read in the window) only its payments are checked, by their booking months |

An explicit override naming the customer resolves the three customer
blockers and wins over a sector contact.

Sector contacts (version 0.7.2; since 0.9 the LibreCode app's `GET`, `PUT`,
`DELETE /sector-contacts`, until 0.8 the module's `lfcp_sector_contacts`): the workspace's list of (tax id,
sector) → contact, replaced whole by `PUT` (at most 1000 rows; tax id
normalized as `contactsByTaxIds` does, sector trimmed and lower case, a
contact of the workspace, archived ones included; since 0.7.3 the current
rows are read inside the transaction, after the workspace lock row, so
concurrent replaces never mix their lists). The sector contacts the
entries read by a run name are part of its input hash (only when an entry
names one: other runs keep their hash): a mapping changed after a
calculation makes its approval `inputs_changed`; approved runs never
change. The Kimai hours do not use this list: the module maps Kimai
customers by Kimai customer ID (`/customer-mappings`, source `kimai`), so a
Kimai customer whose `vat_id` is `<cnpj>|<sector>` is mapped there, to the
same contact as its sector contact. A core without `customFieldValues` adds the warning
`custom_fields_unavailable` and uses the explicit overrides only.

| Line | Rule | Legacy |
| --- | --- | --- |
| Competence of a cash event | explicit override, else its journal's custom field, else (a document payment) its document's explicit override, else its document's custom field, else the month of its booking date; events are read 3 months before to 3 months after the revenue month, an override for the month whose entry was not read blocks (`override_outside_window`), a custom field or document competence more than 3 months from the booking month blocks every run that reads the event (`competence_out_of_window`) | `transaction_of_month`, default paid month (`Transactions.php:217-223`); a document's payments take the document's Field Studio values, and editing a document's month moves its payments |
| Document payments | the month's payments of one document are one receipt (`document:<id>`); gross = subtotal × received / total, taxes = withheld × received / total | `'invoice_transaction'` rows, `Movimentacao.php:143-185`; proration of item taxes `:590-612` |
| Standalone journal, income category | general income; with a customer override on a production category, a customer receipt (fixed discount from the override) | `'transaction'` rows `:109-141`, general income `:323-330` |
| Expense (journal or bill payment) | customer cost (needs a customer override, else blocks `customer_cost_without_customer`), internal expense, or excluded | `getCustosPorCliente` `:663-691`, `getTotalDispendiosInternos` `:625-644`, customer reference check `:331-350` |
| Paid customer invoice without any payment row | counted at face value in its competence (due month unless overridden) | `'invoice'` rows `:187-221`, paid only `:106-107` |
| Expense document without any payment | counted in its competence | same `'invoice'` rows (the paid filter applies to customer invoices only) |
| Include pending | unpaid remainder of a customer invoice: total − native allocations − imported payments (`paidMinor` + `historicalPaymentsMinor`), so payments counted in other months, or moved there by an event override, are never counted twice; without the treatment the remainder is an excluded line `document-unpaid:<id>` (reason `unpaid`) | `'invoice_forecast'` rows `Movimentacao.php:229-277` (remainder `i.amount - COALESCE(receipts.paid_amount, 0)` `:235`, receipts of the same `transaction_of_month` only `:260-269`; see Deviations) |
| Ignore, capital, archived (deleted at source), reversed journals | never counted, listed as excluded lines with the reason | `archive = 0`, capital `:530-544` |
| Draft customer invoice with `include_pending` | a draft invoice of a production category whose effective treatment (explicit override, else the `production_treatment` custom field) is `include_pending` counts like an issued unpaid invoice with that treatment: its unpaid remainder (line `document-pending:<id>`) in its competence (explicit override, else custom field, else due month), at face value with the same proration of withheld taxes. Payments never reach a draft, so the remainder is its total | `'invoice_forecast'` rows with `production_treatment` `incluir_pendente` and a status other than `paid`, `cancelled`, `canceled`, `void`, `deleted` (`Movimentacao.php:275`): drafts included |
| Other drafts and cancelled documents of a role category | never counted, excluded lines `document-due:<id>` with reason `draft` / `cancelled`: drafts without `include_pending` (also `ignore`), draft bills, draft surplus or capital invoices, and every cancelled document, whatever its treatment. Deleted drafts are never returned by the core | — |
| Possible duplicate cash | an imported document payment without a posted journal (`historical_payment`, `journalId` null) or an imported `paid` document without payment rows, paired with one standalone journal of the same direction and amount booked within 3 days (closest date, then key: deterministic), blocks every month either side counts in (`possible_duplicate_cash`, reference `<key>\|<journal key>`) until one side gets an `ignore` override (that side is not counted) or a `distinct` override (both are distinct money: only the pairing is suppressed, warning `duplicate_cash_acknowledged`, counting unchanged). Candidates are only standalone journals that would count (inflows on an income category, movements on a customer cost or internal expense category, outflows on a liquid discount or member advance category; never capital, uncategorized, unknown or unclassified categories); an ignored journal still takes its pair. The pairing is best effort (the core cannot tell them apart, `FinanceApi::cashEvents` "Known overlap"): a `paid` document without payment rows is dated by its `dueOn`, which may be days away from the real receipt | — |
| Foreign currency | a payment the core skipped as foreign currency (`skippedForeignCurrencyKeys`, date unknown) blocks (`foreign_currency_event`) every month whose run reads it; only an `ignore` override resolves it, a competence override only moves the block to the month it names (the revenue month it leaves gets the warning `foreign_currency_event_overridden`, as does every month once it is ignored); more skipped rows than keys listed block (`unlisted`); a currency precision other than 2, or unknown, blocks (`unsupported_currency_precision`) | — |
| Surplus invoices | face value of the invoices of the surplus categories in their competence | `getTotalSobrasDistribuidasNoMes`, `ProducaoCooperativista.php:622-633` |
| Appropriation | a receipt identity (document or income journal) is never distributed beyond its face value across approved runs of other competences (calculated, or imported with `appropriations`) and this run; when the others already distributed the face value or more, the line is excluded (`already_appropriated`; more than the face, e.g. imported appropriations or a reduced document total, adds the warning `over_appropriated_prior` with the identity) instead of blocking the month for good; only this run's own share beyond what remains blocks (`over_appropriated`, also re-checked at approval) | `IncomeAppropriationLedger::remaining`, `:127-160`, applied at `Movimentacao.php:290-305` |

Deviations (intended):

| Rule | Legacy | Here |
| --- | --- | --- |
| Appropriation ledger | separate table with reserved/confirmed states written by the publication | the lines of approved runs are the ledger (`lfcp_run_lines.identity`); the publication ([PUBLICATION.md](PUBLICATION.md)) writes bills only, never the ledger |
| Inflow on an income category that is an outflow (refund) | added to income (`getEntradas` filters by category type only) | excluded with reason `income_outflow`/`refund` |
| Inflow on an expense category | added to the expenses | subtracted from the expenses (refund) |
| Include pending remainder | total − the receipts of the same month only (`'invoice_forecast'`, `Movimentacao.php:235`, receipts subquery `WHERE t.transaction_of_month = :ano_mes` `:260-269`), so payments of earlier months are counted again | total − every native allocation − imported payments (`paidMinor` + `historicalPaymentsMinor`), whichever month they count in |
| Draft bills and draft surplus invoices without payment, cancelled documents | counted when not archived (`'invoice'` rows have no status filter for bills, surplus) | only `issued`, `partially_paid`, `paid` documents count by competence, plus draft customer invoices with `include_pending` (above); the others are excluded lines |
| Taxes withheld by the customer (`taxTotal`) | Akaunting `item_taxes` | LibreFinance `withheldMinor`, prorated |

## Business days

As the legacy (`Helper/Dates.php`, `cmixin/business-day` 1.21.0 with the
holiday list `br-national`, the default of `Dates::__construct`; the
`HOLYDAYS_LIST` of its `.env` is only shown, never passed), a business day
is Monday to Friday except these national holidays, computed in code
(`Domain/Calendar/BusinessCalendar`, no network): New Year (01-01),
Tiradentes (04-21), Good Friday (Easter − 2 days), Labour Day (05-01),
Independence (09-07), Nossa Senhora Aparecida (10-12), All Souls (11-02),
Republic (11-15) and Christmas (12-25). The list's other entries (Easter,
Mother's and Father's Day, the election Sundays) are Sundays. Carnival and
Corpus Christi are not in the list (optional points), nor Black
Consciousness Day (11-20), which the legacy's list version does not hold:
they stay business days, as in the legacy. Used for the member payment
date and the FRRA date of the publication (`addBusinessDays`, counted from
the first day of the month) and for the informative `business_days` and
`possible_hours` of a run (`Carbon::getMonthBusinessDays`).

## Runs

`POST /competences/{YYYY-MM}/runs` assembles the inputs, hashes everything
that can change the result (settings, roles, every input line, work rows,
member terms, kernel version, installed `librecodecoop/impostos` reference,
the sector contacts the entries name)
and:

- returns the existing run when a run of the competence that is not
  superseded has the same hash (`200`, idempotent);
- otherwise stores a new run (`201`): `calculated`, or `blocked` with
  reason codes when the inputs (`customer_cost_without_customer`,
  `receipt_without_customer`, `document_not_found`, `category_not_found`,
  `override_outside_window`, `over_appropriated`, `foreign_currency_event`,
  `unsupported_currency_precision`, `possible_duplicate_cash`,
  `invalid_custom_field_value`, `unknown_production_treatment`,
  `customer_cnpj_unknown`, `customer_cnpj_ambiguous`,
  `customer_sector_unresolved`, `competence_out_of_window`,
  `member_terms_missing`, `member_inactive`, `deduction_without_member`,
  `deduction_note_invalid`) or the kernel
  (`no_eligible_receipts`, `administrative_base_unavailable`,
  `fee_above_base`, `customer_costs_above_receipts`, `negative_production`,
  `mixed_discount_customer`, `no_weighted_hours`, …) refuse the month. A
  blocked run keeps its input lines and no indicators or members (never
  partial results). Earlier `calculated`/`blocked` runs of the competence
  become `superseded`.

Warnings never block; they are stored with the run (`warnings`) and part
of its input hash: `tax_year_boundary`, `foreign_currency_event_overridden`,
`over_appropriated_prior`, `duplicate_cash_acknowledged`,
`custom_fields_unavailable`, `deduction_member_without_production`,
`deduction_not_a_member`.

`POST /runs/{id}/approve` assembles the inputs again and refuses with
`inputs_changed` when the hash differs. When the competence already has an
approved run (calculated or imported), `supersede: true` is required and
that run becomes `superseded`. An approved run is never changed again and
closes the competence's hours (`competence_closed`), and the overrides
(saved or deleted) of every entry it read (also its imported
appropriation lines), and any competence override that sets, changes or
clears a competence when the old effective month, the new one or the
entry's natural month (booking date of an event, due date of a document)
is its revenue month (`competence_closed`). The new effective month is the
one the classifier then counts the entry in, by the same precedence: a
cleared document competence falls back to the document's custom field
competence, else its due month, and takes along its payments without a
competence of their own (to that custom field competence, else their
booking months); a cleared event competence falls back to its journal's
custom field competence, else, for a document payment, its document's
competence (explicit, else custom field), else its booking month. Every
month an entry or such a payment moves to or from is checked, since an
approved run never had a line for money a cleared competence moves into
its month; a cleared competence looks for the entry and those payments
both around the old competence and in every approved month, since an
explicit competence can be far from a booking month. Excluded lines that
only show why a document is absent (`draft`, `cancelled`, `unpaid`) do not
count as read. An override that only says `distinct` is always allowed (it
changes no counting).

Concurrency: calculation, approval, import, override and sector contact changes are
serialized by guard rows (`lfcp_closings`): one per worked competence
holding its approved run and one lock row per workspace, created on first
use by an insert-if-missing in its own statement and then bumped with
`version = version + 1` inside the transaction (row lock on
PostgreSQL/MySQL/MariaDB, write lock on SQLite); a deadlock or lock wait
timeout is `concurrent_change`. Override saves and deletes hold the
workspace lock, and approval reads the overrides again under it
(`inputs_changed` when they differ from the assembled ones).
A calculation re-reads the runs under the competence's lock, so concurrent
calculations of the same inputs return one run. Approval and import read
and change the approved run only under the workspace lock and through a
conditional update of the guard row (`concurrent_change` otherwise, also
for a lost unique-key race); approval then re-reads the appropriation of
the other competences and refuses with `over_appropriated` when a receipt
identity would end above its face value.

Reversals across months after approval: a reversed journal and its
reversal are both excluded from every month they fall in, so a reversal
booked after the month of the original was approved does not change that
approved run (its memory keeps the original as counted); the next
calculation of that month would exclude it (`inputs_changed` for a pending
approval, a new run to approve with `supersede` otherwise), and the money
has to be corrected by recalculating and superseding the approved month.

Statuses: `calculated`, `blocked`, `approved`, `superseded`. Sources:
`calculated`, `imported` (see [HISTORICAL-CLOSINGS.md](HISTORICAL-CLOSINGS.md)).

The memory (`GET /runs/{id}`) has every indicator with its formula
(`lib/Domain/Production/Formulas.php`), every input line with the core ids
it came from (cash event keys, document, journal, category, contact, member;
receipts carry their allocated cost, discount percent and base) and every
member statement (`GET /runs/{id}/members/{memberId}`).

### Member statements in runs

Each member's base (production + surplus share) is settled with
`MemberSettlement` (see "Member withdrawal"), the dependents and capital
deduction of the terms valid in the worked month, and the INSS/IRPF tables
of the **worked** year and month, as the legacy (`anoFiscal`/`mes` from the
worked month, `ProducaoCooperativista.php:566-579`). `librecodecoop/impostos`
works with floats: the taxable gross goes in as `cents / 100` and every
result comes back through `Decimal::cents` (exact shortest float decimal,
rounded half away from zero), the only float boundary
(`ImpostosPayrollTaxes`). When natural persons are paid in another year
(payment = worked month + 2), the run carries the warning
`tax_year_boundary`; as in the legacy (`docs/tax-period-boundary.md`), the
publication refuses such a run (`tax_year_boundary`, see
[PUBLICATION.md](PUBLICATION.md#bills)).

`discounts` = production + annual FRRA − net, `transfer` = net. `other_discounts` =
liquid discounts + advances + capital deduction. `capital` (`capitalCents`)
is the part of `other_discounts` retained as capital (cota parte): the
capital deduction of the terms; imported runs carry the imported
`capital` (see [HISTORICAL-CLOSINGS.md](HISTORICAL-CLOSINGS.md#fields)).
The memory indicator `capital_total` sums it. It changes no other amount.
`liquidDiscountCents` and `advancesCents` are the member's liquid discounts
and advances (null in statements stored before 0.8.0 and in imported
runs); the memory indicators `liquid_discount_total` and `advances_total`
sum them. `annualFrraCents` is the release of the FRRA settlement month (see
[Annual FRRA settlement](#annual-frra-settlement)).

### Member deductions

Version 0.8.0 reads the legacy liquid discounts and advances
(`ProducaoCooperativista::atualizaDescontosLiquido` and
`atualizaAdiantamentos`, `src/Service/ProducaoCooperativista.php:504-543`,
helpers in `src/Service/Akaunting/Document/ProducaoCooperativista.php`:
`updateLiquidDiscounts`/`getLiquidDiscountRows` `:369-458`,
`atualizaAdiantamentos`/`getAdiantamentosParaCooperados` `:711-766`,
`insereLiquidDiscounts`/`aplicaAdiantamentos` `:638-781`; net in
`Document/Values.php::calculaLiquido`). The module reads LibreFinance
documents and cash events of the run's window (never the legacy system), by
the category roles `liquidDiscountCategoryIds` and
`memberAdvanceCategoryIds` (`lib/Domain/Production/MemberDeductions.php`).

| Rule | Legacy | Here |
| --- | --- | --- |
| Month | bills whose `transaction_of_month` (Field Studio, else due month) is the revenue month (`getInicioProximoMes`, worked + 1) | the entry's competence as for every other entry: explicit override, else the `transaction_of_month` custom field, else the due month of a bill (booking month of a journal); `ignore` excludes it |
| Liquid discount: what | bills (`type = bill`) of the descendants of the liquid discount parent category (enabled expense categories, the parent itself excluded), **any status**, not filtered by `archive` | bills of the liquid discount role (the root and its descendants), status draft, issued, partially paid or paid; cancelled ones are excluded lines (`cancelled`) |
| Liquid discount: whose and how much | each bill note line `Cooperado: <name>, CPF: <digits>[,;] Valor: R$ <amount>` names a member by CPF; the first matching line per bill and member counts (`break`), its `Valor` (comma decimals) is the discount; the bill's own amount and contact (the supplier) are not used | a bill whose contact is a member is wholly that member's discount (its total); otherwise (a supplier's bill), since 0.9.2, each row of the bill's **notes** (the imported document notes, `FinanceApi::documents` `notes`) of the legacy pattern `Cooperado: <name>, CPF: <digits>[,;] Valor: [R$ ]<amount>` naming a member's tax id is that member's discount, by the row's amount (Brazilian format: `1.592,65`), the first row per member and bill; a row naming a member whose amount cannot be read (or is not positive) blocks the run (`deduction_note_invalid`, reference `<line key>:note:<row>`); rows naming a tax id of no member are ignored, as in the legacy. When the notes name no member and have no invalid row, each bill **line** whose description names a member's tax id (`CPF:` or `CNPJ:`, punctuation ignored) is that member's discount, by the line's amount, the first such line per member and bill. A bill naming no member is an excluded line (`not_a_member`) with the warning `deduction_not_a_member` (since 0.9.2 for liquid discounts too: never silent) |
| Advance | bills of the advance category (that id only) with status `paid`, `archive = 0`, whose `tax_number` is the member's; amount = the bill amount | bills of the advance role with status `paid` whose contact is the member; amount = the bill total. Unpaid, partially paid, draft and cancelled ones are excluded lines (`unpaid`, `draft`, `cancelled`); one of another contact is excluded (`not_a_member`) with the warning `deduction_not_a_member` |
| Standalone journals | not read | module extension: a journal (no document) paid out on a role category in the month is a deduction of the member its customer names (explicit override `customerContactId`, or `customer_cnpj` custom field); without one it blocks (`deduction_without_member`, or the custom field's `customer_cnpj_unknown`); an inflow is excluded (`refund`), reversed journals too |
| Members deducted | only the members settled in the month (with production) | the same: a deduction of a member without a statement in the run is an excluded line (`member_without_production`) with the warning `deduction_member_without_production` |
| Effect | `liquido = bruto − liquid discount − Σ advances`, then − INSS − IRPF + allowance (natural person), + annual FRRA − capital; INSS and IRPF are computed on the gross (+ annual FRRA) before | the same (`MemberSettlement`); checked against the legacy `Values` vectors (`tests/fixtures/settlement-legacy-v1.json`, random discounts and advances) |
| Negative net | not prevented | not prevented in the run; the publication refuses it (`member_net_not_positive`) |
| PDC | one item per discount (`Desconto líquido` or the leaf category name, description `Categoria: …, Número: …, Data: …`, order 10) and one `Adiantamento` per advance (`Número: …, data: …`, order 20) | one negative line per counted deduction: `Desconto líquido - Número: <bill number>, data: <due date>` and `Adiantamento - Número: …, data: …` (`Lançamento: <journal id>` for a journal), see [PUBLICATION.md](PUBLICATION.md#bills) |

Every document or journal of a role read in the month is a line of the
calculation memory: kind `liquid_discount` or `member_advance` (counted:
`memberId`, `documentId` or `journalId` and `eventKeys`, `contactId`, the
amount, `detail.number`, `dueOn`, `status`, `lineNo` for a supplier's bill
line) or `excluded` with the reason. The member statement
(`GET /runs/{id}/members/{memberId}`) lists the member's ones under
`deductions` (the `work` lines are the hours only). The lines are part of
the input hash: a deduction changed after a calculation makes its approval
`inputs_changed`; after an approval, a new run. As for every entry read by
an approved run, overrides of a counted deduction are closed
(`competence_closed`); excluded `draft`, `cancelled` and `unpaid` lines do
not count as read. The roles are in the hash only when configured, so runs
of workspaces without them keep their earlier hash. Historical closings are
unaffected (their `discounts` stay as imported). The valued production
entries model does not read deductions.

Deduction bills are read by due date within the run's window (the revenue
month ± 3 months, `WINDOW_MONTHS`) or through a payment event in that
window: a bill whose `transaction_of_month` custom field is the revenue
month but whose due date is further away is not read; set an explicit
competence override or fix its due date. An imported advance or liquid
discount bill paid without payment rows (counted at face) and its bank
movement imported as a standalone journal on a role category are paired
as any other duplicate cash (see "Inputs from LibreFinance"): the run
blocks with `possible_duplicate_cash` until one side is overridden with
`ignore` (deducted once) or `distinct` (both deducted); the same holds for
a `historical_payment` without a journal and an unlinked journal.

### Annual FRRA settlement

The legacy (`Helper/Dates.php` `isAnnualFrraSettlement`/`getAnnualFrraDueAtForWork`,
`Akaunting/Document/FRRA.php`, `ProducaoCooperativista::applyAnnualFrra`,
`AnnualFrraSettlement::prepare`, `Values::applyAnnualFrra`/`calculaImpostos`,
`ProducaoCooperativista.php` in `Service/` `:495-507`):

- **Which month.** The payment month of a worked month is the worked month
  + 2 (the scheduled payment, never the day of the calculation). The worked
  month whose payment month is the FRRA payment month
  (`AKAUNTING_FRRA_MES_PADRAO`, default 12; here the publication setting
  `frraPaymentMonth`) settles the year: with December, the work of October.
- **What is released.** Each monthly FRRA (base / 12) of a natural person
  is an item `FRRA` "Referente ao ano/mês: <revenue month>" of one draft
  accumulator per member and FRRA date (`FRRA_<CPF>-<YYYY-12>`); the year
  holds the eleven worked months before the settlement month (paid from
  January to November of that year). In the settlement month the PDC
  releases every item of the accumulator plus the month's own reserve
  (added as one more item when absent; duplicated competences, negative
  reserve items or items without a competence are refused), minus the
  manual compensation items `FRRA — Compensação de exercícios anteriores`.
  The release is the cents sum of those items.
- **Taxation.** The release is remuneration of the month, not a new
  distribution: base, allowance (20%) and the month's own 1/12 reserve stay
  those of the production; taxable gross = gross + release; INSS and IRPF
  are the monthly tables (no 13th-salary table) of the **payment date's**
  year and month (`settlementTaxYear/Month`), on that taxable gross, with
  the member's dependents; net = gross − discounts − advances − INSS − IRPF
  + allowance + release − capital.
- **Who.** Natural persons (11-digit tax id) only; a legal entity has no
  FRRA. Only the members in the settlement month's production get a PDC: the
  accumulator of a member without production in that month is not released
  by the closing.
- **On the PDC.** The accumulator draft becomes the PDC (same document,
  updated; no FRRA document is published in that month, `FRRA::save`
  refuses), with the gross production, one FRRA line per competence, the
  allowance, INSS and IRRF withheld and the discounts. Once the closing PDC
  exists no further reserve of that year is created.

Here, in a run whose worked month is the settlement month:

- the sources are the **approved** runs (calculated or imported) of the
  eleven worked months before it (`frraSettlement`); each natural person of
  the month gets one line `frra_release` per source run with a reserve
  (amount = that run's `frraCents` for the member; detail: source run,
  worked and revenue months, `calculated`/`imported`). An imported closing
  carries a reserve only with its optional `frra` field
  ([HISTORICAL-CLOSINGS.md](HISTORICAL-CLOSINGS.md#fields)); without it
  nothing is released for it (warning `frra_source_without_reserve`);
- `annual_frra` (`annualFrraCents`) = Σ those lines + the month's own
  `frra`; taxable = gross + `annual_frra`; INSS and IRPF with the tables of
  the payment month (worked + 2: `taxYear`, `taxMonth`); net = gross +
  `annual_frra` − INSS − IRPF + allowance − other discounts. Same
  `MemberSettlement` as the legacy parity vectors (the legacy test vector is
  `MemberSettlementTest::testLegacyAnnualFrraVector`);
- the memory indicator `frra_release_total` sums `annual_frra`; the other
  months keep `annualFrraCents` null and their input hash;
- the sources (run ids, months, each natural person's FRRA) and the FRRA
  payment month are part of the input hash, and the approval reads them
  again under the workspace lock (`inputs_changed` when a month of the year
  was approved, superseded or imported meanwhile);
- warnings: `frra_source_missing` for a month of the year without an
  approved run (its reserve, if published, stays an FRRA bill paid untaxed),
  `frra_member_not_settled` for a natural person with a reserve in the year
  who is not in the settlement month (the legacy does not release it
  either; its published FRRA bills stay);
- once the settlement month has an approved run, a run of a month of that
  year with a natural person's reserve is not approved
  (`409 frra_year_settled`, legacy "A fatura de fechamento anual já
  existe"). Imports are not checked;
- not reproduced: the manual compensation items of the accumulator (no
  such input in the module) and the reuse of a consolidated PDC's manual
  deductions (`annualSourceIsProduction`).

## Valued production entries model

With the workspace setting `productionModel = valued_entries`
([PRODUCTION-ENTRIES.md](PRODUCTION-ENTRIES.md)) a run does not distribute
revenue. For the worked competence:

- production of a member = Σ `amountCents` of the member's valued entries
  of the competence, all sources;
- that production is settled exactly as a distributed base is (see "Member
  withdrawal" and "Member statements in runs"): FRRA and allowance per the
  settings, gross, INSS and IRPF of the worked year and month, the capital
  deduction of the member terms valid in the month, net;
- no receipt, cost, custom field or override is read; no administrative
  fee, reserve, surplus or distribution kernel; `surplus` is 0;
- the imported hours (CSV or Kimai) are shown as information only: lines
  `work_info` (amount 0) and the statement's `seconds`; they never change
  money. `shifts` of a statement is the sum of the member's entry units of
  kind `shifts` when it is whole, null otherwise.

The run's kernel is `lfcp-valued-1`; its revenue competence is still the
month after the worked one, so the payment calendar and the bill numbers of
the publication are the same as in the revenue model.

Blockers (blocked run, no results): `no_valued_entries` (reference: the
competence), `entry_member_not_found` (a member no longer in the module),
`member_terms_missing` and `member_inactive` (no terms valid, or inactive,
in the worked month), `entry_contact_not_found` (a client contact no longer
in LibreFinance). The warning `tax_year_boundary` is the same as in the
revenue model.

Calculation memory:

| Indicator | Unit | Formula |
| --- | --- | --- |
| `valued_production_total` | cents | `sum(lines[valued_entry].amount)` |
| `valued_entry_count` | count | `count(lines[valued_entry])` |
| `valued_member_count` | count | members with entries |
| `valued_source_total:<source>` | cents | `sum(lines[valued_entry of the source].amount)` |
| `worked_seconds` | seconds | `sum(lines[work_info].seconds)`, information only |
| `distributed_total` | cents | `sum(members.production)` |
| `capital_total` | cents | `sum(members.capital)` |

Lines: one `valued_entry` per entry (key `entry:<sha1(source NUL
externalKey)>`, member, contact, amount; detail `source`, `externalKey`,
`contractRef`, `units`, `unitsKind`, `evidenceRef`), then the `work_info`
lines. The member formula `production` reads
`sum(lines[valued_entry of the member].amount)`. A member statement
(`GET /runs/{runId}/members/{memberId}`) adds `valued`: the member's entries
summed per client contact, contract reference and units kind (`units`,
`entryCount`, `amountCents`).

The input hash covers the kernel, the `librecodecoop/impostos` reference,
the competences, the settings (with the model), a digest of the entries,
the member terms, every line, the blockers and the warnings. The approval
reads the entries again under the competence's lock (`inputs_changed` when
they changed). Runs of the revenue model keep their earlier hash: the model
is not part of it.

## Not covered by the kernel

Eligibility of each receipt, reading LibreFinance data and approvals are the
run layer above (`lib/Service/Production`); publication of payables is
described in [PUBLICATION.md](PUBLICATION.md).
