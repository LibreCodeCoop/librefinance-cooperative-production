<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Contributor guidance

This app ports the LibreCode `producao-cooperativista` ETL into an optional LibreFinance module. The legacy calculation is the reference: a change that alters a golden or legacy-parity vector is a policy change and needs explicit approval, never a silent fixture update.

- Optional native Nextcloud app; only public OCP and LibreFinance `PublicAPI` contracts. Never write core `lf*` tables directly.
- Money is integer cents; intermediates are BCMath decimal strings. No `float` in calculation paths except at the documented `librecodecoop/impostos` boundary.
- Synthetic data only in fixtures, logs and CI. No real members, CPF/CNPJ, amounts or credentials.
- Deny unauthorized, disabled or incompatible operations server-side. Previews never publish.
- Signed incremental DCO commits; no automatic squash; SQLite, MariaDB, MySQL and PostgreSQL compatibility for persistence.
