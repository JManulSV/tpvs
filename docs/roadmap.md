# Roadmap

Which module is built, by which SPEC, and what remains for the MVP. Detailed scope, decisions, and checkpoint evidence live in each SPEC under `specs/`. New ideas that have no SPEC yet go in [`BACKLOG.md`](BACKLOG.md).

A module is complete only when its code, tests, and checkpoint are verified — never because its documentation exists.

## Module Status

| Phase | Module | SPEC | Status |
| --- | --- | --- | --- |
| 8.2 | Infrastructure (Laravel, Next.js, PostgreSQL, Docker, queue worker) | 26 | Complete |
| 8.3 | Database schema and relationships | — | Complete |
| 8.4 | Authentication and roles | 01, 02, 17 | Complete |
| 8.5 | Companies | 03, 23, 35 | Complete |
| 8.6 | Manual records | 04, 07 | Complete |
| 8.7 | Private images | 05 | Complete |
| 8.8 | AI spike (model chosen: `qwen2.5vl:3b`, see [`ai-spike/benchmark-v4.md`](ai-spike/benchmark-v4.md)) | 06 | Complete |
| 8.9 | Asynchronous AI pipeline | 08 | Complete |
| 8.10 | Review and confirmation (cancellation was replaced by physical deletion, SPEC 37) | 09 | Complete |
| 8.11 | Record history | 10 | Complete |
| 8.12 | Delivery preparation, cash adjustment, and transfer/cash split | 11, 14, 22, 28, 29 | Complete |
| 8.13 | Word delivery document | 12, 14, 28, 29, 32, 34 | Complete |
| 8.14 | Reports and Excel | 13, 24, 33 | Complete |
| 8.15 | Frontend design system and screens | 15, 16, 18–24, 30 | Complete |
| — | Backend refactor (actions, `Money`, domain errors; no behavior change) | 25 | Complete |
| — | New image format: global commission percentage per record, bank per movement, prompt v6 | 27 | Complete |
| — | Change history grouped by event (`history_events` + `history_changes`, one panel entry per action) | 31 | Complete |
| — | Optional edit reason, compact save bar, and collapsed history | 36 | Complete |
| — | Physical record deletion, `CANCELED` removed, daily purge of `ERROR` records older than 30 days, four dashboard cards | 37 | Complete |
| 8.16 | End-to-end integration (journey test, `VIEWER` authorization matrix, real-model checkpoint) | 38 | Complete |
| 8.17 | Release testing (release checklist, coverage gaps, real-model checkpoint) | 39 | Complete |
| 8.18 | Office LAN deployment (single PC, HTTPS with an internal CA, user commands) | 40 | Complete; backups pending (see [`BACKLOG.md`](BACKLOG.md)) |
| — | Company receivers («Recibe» chosen from a per-company catalog, quick add from the delivery) | 41 | Pending checkpoint |

## Pending Phases

### 8.17 — Release Testing

Normal flows: readable image, multiple movements, review and confirmation, valid delivery, Word, Excel.

Failure and authorization flows: unreadable image, invalid AI JSON, unknown company, missing field, incorrect commission, incorrect return, mismatched cash, `VIEWER` attempting a mutation, deleted record removed from reports, confirmed record edited and returned to review, delivery prepared with an older amount, missing image blocking Word.

Unresolved failures block release.

### 8.18 — Deployment

Deploy on the office LAN. A single Ubuntu Server PC hosts Next.js, Laravel, PostgreSQL, the queue worker, private storage, and Ollama with the vision model. Procedure: [`deployment.md`](deployment.md).

**Checkpoint:** a real workflow completed from another office workstation. Passed on 2026-12-17; see [`frontend/verification-log.md`](frontend/verification-log.md#production-deployment-spec-40).

**Pending:** backups with a tested restore (not written yet; see [`BACKLOG.md`](BACKLOG.md)).

## Definition of Done

Every module has:

- scope matching its SPEC;
- validated inputs and explicit error behavior;
- authorization tests for allowed and forbidden roles;
- tests appropriate to its risk, run against `tpvs_test`;
- database transactions around multi-entity workflows;
- API behavior and errors documented in [`backend/api-contract.md`](backend/api-contract.md);
- a successful checkpoint, with its SPEC status updated afterwards.

No module may bypass backend validation, role authorization, the human confirmation rule, or confirmed-only official reporting.
