# Changelog

Notable changes to TPVS, by version. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versioning: [SemVer](https://semver.org/).

- **MAJOR** (`2.0.0`): breaks something existing (API contract, Word or Excel format, data that needs a manual migration).
- **MINOR** (`1.1.0`): new backward-compatible functionality.
- **PATCH** (`1.0.1`): fixes with no new functionality.

The number lives in `VERSION` (and in `frontend/package.json`); each version is an annotated `vX.Y.Z` tag on `main`. How to publish one: [`docs/release-checklist.md`](docs/release-checklist.md#publicar-una-versión).

## [Unreleased]

## [1.1.0] — 2026-12-22

New backward-compatible functionality: company receivers (SPEC 41).

### Added

- Company receivers: each company has a catalog of people who receive deliveries, managed from `/companies` by `EDITOR`. The delivery's «Recibe» is a selector over that catalog, with quick add and a default person (SPEC 41). Saved deliveries keep a copy of the name.

### Known pending

- Automated backups with a tested restore (planned for a later version). Until then, manual backup: [`docs/deployment.md`](docs/deployment.md#9-actualizar-la-aplicación).

## [1.0.0] — 2026-12-17

First production version, deployed on the office LAN (SPEC 40).

### Included

- Authentication with `EDITOR` and `VIEWER` roles (SPEC 01, 02, 17).
- Companies: create, edit, and delete (SPEC 03, 23, 35).
- Manual records and private images (SPEC 04, 05, 07).
- Asynchronous AI extraction (Ollama, `qwen2.5vl:3b`); AI never confirms (SPEC 06, 08, 27).
- Human review and confirmation; physical deletion and daily purge of `ERROR` records older than 30 days (SPEC 09, 37).
- Change history grouped by event, with an optional edit reason (SPEC 10, 31, 36).
- Delivery preparation, cash adjustment, and transfer/cash split (SPEC 11, 14, 22, 28, 29).
- Word delivery document (SPEC 12, 32, 34).
- Excel reports, `CONFIRMED` records only (SPEC 13, 24, 33).
- Full Next.js UI with a same-origin BFF (SPEC 15, 16, 18–24, 30).
- Integration and release testing (SPEC 38, 39).
- Single-PC deployment with HTTPS and an internal CA (SPEC 40).

### Known pending

- Automated backups with a tested restore (planned for a later SPEC, 1.1.0). Until then, manual backup: [`docs/deployment.md`](docs/deployment.md#9-actualizar-la-aplicación).

[Unreleased]: https://github.com/JManulSV/tpvs/compare/v1.1.0...HEAD
[1.1.0]: https://github.com/JManulSV/tpvs/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/JManulSV/tpvs/releases/tag/v1.0.0
