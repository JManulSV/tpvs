# Testing Strategy

## Current Status

The backend has feature coverage for health, authentication/authorization, Companies and Records API behavior, database relationships, schema constraints, and AI extraction/retry behavior. Tests run only against the dedicated `tpvs_test` PostgreSQL database; never point a run at a database whose data must be retained.

Under Docker, run the suite with:

```bash
make test                         # extra arguments: make test ARGS="--filter=Login"
```

`make test` first runs `docker/postgres/init/01-create-test-db.sh` (idempotent) so `tpvs_test` exists, then runs the suite with the database set explicitly. Without `make`, use the equivalent command:

```bash
docker compose exec -T -e DB_DATABASE=tpvs_test tpvs-backend php artisan test
```

The variable is needed because the backend container exports `DB_DATABASE=tpvs`, and the `phpunit.xml` `<env>` entry does not replace it.

### Test Database Guard (SPEC 26)

`Tests\TestCase::createApplication()` builds the application and throws a `RuntimeException` when `config('database.connections.pgsql.database')` is not `tpvs_test`. The check lives in `createApplication()` and not in `setUp()`, because `RefreshDatabase` runs inside `parent::setUp()` and would already have wiped the database. An unscoped `php artisan test` therefore fails every test that boots Laravel (pure PHPUnit unit tests still pass) and leaves `tpvs` untouched. A stale `bootstrap/cache/config.php` triggers the same error; clear it with `php artisan optimize:clear`.

A new PostgreSQL volume gets `tpvs_test` from the init script on its first start. The guard was added after unscoped runs emptied the shared `tpvs` database on 2026-10-29 and 2026-11-09.

### Synchronous Queue (SPEC 38)

The backend container also exports `QUEUE_CONNECTION=database`, and Laravel reads that server variable before the `phpunit.xml` `<env>` entry. Until SPEC 38 the suite therefore queued jobs in the `jobs` table of `tpvs_test` instead of running them. `phpunit.xml` now forces the synchronous queue with `<server name="QUEUE_CONNECTION" value="sync" force="true"/>`. A test that needs the `database` queue sets `config(['queue.default' => 'database'])` itself, as `RecordFromImageTest` and `AiJobDispatcherTest` do.

## Test Types

### Unit Tests

Use for isolated financial calculations, state transition rules, extraction validation, money conversion, and domain validators.

### Feature Tests

Use for routes, request validation, authorization, persistence, state workflows, uploads, deliveries, and reports.

### Integration Tests

Use for PostgreSQL behavior, queues, AI provider integration, private storage, and document generation.

## Required Scenarios

Every feature should cover its normal path, invalid input, unauthorized access, invalid state, persistence behavior, and regression cases.

The initial health test should assert:

```php
$this->getJson('/api/health')
    ->assertOk()
    ->assertJson([
        'status' => 'ok',
        'service' => 'backend',
    ]);
```

The Companies feature tests cover authenticated access for both roles, Editor-only creation, request validation, normalized duplicate rejection, case-insensitive search, pagination, confirmed-record counts, detail `404`, persistence, and association with a Record.

The Records feature tests cover authenticated reads and Editor-only mutations, search and filters, business week/date ranges, pagination, manual capture with backend-calculated amounts and initial confirmed History, absence of Image/AIProcessing rows, atomic replacement and confirmation, rollback on History persistence failure, and invalid states and inputs.

SPEC 08 tests use HTTP fakes rather than requiring Ollama. They cover provider payload/schema, raw response preservation, sanitized provider failures, extraction contract and normalization, the 4/5 numeric threshold, Company resolution, financial proposals, upload/retry authorization, durable job outcomes, safe resource serialization, idempotency, and confirmation blocking. Tests that exercise migrations, model persistence, queues, or transactions require PostgreSQL; unit-only success does not replace the full backend feature suite.

SPEC 09 tests cover Editor-only correction and confirmation; `MANUAL` and `IMAGE` review states; preservation of Image/AI evidence; required reasons and generic/status History; source-appropriate confirmation reasons; rejection for other states; and transactional rollback. Its cancellation was replaced by physical deletion in SPEC 37, which has its own tests (`DeleteRecordTest`, `PurgeErrorRecordsTest`, and the migration test that removes old canceled records). They use HTTP fakes for AI and do not require a live Ollama host.

SPEC 38 adds two cross-module tests:

- `EndToEndJourneyTest` runs the whole journey through the HTTP API as an `EDITOR`: company, image upload, AI extraction, review, confirmation, delivery with a transfer/cash split, Word, report, Excel, and reopening. Ollama is faked with `Http::fake`, and `Http::preventStrayRequests()` fails the test on any other outgoing request. The queue is synchronous, so `ProcessImageJob` runs inside the upload request. The test checks that the record is absent from `GET /api/reports` and the Excel before confirmation and after reopening, that the report and the Excel repeat the record's own totals, that the Word prints the amounts the API returned, and the order of the history events.
- `ViewerAuthorizationMatrixTest` sends a valid request as `VIEWER` to each of the 12 mutating API routes and expects `403` with every row of the written tables and every file of the `record_images` disk unchanged. `test_every_mutating_api_route_is_in_the_matrix` compares the matrix with the registered `POST`, `PUT`, `PATCH`, and `DELETE` routes under `api/`, except `api/auth/login` and `api/auth/logout`. A new mutating route fails it until the route is added to the matrix.

SPEC 39 adds one test per failure case that had no automated check, each in the test file of its module, with no shared "release" test file:

- `ProcessImageJobTest`: an extraction whose values are all `null` with one movement stays `NEEDS_REVIEW` with `MISSING_VALUE` issues and no history, and confirmation returns `409` (F1). An extraction without movements ends in `ERROR` with the safe code `AI_EXTRACTION_INVALID_STRUCTURE` (F1).
- `RecordExtractionServiceTest`: a name that is not in the catalog leaves `company_id` `null`, reports `COMPANY_NOT_FOUND` with the extracted name as its value, and keeps the record in `PROCESSING` (F3).
- `ConfirmRecordTest`: an image record with every business field but no company returns `409`, and confirms once a company is assigned (F3).
- `ShowRecordTest`: a failed extraction returns `ai_processing.status` and `issues`, but never `raw_response` or its text (F2).
- `DeleteRecordTest`: a deleted `CONFIRMED` record is in `GET /api/reports` and in the Excel export before deletion, and absent from both after it (F9).
