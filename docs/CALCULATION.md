<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Cooperative production calculation

The kernel (`lib/Domain`) is pure: no database, HTTP or financial writes. It
receives classified inputs for one competence and returns the calculation
memory. The rules are those of the LibreCode `producao-cooperativista` ETL and
are checked against its golden vectors and its `Values` class.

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
| Internal customer contract = the month's total on all internal customers (a manual contract takes precedence) | lines 242-250, 264 |
| Kimai `budgetType` (monthly or lifetime budget) is ignored: `timeBudget` is the month's budget | `src/Service/Kimai/Source/Projects.php:66-69`, `Customers.php:69-72` |
| Customer contract when a manual one exists: the manual contract takes precedence; the Kimai-derived one is kept underneath and applies again once the manual one is cleared (`lib/Domain/Hours/ContractedHours.php`) | not in the legacy (no manual contracts) |

Deviations from the legacy (intended):

| Rule | Legacy | Here |
| --- | --- | --- |
| Entry that begins in the month and ends after its last second (crosses the month end) | dropped: every hours query requires `t.begin >= first day` and `t.end <= last day 23:59:59` (lines 248-249, 270-271, 364-365, 391-392), so the hours are lost in both months | counted whole in the competence of its begin (`KimaiTimesheetMapper`) |
| Ordering of user aliases for the customer's first row | MariaDB `ORDER BY` with the table's case-insensitive collation (`*_general_ci`: case- and accent-insensitive weights) | `mb_strtoupper` (the collation compares uppercase weights) then byte order (`strcmp`), ties by user ID (`LegacyHoursRules::contracts`): same order for ASCII aliases, symbols such as `_` included; aliases that differ only by accents or by letters the collation folds differently may sort differently |

Open for the calculation slice (slice 5):

- Revenue filter on external hours: the legacy counts external hours only of
  customers with an income in the revenue month (`clientesContabilizaveis`,
  lines 299-309, used at line 390: `c.vat_id IN (contabilizaveis)`, receipts
  from `Movimentacao::getEntradasClientes`). The hours import stores every
  external customer's countable hours; the filter needs the eligible
  receipts and belongs to the slice that reads them for the kernel.

Questions for the maintainer (legacy kept as is until decided):

- A customer with several budgeted projects takes the contract of one
  project only (the first row's), not their sum; which project depends on
  the alphabetical order of the users' aliases, and when that user worked
  projects of different contracts the SQL order is undefined. Is that
  intended?
- With several internal customers, each carries the total of all internal
  hours as its contract, so internal contracts are counted more than once in
  the underwork ratio. Is that intended?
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
| Taxable gross | gross + annual FRRA paid in the settlement |
| INSS, IRPF | official tables (`librecodecoop/impostos`) of the work year, or of the payment year for an annual settlement |
| Net | gross − liquid discounts − advances − INSS − IRPF + allowance + annual FRRA − capital deduction |

A legal entity (CNPJ) receives the whole base as gross, with no FRRA,
allowance or withholding. Every value is rounded to cents, ties away from
zero, before it composes the next one.

## Not covered by the kernel

Eligibility of each receipt (paid status, partial receipts, appropriation
across competences, "include even if unpaid", "ignore in production"),
reading LibreFinance data, approvals and publication of payables are separate
module layers.
