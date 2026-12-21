<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Publication of approved runs

An approved calculated run is published as LibreFinance **bills** (open payables) through
`FinanceApi::createModuleBills` (LibreFinance core ≥ the module bill write API; an older core answers
`422 core_bill_api_unavailable`). The module never writes core tables. The bills are ordinary native
bills: they are listed, paid, allocated and reported in LibreFinance like any other bill and carry the
module marker (`createdByModule`).

Legacy references are to the `producao-cooperativista` sources (`src/`), LibreCode profile:
`Service/Cooperative/LibreCode/LibreCodeAkauntingPublisher.php::publish()` (`:57-160`).

The capital retained from the members is not part of the bills; it is recorded separately as journals, see
[CAPITAL-RETENTION.md](CAPITAL-RETENTION.md).

## Settings

`GET`, `PUT /settings/publication` (stored with the production settings in `lfcp_settings`; save the
production settings first, `422 settings_not_configured`). Saving the production settings keeps them.

| Field | Default | Legacy |
| --- | --- | --- |
| `productionCategoryId` | — (required to publish) | `AKAUNTING_PRODUCAO_COOPERATIVISTA_CATEGORY_ID` (`ProducaoCooperativista.php:598`) |
| `frraCategoryId` | — (required when a member has FRRA) | `AKAUNTING_FRRA_CATEGORY_ID` (`FRRA.php:135`) |
| `taxCategoryId` | — (required when INSS or IRPF was withheld) | `AKAUNTING_IMPOSTOS_INSS_IRRF.categoryId` (`Taxes/Tax.php:133`) |
| `inssContactId`, `irpfContactId` | — (required when that tax was withheld) | `AKAUNTING_IMPOSTOS_INSS_IRRF.contactId` (one contact, `Taxes/Tax.php:146`) |
| `paymentBusinessDays` | `5` | `DIA_UTIL_PAGAMENTO`, `Dates::$pagamentoNoDiaUtil` (`Helper/Dates.php:46`) |
| `frraPaymentMonth` | `12` | `AKAUNTING_FRRA_MES_PADRAO` (`Dates::$pagamentoFrraMesPadrao`) |
| `country` | `BR` | — (Akaunting had none) |
| `productionPrefix`, `frraPrefix` | `PDC_`, `FRRA_` | `whoami` of `ProducaoCooperativista`, `FRRA` |
| `inssPrefix`, `irpfPrefix` | `INSS_`, `IRRF_` | `whoami` `INSS_IRRF` of `Taxes/InssIrpf.php:36` |

Categories must be active **leaf expense** categories, contacts active contacts that may receive a bill
(checked through `FinanceApi`); the four prefixes must differ.

## Routes

| Route | Purpose |
| --- | --- |
| `POST /runs/{runId}/publish` | Publish (`201`); a repeated call returns the publication (`200`); after an interrupted call it completes it |
| `POST /runs/{runId}/unpublish` `{reason}` | Void the bills (`FinanceApi::voidModuleBills`); refused by the core while any bill is paid, allocated or settled (`409 invoice_not_cancellable`, `invoice_has_dependents`) |
| `GET /runs/{runId}/publication` | Every publication of the run, newest first, with the planned and the created bills |

Only an **approved calculated** run is published (`409 run_not_approved`, `run_imported`). A competence
has at most one active (pending or published) publication: a superseding run is published after the
superseded run's publication was withdrawn (`409 competence_already_published`). Core errors are
surfaced with their codes (`invoice_number_conflict`, `fiscal_period_closed`, `category_not_leaf`, …).

## Bills

All amounts come from the run's member statements (`lfcp_run_members`), never recalculated.

| Bill | Number | Contact, category, due | Lines | Legacy |
| --- | --- | --- | --- | --- |
| Member production, one per member with gross, allowance or a released FRRA | `PDC_<taxId>-<revenue month>` | member's contact, production category, payment date | `Bruto produção` = gross, with the INSS and IRRF withheld recorded on it (codes `INSS`, `IRRF`); `Ajuda de custo` = allowance; the other discounts as negative lines: one `Desconto líquido - Número: <bill>, data: <due date>` per liquid discount and one `Adiantamento - Número: <bill>, data: <due date>` per advance counted by the run (`Lançamento: <journal id>, data: <booking date>` for a journal; see [CALCULATION.md](CALCULATION.md#member-deductions)), then `Integralização de cota parte` = the capital part (`capitalCents`, the capital deduction of the terms) when > 0. The lines must add up to the statement (`422 publication_inconsistent_run` otherwise). A statement stored before 0.8.0 (no liquid discount nor advance recorded) keeps one `Descontos (adiantamentos, desconto líquido)` line for other discounts − capital. In the FRRA settlement month, the released FRRA lines and the FRRA bills already published as negative lines (see below). Total = the member's net (in the settlement month, less those FRRA bills) | `ProducaoCooperativista.php:569-581` (number), `:592-635` (category, notes, `Bruto produção`, `Ajuda de custo`), `ADocument.php:279-294` (INSS/IRRF items), `:638-662`, `:768-781` (discounts, advances) |
| FRRA, one per natural person with a reserve, except in the FRRA settlement month | `FRRA_<taxId>-<revenue month>-M` | member's contact, FRRA category, FRRA payment date | `FRRA Referente ao ano/mês: <revenue month>` = the month's FRRA | `FRRA.php:53-65`, `:129-155` |
| INSS withheld | `INSS_<revenue month>` | INSS contact, tax category, payment date | one line per member, `INSS Documento: <PDC number>` | `Taxes/InssIrpf.php:53-87` |
| IRPF withheld | `IRRF_<revenue month>` | IRPF contact, tax category, payment date | one line per member, `IRRF Documento: <PDC number>` | idem |

Bills are ordered by kind, then by member id. Notes follow the legacy notes (`Produção realizada no mês`,
`Competência`, `Notas dos clientes pagas no mês`, `Dia útil padrão de pagamento`, `Previsão de pagamento no
dia`, `Base de cálculo`, `FRRA`, `Critério competência FRRA: financeira`) plus the run and revision; the
reference of each bill is `lfcp:run:<runId>:r<revision>:<member:id|frra:id|inss|irpf>`.

**Dates.** `issueOn` is the publication date (the legacy `getDataProcessamento`, never backdated). The
payment month is the worked month + 2 (the month after the revenue month). The payment date is the
calendar `paymentDay` of the production settings when set, otherwise `paymentBusinessDays` business days
after the first day of the payment month (`Dates::getDataPagamento`, `Helper/Dates.php:138-157`, Carbon
`addBusinessDays`, business days skipping the Brazilian national holidays of the legacy `br-national`
list, see [CALCULATION.md](CALCULATION.md#business-days)); the FRRA date is the same business day of `frraPaymentMonth` in the payment month's
year, or the next year when the payment month is later (`getAnnualFrraDueAtForWork`, `:121-130`). A date
before `issueOn` becomes `issueOn`, as in the legacy.

**Tax year.** As the legacy `TaxYearPublicationGuard` (`TaxYearPublicationGuard.php:21-34`, called at
`LibreCodeAkauntingPublisher.php:66-76` with `getDataPagamento`, the scheduled payment or the processing
day when later), a run with a natural person with gross production whose payment date (`dueOn` =
max(scheduled payment, `issueOn`)) falls in another calendar year than the worked month is refused
(`409 tax_year_boundary`): the IRPF used the worked month's table. A late publication of a past month
whose payment date slips into the next year is refused too.

**Annual FRRA settlement.** In the legacy, when the payment month is the FRRA payment month
(`Dates::isAnnualFrraSettlement`, `Helper/Dates.php:132-136`) no FRRA bill is published
(`LibreCodeAkauntingPublisher.php:109`, `FRRA::save` refuses: "Na última folha do exercício, o FRRA deve
integrar a produção") and the year's reserve is released inside the taxed production bill
(`applyAnnualFrra`): the draft accumulator `FRRA_<CPF>-<YYYY-12>` is turned into the PDC, so the reserve
is paid once, taxed, by the PDC. The runs compute the release
([CALCULATION.md](CALCULATION.md#annual-frra-settlement)); in that month the publication:

- publishes **no FRRA bill** (the month's own reserve is released at once);
- adds to the member's PDC, after `Bruto produção`, one positive line `FRRA Referente ao ano/mês:
  <revenue month>` per released month (the earlier months, then the month itself), as the legacy
  accumulator items; INSS and IRRF are withheld on `Bruto produção` and, when they exceed it, continue
  on the FRRA lines (a line never withholds more than its amount); notes `FRRA liberado no fechamento
  anual` and `FRRA já publicado em faturas FRRA`;
- the earlier months' reserve is already an issued FRRA bill of each monthly publication (due on the
  same FRRA date): each such bill becomes a negative line `FRRA pago na fatura <number>` of the PDC, so
  the PDC plus those bills pay the member's net once (deviation: the legacy had one draft, here the
  monthly bills stay as they are and are counted as paid by the release). Every calculated month of the
  year with a release must therefore be published, with the member's FRRA bill of the same amount
  (`409 frra_source_not_published` otherwise: publish the months in order); an imported closing has no
  bill here, so its reserve is paid by the PDC;
- a publication whose FRRA bills an active settlement publication counts as paid cannot be unpublished
  (`409 frra_year_settled`): unpublish the settlement month first;
- a run calculated before 0.8.1 (or for another `frraPaymentMonth`) whose release does not match the
  current FRRA month is refused (`409 frra_annual_settlement`): calculate it again;
- the PDC total is the net minus the FRRA bills already published: when they pay all of it the
  publication is refused (`422 member_net_not_positive`).

**Blocking members.** A member with production or allowance but a net ≤ 0 (`422
member_net_not_positive`), or a member without a LibreFinance contact, refuses the **whole**
publication: nothing is created for the other members (all or nothing); correct the member and
recalculate.

**Numbers and personal data.** As in the legacy, production and FRRA bill numbers carry the member's
CPF/CNPJ (`PDC_<taxId>-…`), which makes the CPF of natural persons visible wherever bill numbers are
listed or exported. This keeps legacy parity and lookups; under the LGPD a future setting could number them
by member id instead.

## Idempotency and recovery

The key is `lfcp:run:<runId>:r<revision>`. Publishing stores the exact request as a **pending**
publication (`lfcp_publications`) under the competence's guard row, commits, calls the core outside any
open transaction, then records the result (**published**, one `lfcp_publication_bills` row per bill). If
the response is lost or the recording fails, the pending row stays and the next call sends the same
request under the same key: the core replays it and the result is recorded. When the core refuses the
request itself (it creates all or nothing), the pending row is dropped and the next call plans again
under the same revision; errors raised before the core looks at the key (permissions, module state,
`idempotency_conflict`) and transient ones (`concurrent_change`) keep it. The response is `201` when the
core created the bills and `200` when it replayed them. Unpublishing a pending publication the core never
accepted (`module_bills_not_found`) just marks it voided, and only while it is still pending (`409
concurrent_change` when its publish recorded the bills meanwhile: a retry voids them). If that publish was
still inside the core call, it finds its row voided after recording the bills and voids them itself
(`voidModuleBills`, idempotent), so a later revision never doubles the payables.

**Revisions.** Cancelled bill numbers stay reserved in the core, so every later publication of the
competence (the same run again, or a superseding run) takes the next revision and every number gets
`-R<revision>` (`PDC_<taxId>-2026-07-R2`); revision 1 has no suffix.

## Payment batch

`GET /runs/{runId}/payment-batch/preview` lists, for the run's **published** publication (`409
run_not_published` otherwise), each member's production (PDC) bill with its current status and open
amount read from LibreFinance (`FinanceApi::documents`) and the member's preferred payment destination,
masked (`FinanceApi::payeeDestinationStatus`). A bill is payable while it is `issued` or `partially_paid`
with an open amount.

`POST /runs/{runId}/payment-batch` `{connectionId, counterAccountId, scheduledAt, description?,
bankScheduling?, excludeWithoutDestination?, again?}` creates a **draft** batch with
`FinanceApi::createPaymentBatchFromPayables`: one item per payable bill (`invoiceId`, no amount, so
LibreFinance pays the open amount it computes), the member's preferred destination, the chosen counter
account and, for a Pix key, the member's CPF/CNPJ as the expected payee. Nothing is submitted, approved
or sent: a person submits the batch on the payments screen and the approval rule decides who approves
it.

- Members with a payable bill and no active destination refuse the request (`422
  members_without_destination`, listing them) unless `excludeWithoutDestination` is true; the batch then
  records who was left out. Nothing payable is `422 payment_batch_empty`.
- The full destination is read only when the caller may read payment destinations (`payees.read`);
  otherwise the request is `403 payees_read_required`.
- A request is stored as pending (`lfcp_payment_batches`) under the competence's guard row, then gets the
  batch id. A second request returns that batch (`200`) unless `again` is true (after the batch was
  cancelled in LibreFinance). A pending request blocks another one (`409 payment_batch_in_progress`) for
  10 minutes; after that it no longer blocks but its row is kept, so a request that completes late still
  records its batch on its own row. LibreFinance refuses a bill that is already in a live batch
  (`409 payable_in_other_batch`), so a lost or repeated request never pays a member twice.
- A core refusal (bank connection, counter account, capability, schedule) leaves nothing stored. If the
  batch is created but recording it fails, its id is logged; the draft is on the payments screen.
- With a LibreFinance core without these methods the endpoints answer `422 core_payment_api_unavailable`.

## Deviations from the legacy

| Legacy | Here |
| --- | --- |
| Draft Akaunting documents, updated in place on a new calculation (`ADocument::persistDocument`) | Issued (open) native bills, immutable; a new calculation is published after an unpublish, under a new revision and numbers |
| One FRRA document per member and year (`FRRA_<taxId>-<YYYY-12>`), a draft accumulating one item per month (`FRRA.php:53-65`, `:106-127`) | One FRRA bill per member and month, due on the FRRA date; `-M` keeps the number apart from legacy accumulators |
| Annual settlement: in the FRRA month the accumulator draft becomes the PDC, the reserve released and taxed inside it (`applyAnnualFrra`, `LibreCodeAkauntingPublisher.php:109`) | Released and taxed in the run and on the PDC the same way; the monthly FRRA bills already published stay and are negative lines of the PDC (counted as paid), so the months of the year are published before the settlement (`frra_source_not_published`); manual compensation items of the accumulator are not read |
| One INSS+IRRF bill to one contact, numbered by due date (`INSS_IRRF_<YYYY-MM-DD>`, `ADocument.php:136`) | One bill per tax and government contact, numbered by revenue month (a due date shared by two late publications would collide) |
| Discounts as separate items (`Desconto líquido` per discount bill, named after the leaf category, description `Categoria: …, Número: …, Data: …`; `Adiantamento` per advance, `Número: …, data: …`; capital social) | Separate negative lines too: `Desconto líquido - Número: …, data: …` per liquid discount (per member line of a supplier's bill), `Adiantamento - Número: …, data: …` per advance, and the capital part (`Integralização de cota parte`); a bill line has a description only, so the category name is not repeated. Runs calculated before 0.8.0 keep one `Descontos (adiantamentos, desconto líquido)` line |
| Capital social retained on the PDC | Recorded on the bill line; posted separately as retained capital to regularise ([CAPITAL-RETENTION.md](CAPITAL-RETENTION.md)) |
| Company taxes on customer invoices (`IrpfRetidoNaNota`, `Cofins`, `Pis`, `Iss`, `:121-159`) and contact creation in Akaunting (`CooperadoContactRegistry`) | Not part of a run: not published; members are linked to existing LibreFinance contacts |
| Bills of a CNPJ member (`> 11` digits) skip FRRA and withholding | Same (the run statements carry none) |

The module bills carry no journal: the payment, as for any LibreFinance bill, posts it.
