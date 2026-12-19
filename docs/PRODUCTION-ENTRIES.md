<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Valued production entries

Some cooperatives do not split the month's receipts among the members: they
pay each member for the work validated in the month at a contract price
(for example a price per shift or per hour agreed with each client),
whatever the clients paid that month. A **source app** of the cooperative
validates and prices that work and posts the valued result to this module.
The module then settles each member's production exactly as it settles a
distributed base (capital deduction, INSS, IRPF, FRRA, allowance) and
publishes it like any other run.

## Production model

The workspace setting `productionModel` (`PUT /settings`) chooses how the
members' production is obtained:

| Value | Production of a member in the worked month |
| --- | --- |
| `revenue_distribution` (default) | The next month's eligible receipts distributed by weighted worked hours, after costs and the administrative fee ([CALCULATION.md](CALCULATION.md)) |
| `valued_entries` | The sum of the member's valued production entries of the month, all sources ([CALCULATION.md](CALCULATION.md#valued-production-entries-model)) |

Settings saved before 0.7.0 have no model and keep `revenue_distribution`.
As every other field of `PUT /settings`, an omitted `productionModel` takes
its default: send it on every save of a valued workspace.

Entries can only be posted while the model is `valued_entries`
(`422 valued_entries_disabled` otherwise). Entries stored earlier are kept
and listed when the model changes back, but a `revenue_distribution` run
never reads them.

## Posting entries

`POST /api/spaces/{spaceId}/competences/{YYYY-MM}/production-entries`
(manager role, as every route of the module), JSON body:

```json
{
  "source": "source-app",
  "replace": false,
  "entries": [
    {
      "externalKey": "shift-2026-03-0001",
      "memberId": 12,
      "contactId": 340,
      "contractRef": "contract-17",
      "units": "12",
      "unitsKind": "hours",
      "amountCents": 36000,
      "evidenceRef": "schedule:2026-03:0001"
    }
  ]
}
```

| Field | Rule |
| --- | --- |
| `source` | Name of the source app: lowercase letters, digits, `.`, `_`, `-`; 1..32 characters |
| `entries` | 1..20000 entries, at most 5 MiB of JSON (`413 payload_too_large`) |
| `externalKey` | The source app's stable id of the entry: 1..128 printable ASCII characters, no spaces; unique per workspace and source |
| `memberId` | A member of the module in this workspace (`member_not_found`) |
| `contactId` | The client (contracting party): a LibreFinance contact of the workspace, active or not (`contact_not_found`) |
| `contractRef` | Optional opaque reference of the contract or price table, up to 80 characters |
| `units` | Decimal string, ≥ 0, up to 9 integer and 6 fraction digits; stored canonical (`"12.50"` → `"12.5"`) |
| `unitsKind` | `hours`, `shifts` or `units` |
| `amountCents` | Value of the entry in cents, integer ≥ 0 |
| `evidenceRef` | Optional opaque reference to the source app's evidence (validation record, schedule line), up to 120 characters |

References are opaque to the module: they are shown in the calculation
memory and must **not** carry personal data (names, documents, health
information); use ids of the source app.

The worked month is the competence of the path. The source app keeps the
detail (check-ins, schedules, price tables); the module keeps one row per
entry with what is needed to settle and to audit.

### Validation (all or nothing)

Every entry is validated before anything is written. Any invalid entry
refuses the whole post with `422 {error: invalid_import, errors: [...]}`;
each error has `row` (position of the entry, from 1), `column` (field) and
`code` (`invalid_external_key`, `duplicate_external_key`,
`invalid_member_id`, `invalid_contact_id`, `invalid_contract_ref`,
`invalid_units`, `invalid_units_kind`, `invalid_amount`,
`invalid_evidence_ref`, `unknown_field`, `invalid_entry`,
`member_not_found`, `contact_not_found`), with `reference` where useful.
Request-level errors: `invalid_source`, `entries_required`,
`too_many_entries`, `invalid_competence`.

### Idempotency

Entries are identified by `(source, externalKey)` in the workspace:

- a new key is stored;
- a key stored in the same competence with the same content (member,
  contact, contract, units, units kind, amount, evidence) is left as it is;
- a key stored with another content is refused with
  `409 {error: entry_conflict, errors: [{row, column: "externalKey", code: "entry_conflict", reference}]}`,
  unless `replace` is true;
- a key stored in another competence is always refused
  (`entry_conflict` with code `entry_in_other_competence`, reference = that
  competence).

Without `replace`, a post adds to what the source already stored for the
competence, so a large month can be posted in several pages. With
`replace: true` the post **replaces** every entry of the competence and
source by its list: stored keys absent from the list are removed, changed
ones replaced. Other sources are never touched.

The answer counts `received`, `inserted`, `replaced`, `removed`,
`unchanged`, the source's `entryCount` and `totalCents` in the competence
and the `batchHash` (SHA-256 of the competence, source and normalized
entries; stored on the rows it inserted). `201` when anything changed,
`200` when nothing did (identical replay).

### Closed competences

Once a run of the competence is approved, any post that would change its
entries and any deletion are refused (`409 competence_closed`). An identical
replay changes nothing and is still answered `200`, so a source app can
retry safely. A correction after the approval needs a new competence or the
workspace's own correction process; approved runs never change.

Posts and deletions take the competence's guard row, as approvals do; an
approval re-reads the entries under that lock and refuses
(`409 inputs_changed`) when they changed after the calculation.

## Listing and removing

- `GET .../competences/{YYYY-MM}/production-entries[?source=]`: the
  entries ordered by source and external key, totals per member and per
  source, `entryCount`, `totalCents` and `closed`.
- `DELETE .../competences/{YYYY-MM}/production-entries?source=`: removes
  every entry of the source in an open competence (`removed` may be 0).

## Calculation

See [CALCULATION.md](CALCULATION.md#valued-production-entries-model).
Publication ([PUBLICATION.md](PUBLICATION.md)) and capital retention
([CAPITAL-RETENTION.md](CAPITAL-RETENTION.md)) work unchanged on the runs of
this model.
