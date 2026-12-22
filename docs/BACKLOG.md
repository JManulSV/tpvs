# Backlog

Pending items that do not have a SPEC yet. When an item becomes a SPEC, move it to «Converted to SPEC» with its number.

**Format:** `- [ ] **Title** — one sentence of context. Priority: high | medium | low. (YYYY-MM-DD)`
Details go in the SPEC, not here.

## To do

- [ ] **Detailed company screen** _(format example, will not be implemented)_ — show a company's records, deliveries, and totals from `/companies/[id]`. Priority: low. (2026-11-19)

- [ ] **Standard Docker service names** — rename `tpvs-backend`, `tpvs-postgres`, etc. to `backend`, `postgres`… so containers are `tpvs-backend-1` instead of `tpvs-tpvs-backend-1`, in dev and prod; this changes the internal hosts, `.env`, the `Makefile`, `CLAUDE.md`, and the documentation, and keeps the volume keys. Excluded from SPEC 26. Priority: low. (2026-11-24)

- [ ] **Production backups** — scheduled backup and tested restore of PostgreSQL together with the private image volume (`tpvs-backend-storage`); excluded from SPEC 40, planned for a later SPEC (version 1.1.0). Decided: weekly, on the production PC's local disk for now; the first use of the restore is moving the current development data to production. Priority: high. (2026-12-16)

- [ ] **Show the version in the app** — read `VERSION` and show it in the UI (footer or user menu) to know which version runs in production. Priority: low. (2026-12-17)

## Ideas / to evaluate

- [ ] **Decide the documentation language** — `docs/` is in English; recent SPECs and `frontend/AGENTS.md` are in Spanish. Pick one and apply it whenever a document is modified. Priority: low. (2026-11-20)

## Converted to SPEC

- [x] **History labels for the delivery split** — in «Historial de cambios», `requested_cash_amount` and `cash_commission_percentage` (SPEC 28) show their technical name and an unformatted value; add «Efectivo solicitado» as an amount and «Comisión por efectivo» with `%` in `utils/history.ts`. Seen in the SPEC 31 checkpoint, outside its scope. Priority: low. (2026-12-01) → SPEC 38
