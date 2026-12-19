<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Historical closings import

Competences already closed in another system (the legacy ETL, a
spreadsheet, another cooperative's tool) are imported as read-only
**approved runs** with `source: imported`. They close the competence (hours
can no longer be imported for it), appear in `GET /runs` with their member
statements and are never recalculated. Replacing one needs a calculated run
approved with `supersede: true`, or a corrected import with `replace: true`
(see [Replacing an imported closing](#replacing-an-imported-closing)).

```
POST /apps/librefinance_coop_production/api/spaces/{spaceId}/closings/import
```

Manager role (module gate). Parameters:

| Parameter | Meaning |
| --- | --- |
| `source` | Identifier of the other system: 1–32 of `a-z 0-9 . _ -`, e.g. `coop-na-mao` |
| `closings` | JSON closings (below), or |
| `csv` | CSV text (below); without `closings` and `csv`, a multipart `file` |
| `competence` | For a CSV without a competence column: the competence of every row |
| `externalKey` | For a CSV: the external key of every competence (default: the competence) |
| `replace` | `true` to replace the imported closing of each competence whose content differs (default `false`) |

## Rules

- **Members** are matched by module member id or by CPF/CNPJ (check digits
  verified, punctuation ignored) among the members of the workspace. Names
  are not accepted. A member may be inactive (history).
- **All or nothing.** Every row of every competence is validated first;
  any error refuses the whole request with `422 invalid_import` and the list
  of errors (`row`, `column`, `code`, `reference` = competence). For a CSV,
  `row` is the record number (header = 1); for JSON, the member's position
  from 1 (0 = the closing itself).
- **Idempotent** by (workspace, competence, `source`, external key): the
  same content again is a replay (`replayed: true`, `200` when nothing new
  was written); different content with the same key is `409
  import_conflict`. A competence that already has an approved run under
  another key or calculated is `409 competence_already_approved`. Both are
  accepted as a replacement with `replace: true` (below).
- **Consistency**: `production − discounts = net` for each member (when
  `discounts` is omitted it is derived); optional `totals` must equal the
  sums of the members; `capital`, when given, is ≥ 0 and at most the
  member's discounts (`negative_capital`, `capital_above_discounts`);
  `frra`, when given, likewise (`negative_frra`, `frra_above_discounts`).
- Earlier unapproved calculated runs of the competence become superseded.
- **Appropriations** (JSON only, optional): the receipts the closing
  already distributed, `appropriations: [{"documentId": 41, "cents":
  120000}, {"eventKey": "journal:77", "cents": 5000}]` — a LibreFinance
  document id (identity `document:<id>`) or the cash event key of a
  standalone income journal, `journal:<id>` only (identity
  `event:journal:<id>`; payments of a document are appropriated by its
  document id), each at most once, `cents` a positive integer. They are
  stored as receipt lines of the imported run (`appropriation:<identity>`,
  memory `imported_appropriated`) and later calculated runs of other
  competences never distribute those cents again (the appropriation
  ledger); an override of an appropriated document or journal is refused
  (`competence_closed`) like one of an entry a calculated approved run
  read. The face value is not checked at import (the import does not read
  LibreFinance): when other approved runs already distributed the face
  value or more, a calculation excludes the receipt
  (`already_appropriated`; above the face also the warning
  `over_appropriated_prior`), never blocking the month for good.
- **Concurrency**: the import checks and records the approved run of each
  competence under the same workspace lock and guard rows as an approval
  (`409 concurrent_change` when a concurrent writer won, a deadlock or a
  lock wait timeout); the replay check runs again under the competence's
  lock, so a concurrent import of the same key is reported as a replay.

## Replacing an imported closing

A closing imported with a mistake (e.g. without the `capital` column) is
corrected by importing it again with `replace: true`, under the same or
another external key. For each competence of the request:

- the same content as the key's approved run is still a replay
  (`replayed: true`, nothing written), so a repeated replacement is
  idempotent;
- otherwise, when the competence is closed by an **imported** run, a new
  approved imported run closes it and the old run becomes `superseded`
  (`supersededBy` = the new run, `supersededAt`), keeping its content, key
  and member statements as the audit trail, as an approval with
  `supersede` does. The response lists the old run as `replacedRunId`;
- the old run must have no active capital retention (pending or posted:
  `409 closing_has_retention`; void it first) and no active publication
  (`409 closing_published`; imported runs are never published, so this only
  guards future data);
- the replacement must repeat the old run's `appropriations` identically
  (same receipts, same cents; `409 closing_appropriations_changed`
  otherwise): the superseded run's appropriation ledger stops counting, so
  a different one would let receipts it already distributed be distributed
  again. The CSV form cannot carry appropriations, so a closing imported
  with appropriations can only be replaced by JSON with the same
  appropriations;
- a competence closed by a **calculated** run is refused
  (`409 closing_not_imported`); a competence without an approved run is
  simply imported.

The checks run before anything is written and again under the workspace
lock and the competence's guard row (the same locks as the import, an
approval and a retention), and the whole request is one transaction: any
refusal writes nothing. Manager role (module gate), like the import.

An imported closing's `capital` can be recorded in LibreFinance as retained capital to regularise, like a
calculated run's: see [CAPITAL-RETENTION.md](CAPITAL-RETENTION.md).

## Fields

| Field (JSON) | CSV column (case and accents ignored) | Required | Format |
| --- | --- | --- | --- |
| `competence` | `Competência` / `competence` | yes (CSV: or the `competence` parameter) | worked month `YYYY-MM` |
| `memberId` or `taxId` | `Cooperado` / `member` / `member_id` / `cpf` / `tax_id` | yes | member id (up to 10 digits) or CPF/CNPJ |
| `hours` | `Horas` / `hours` | yes | decimal hours (`160`, `160.5`, `160,5`) or `h:mm[:ss]` |
| `shifts` | `Plantões` / `shifts` | no | non-negative integer |
| `production` | `Produção` / `production` | yes | money, ≥ 0: the member's production (base before discounts) |
| `discounts` | `Descontos` / `discounts` | no | money: everything withheld (taxes, FRRA, deductions) |
| `net` | `Líquido` / `net` | yes | money: production − discounts |
| `transfer` | `Repasse` / `transfer` | no | money: what was actually transferred |
| `inss` | `INSS` | no | money |
| `irpf` | `IRPF` | no | money |
| `capital` | `Cota parte` / `Capital` | no | money, ≥ 0 and ≤ `discounts`: the part of the discounts retained as capital (cota parte) integralization. It does not change production, discounts or net; stored as the member statement's `capitalCents` (calculated runs: the capital deduction of the member terms), summed in the memory indicator `capital_total`. Absent = 0 |
| `frra` | `FRRA` | no | money, ≥ 0 and ≤ `discounts`: the FRRA reserve (1/12) the closing retained from a natural person. It does not change production, discounts or net; stored as the member statement's `frraCents`. The annual FRRA settlement month releases it with the reserves of the calculated runs of its year ([CALCULATION.md](CALCULATION.md#annual-frra-settlement)). Absent = unknown: nothing is released for that closing (warning `frra_source_without_reserve` on the settlement run) |
| `externalKey` | (parameter) | no | 1–64 of `A-Z a-z 0-9 . _ : / -`, default the competence |
| `totals` | — | no | object with any of `production`, `discounts`, `net`, `transfer`, `inss`, `irpf`, `capital`, `frra` |
| `appropriations` | — | no | list of `{documentId, cents}` or `{eventKey, cents}` (see Rules) |

Money is in reais (BRL), never floats internally (JSON values may be
numbers or strings; booleans, objects and lists are refused): `1234.56`, `1234,56`,
`1.234,56` or `1,234.56`; at most two decimals; a lone separator followed
by three digits (`1.234`) is ambiguous and refused. No currency symbol.
JSON numbers are read as decimal reais (`300` = R$ 300,00). The CSV
delimiter (`;`, tab or `,`) is detected from the header; a UTF-8 BOM is
ignored; blank lines are skipped. Limits: 5 MiB, 120 competences, 2000
members per competence.

## Coop na Mão

A converter for Coop na Mão writes one row per member and competence with
these columns, which map one to one:

| Coop na Mão | Field |
| --- | --- |
| Cooperado | `member` (write the CPF/CNPJ or the module member id, not the name) |
| Plantões | `shifts` |
| Horas | `hours` |
| Produção | `production` |
| Descontos | `discounts` |
| Líquido | `net` |
| Repasse | `transfer` |
| Cota parte | `capital` (optional: the part of Descontos retained as cota parte) |

Add a `Competência` column, or send one file per competence with the
`competence` parameter. Example (synthetic):

```csv
Competência;Cooperado;Plantões;Horas;Produção;Descontos;Líquido;Repasse;Cota parte
2025-03;123.456.789-09;4;48;1.200,00;200,00;1.000,00;950,00;50,00
2025-03;11.222.333/0001-81;;12;300,00;0,00;300,00;300,00;
```

## JSON example (synthetic)

```json
{
  "source": "coop-na-mao",
  "closings": [
    {
      "competence": "2025-03",
      "externalKey": "cnm-2025-03",
      "totals": {"production": "1500.00", "net": "1300.00"},
      "members": [
        {"taxId": "123.456.789-09", "hours": "48", "shifts": 4, "production": "1200.00",
          "discounts": "200.00", "net": "1000.00", "transfer": "950.00", "capital": "50.00"},
        {"memberId": 2, "hours": "12", "production": "300.00", "net": "300.00"}
      ]
    }
  ]
}
```

Response: `{source, closings: [{competence, externalKey, runId, replayed,
status, memberCount, replacedRunId}]}`; `status` is the run's current status
(a replay of a closing later replaced by a calculated run approved with
`supersede` reports `superseded`); `replacedRunId` is the imported run a
`replace` superseded, `null` otherwise. The run memory has the indicators
`imported_production`, `imported_discounts`, `capital_total`, `imported_net`,
`imported_transfer`, `imported_shifts`, `member_count`, `worked_seconds`
and `imported_appropriated`. Imported runs are never published as bills;
the capital part can be posted as retained capital to regularise (see
docs/CAPITAL-RETENTION.md).
