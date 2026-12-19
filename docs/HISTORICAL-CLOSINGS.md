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
approved with `supersede: true`.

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
  another key or calculated is `409 competence_already_approved`.
- **Consistency**: `production − discounts = net` for each member (when
  `discounts` is omitted it is derived); optional `totals` must equal the
  sums of the members.
- Earlier unapproved calculated runs of the competence become superseded.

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
| `externalKey` | (parameter) | no | 1–64 of `A-Z a-z 0-9 . _ : / -`, default the competence |
| `totals` | — | no | object with any of `production`, `discounts`, `net`, `transfer`, `inss`, `irpf` |

Money is in reais (BRL), never floats internally: `1234.56`, `1234,56`,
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

Add a `Competência` column, or send one file per competence with the
`competence` parameter. Example (synthetic):

```csv
Competência;Cooperado;Plantões;Horas;Produção;Descontos;Líquido;Repasse
2025-03;123.456.789-09;4;48;1.200,00;200,00;1.000,00;950,00
2025-03;11.222.333/0001-81;;12;300,00;0,00;300,00;300,00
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
          "discounts": "200.00", "net": "1000.00", "transfer": "950.00"},
        {"memberId": 2, "hours": "12", "production": "300.00", "net": "300.00"}
      ]
    }
  ]
}
```

Response: `{source, closings: [{competence, externalKey, runId, replayed,
memberCount}]}`. The run memory has the indicators `imported_production`,
`imported_discounts`, `imported_net`, `imported_transfer`,
`imported_shifts`, `member_count` and `worked_seconds`.
