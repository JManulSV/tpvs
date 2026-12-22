# Backend API Contract

Every endpoint below is implemented and covered by Laravel feature tests unless a section says otherwise. Each heading names the SPEC that defines the contract; module status lives in [`../roadmap.md`](../roadmap.md).

## Base Path

Application API routes use `/api`.

## Health Endpoints

### Application Health

```http
GET /api/health
```

Current response:

```json
{
  "status": "ok",
  "service": "backend"
}
```

### Framework Health

```http
GET /up
```

This route is Laravel's framework health route configured in `backend/bootstrap/app.php`. It is separate from the application API health response.

## API Rules

- Use nouns for resource paths.
- Use HTTP methods according to their standard meaning.
- Validate every incoming payload.
- Authorize mutations independently of frontend visibility.
- Return stable JSON structures through API Resources when resources exist.
- Do not expose private storage paths.
- Document every new endpoint here when its SPEC is implemented.

## Authentication (SPEC 01, 02)

Authentication uses Laravel Sanctum's stateful SPA mode and Laravel's database-backed session. It does not issue a JWT or personal access token.

| Method | Path | Purpose | Authentication |
| --- | --- | --- | --- |
| `POST` | `/api/auth/login` | Authenticate using `email` and `password`; regenerate the session and return the current user. | Public; CSRF required for stateful browser requests |
| `POST` | `/api/auth/logout` | Invalidate the session and regenerate the CSRF token. Returns `200` and a success message. | Required; CSRF required for stateful browser requests |
| `GET` | `/api/auth/me` | Return the authenticated user's public identity. | Required |

The current-user response is:

```json
{
  "data": {
    "id": 1,
    "name": "Test Editor",
    "email": "editor@test.com",
    "role": "EDITOR"
  }
}
```

Laravel sets the `tpvs_session` cookie with `HttpOnly`, `SameSite=Lax`, and no persistent expiry so it expires when the browser closes. Secure-cookie mode defaults on in production, which must use HTTPS; local HTTPS deployments must set `SESSION_SECURE_COOKIE=true`. The server session expires after 120 minutes of inactivity. Manual HTTP verification confirmed `tpvs_session` has no expiry attribute and is `HttpOnly`; `XSRF-TOKEN` is issued with a two-hour expiry and is not `HttpOnly`. The BFF must preserve `Set-Cookie` and forward `Cookie`, `Origin`/`Referer`, and `X-XSRF-TOKEN` as required.

The BFF's browser-facing CSRF bridge is `GET /api/auth/csrf-cookie`, which proxies Laravel's `GET /sanctum/csrf-cookie` endpoint. The browser receives `XSRF-TOKEN` through the same-origin BFF and sends its decoded value in `X-XSRF-TOKEN` on state-changing requests. Manual HTTP verification confirmed valid CSRF allows login and invalid CSRF is rejected with `419`.

Authentication failures return `401`, forbidden role actions return `403`, and invalid input returns Laravel's standard `422` validation response.

Authenticated users may access permitted reads. Mutation routes require the `EDITOR` role. `VIEWER` mutation attempts return `403`.

## Error Shape

Validation errors should use Laravel's standard structure:

```json
{
  "message": "The given data was invalid.",
  "errors": {
    "field": [
      "The field is required."
    ]
  }
}
```

Business errors expose a stable code:

```json
{
  "message": "The record cannot be confirmed until its business data is valid.",
  "code": "RECORD_CONFIRMATION_BLOCKED",
  "details": {
    "reason": "BUSINESS_VALIDATION_FAILED"
  }
}
```

`message` is technical text in English and is not shown to users. The frontend chooses the Spanish text from `code` and `details.reason` (`features/records/utils/blocked-messages.ts`, tested in `tests/record-blocked-messages.test.ts`). A new code or reason needs a frontend entry; until then the user sees a generic Spanish message.

## Companies (SPEC 03, 23)

Covered by `CompaniesApiTest`.

| Method | Path | Purpose | Authentication / authorization |
| --- | --- | --- | --- |
| `GET` | `/api/companies` | List companies with optional search and pagination. | Authenticated `EDITOR` or `VIEWER` |
| `GET` | `/api/companies/{id}` | Retrieve one company. | Authenticated `EDITOR` or `VIEWER` |
| `POST` | `/api/companies` | Create a company. | Authenticated `EDITOR` only |
| `PUT` | `/api/companies/{id}` | Rename a company. | Authenticated `EDITOR` only |
| `GET` | `/api/companies/{id}/deletion-impact` | Count what deleting the company would remove. Read-only. | Authenticated `EDITOR` only |
| `DELETE` | `/api/companies/{id}` | Delete a company and everything derived from it. Requires `confirm_name`. | Authenticated `EDITOR` only |
| `GET` | `/api/companies/{id}/receivers` | List the people who receive deliveries for the company (SPEC 41). | Authenticated `EDITOR` or `VIEWER` |
| `POST` | `/api/companies/{id}/receivers` | Add a receiver (SPEC 41). | Authenticated `EDITOR` only |
| `PUT` | `/api/companies/{id}/receivers/{receiver}` | Rename a receiver or change its default flag (SPEC 41). | Authenticated `EDITOR` only |
| `DELETE` | `/api/companies/{id}/receivers/{receiver}` | Delete a receiver (SPEC 41). | Authenticated `EDITOR` only |

### List and Search

`GET /api/companies` accepts these query parameters:

| Parameter | Rules | Default |
| --- | --- | --- |
| `search` | Optional string, trimmed before use, maximum 255 characters. Matches a substring of the company name without case sensitivity. | No filter |
| `page` | Integer greater than or equal to 1. Invalid values return `422`. | `1` |
| `per_page` | Integer from 1 to 100. Invalid values return `422`. | `15` |

Results are ordered by company name ascending and use Laravel's standard paginated JSON Resource response, with `data`, `links`, and `meta`. Each item contains `id`, `name`, `records_count`, and `created_at`. `records_count` counts associated records with status `CONFIRMED` only; it is a query result, not persisted company data. `created_at` is the creation instant in ISO 8601 UTC (SPEC 23).

```json
{ "id": 1, "name": "Company ABC", "records_count": 24, "created_at": "2026-01-12T17:04:11.000000Z" }
```

### Detail

`GET /api/companies/{id}` returns `200` with `{ "data": { "id": 1, "name": "Acme", "created_at": "2026-01-12T17:04:11.000000Z" } }`. It returns `404` when the company does not exist. The detail response does not include `records_count`.

### Creation and Name Uniqueness

`POST /api/companies` accepts `{ "name": "Acme" }`. The name is required and may contain at most 255 characters. Laravel trims leading and trailing whitespace before persistence. Names that are equivalent after trimming and case-insensitive comparison are duplicates and return the standard `422` validation response with `errors.name = ["A company with this name already exists."]`. The frontend matches this exact text to show a Spanish message (SPEC 23), and `CompaniesApiTest` pins it. PostgreSQL enforces the same invariant with a unique expression index on `LOWER(BTRIM(name))`, including for concurrent writes. A `VIEWER` receives `403` for this mutation.

Successful creation returns `201` with `{ "data": { "id": 1, "name": "Acme", "created_at": "2026-01-12T17:04:11.000000Z" } }`.

`created_at` is part of `CompanyResource`, so it is also present wherever a Record resource embeds its company (`company.created_at`). The field is additive.

### Rename (SPEC 35)

`PUT /api/companies/{id}` accepts `{ "name": "Acme S.A." }` and returns `200` with `{ "data": { "id": 1, "name": "Acme S.A.", "created_at": "..." } }`.

- `name` is required, at most 255 characters, trimmed before validation.
- A name equivalent to **another** company's name returns `422` with `errors.name = ["A company with this name already exists."]`, the same text as creation.
- Changing only case or spacing of the same company is valid and returns `200`.
- A name equal to the stored one returns `200` without writing.
- The `companies_normalized_name_unique` index resolves concurrent renames the same way as creation: `422`.
- `404` for an unknown id, `403` for `VIEWER`, `401` without a session.

### Deletion Impact and Deletion (SPEC 35)

`GET /api/companies/{id}/deletion-impact` returns `200` with the counts of what deleting would remove:

```json
{
  "data": {
    "company": { "id": 1, "name": "Acme" },
    "records_total": 5,
    "records_by_status": { "CONFIRMED": 3, "NEEDS_REVIEW": 1, "ERROR": 1 },
    "deliveries_count": 2,
    "images_count": 4,
    "history_events_count": 17,
    "receivers_count": 2
  }
}
```

`records_by_status` lists only statuses that have records; a company without records returns `{}`. The counts are a read: they can change before the `DELETE`, which does not use them.

`DELETE /api/companies/{id}` accepts `{ "confirm_name": "Acme" }` and returns `204` without a body.

- `confirm_name` is required and must equal the stored company name after trimming the received text. Any other value returns `422` with `errors.confirm_name = ["The confirmation name does not match the company name."]`, and nothing is deleted.
- In one transaction, with the company row locked, the action deletes the history events of its records, then its records. Deliveries, images, record details, AI processings, cash denominations and history changes go with them through their cascading foreign keys, and then the company itself.
- Image files are removed from the `record_images` disk after the commit. A file that cannot be removed is reported and left behind; the deletion is not rolled back.
- A failure inside the transaction rolls everything back.
- Each successful deletion writes one Laravel log line at `info`: `company.deleted user_id=… company_id=… company_name="…" records=… deliveries=… images=… history_events=…`.
- `404` for an unknown id, `403` for `VIEWER`, `401` without a session.

### Company Receivers (SPEC 41)

Receivers are the people who can receive a delivery, kept per company. The delivery stores a copy of the name in `received_by_name`, not a key to the receiver, so editing or deleting a receiver never changes saved deliveries, their history, the Word document or the Excel. Covered by `CompanyReceiversApiTest`.

`GET /api/companies/{id}/receivers` returns `200` with `{ "data": [...] }`, without pagination, ordered by `name`. Each item has `id`, `company_id`, `name`, `is_default`, and `created_at`. It returns only the receivers of that company.

`POST /api/companies/{id}/receivers` accepts `{ "name": "Ana López", "is_default": false }` and returns `201` with `{ "data": { ... } }`. `is_default` is optional and defaults to `false`.

`PUT /api/companies/{id}/receivers/{receiver}` accepts `{ "name": "Ana López", "is_default": true }` and returns `200` with `{ "data": { ... } }`. When `is_default` is omitted, the current default is kept, so a rename does not touch it.

`DELETE /api/companies/{id}/receivers/{receiver}` returns `204` without a body.

Rules:

- `name` is required, trimmed, and at most 255 characters.
- A name equivalent to **another** receiver of the **same** company (trimmed, case-insensitive) returns `422` with `errors.name = ["A receiver with this name already exists for this company."]`. The same name in another company is valid. Changing only the case or spacing of the same receiver is valid. The `company_receivers_company_normalized_name_unique` index resolves concurrent writes the same way.
- Setting `is_default = true` clears the previous default of the company in the same transaction, with the company row locked. The partial unique index `company_receivers_one_default_per_company` is the last guard. A company can have no default: unmarking one, or deleting the default receiver, leaves none.
- The `{receiver}` binding is scoped to the company in the URL: a receiver of another company returns `404`.
- `404` for an unknown company or receiver, `403` for `VIEWER` on `POST`, `PUT` and `DELETE`, `401` without a session.
- Deleting a company removes its receivers through the cascading foreign key. `deletion-impact` reports them as `receivers_count`.

## Records (SPEC 04, 07, 09, 10, 31)

Manual records (SPEC 04, 07); review, correction, confirmation, and physical deletion (SPEC 09, SPEC 37); change history and audited reopening of confirmed records (SPEC 10), grouped by event since SPEC 31.

| Method | Path | Purpose | Authentication / authorization |
| --- | --- | --- | --- |
| `GET` | `/api/records` | List records using search, filters, and pagination. | Authenticated `EDITOR` or `VIEWER` |
| `POST` | `/api/records` | Create a manual record and its details. | Authenticated `EDITOR` only |
| `GET` | `/api/records/{id}` | Retrieve a record and ordered details. | Authenticated `EDITOR` or `VIEWER` |
| `PUT` | `/api/records/{id}` | Replace all editable record fields and details atomically; reopen a `CONFIRMED` record. | Authenticated `EDITOR` only; `MANUAL` or `IMAGE` + `NEEDS_REVIEW` or `CONFIRMED` |
| `POST` | `/api/records/{id}/confirm` | Validate and confirm a review-required record. | Authenticated `EDITOR` only; `NEEDS_REVIEW` |
| `DELETE` | `/api/records/{id}` | Physically delete a record with its image, AI processings, delivery and history. Responds `204`. | Authenticated `EDITOR` only; `NEEDS_REVIEW`, `ERROR` or `CONFIRMED` (SPEC 37) |
| `GET` | `/api/records/{id}/history` | List the record's history events with their changes, newest first, paginated by event. | Authenticated `EDITOR` or `VIEWER` |

All endpoints use the authenticated Sanctum session. Laravel remains authoritative for authorization, business validation, calculated amounts, and state transitions. Frontend visibility does not grant permission.

### Record List, Search, and Filters

`GET /api/records` accepts:

| Parameter | Rules | Default |
| --- | --- | --- |
| `search` | Optional string, trimmed, maximum 255 characters; case-insensitive partial match against company name, affiliation, or bank. | No filter |
| `company_id` | Optional existing company identifier. | No filter |
| `year` | Optional calendar/business year integer from 1 to 9999. | No filter |
| `month` | Optional integer from 1 to 12; filters by the month containing `week_end_date`. | No filter |
| `week` | Optional business week integer from 1 to 53; requires `year` and is not interpreted as ISO. | No filter |
| `status` | Optional valid Record status. | No filter |
| `source` | Optional `IMAGE` or `MANUAL`. | No filter |
| `page` | Integer greater than or equal to 1. Invalid values return `422`. | `1` |
| `per_page` | Integer from 1 to 100. Invalid values return `422`. | `15` |

When a `week` filter is supplied, `year` is required so the business period is unambiguous. The API does not validate `week` as an ISO week. Results are ordered by `updated_at` descending and use Laravel's standard paginated response (`data`, `links`, `meta`). List resources include record identity, nullable company and period, source, status, the global `commission_percentage`, income/commission/return totals, and the ordered movement summary needed by search and display. Affiliation and bank are returned on movement details, never on the Record root. `income_total` is the sum of `record_details.income`; `commission_total` and `return_total` are `records.commission` and `records.return_amount`, calculated once by Laravel (SPEC 27). Search matches affiliation and bank on any movement in the aggregate.

### Record Create and Replace Payload

`POST /api/records` accepts the aggregate fields below and returns `201` with `{ "data": { ...record } }`. `PUT /api/records/{id}` accepts the same complete editable aggregate plus an optional `reason` (may be `null`, blank, or omitted) for `MANUAL` or `IMAGE` records in `NEEDS_REVIEW`; it replaces, rather than patches, the record's full detail collection. The JSON example shows the common aggregate fields; include `reason` only for `PUT`. Neither request accepts `source`, `status`, `order`, `commission`, `return_amount`, or aggregate totals as client-controlled values.

```json
{
  "company_id": 7,
  "year": 2026,
  "week": 46,
  "week_start_date": "2026-11-16",
  "week_end_date": "2026-11-22",
  "commission_percentage": "6.50",
  "details": [
    { "affiliation": "8889067", "bank": "LUUM", "income": "236741.30" }
  ]
}
```

For replacement, the top-level `reason` is optional: omit it, send `null`, or send blank text to save with an empty reason. A value is trimmed and limited to 2000 characters, for example `"reason": "Corrección de captura"`. `commission_percentage` is required at the root (SPEC 27): a string between 0 and 100 with at most two decimal places. Each detail requires `affiliation`, `bank`, and non-negative `income` with at most two decimal places. Details must contain at least one item, and their `order` is assigned from array order, starting at 1. The total income of the Record may not exceed `9999999999.99`; a larger total returns `422` on `details`.

The following fields return `422` (`prohibited`): `branch`, `commission`, and `return_amount` at the root, and `details.*.branch`, `details.*.commission_percentage`, `details.*.commission`, and `details.*.return_amount`. There is no fixed commission and no legacy payload support.

`PUT` accepts `MANUAL` or `IMAGE` records in `NEEDS_REVIEW` or `CONFIRMED`. The request always replaces the complete aggregate. For a `CONFIRMED` record with differences, the transaction updates the aggregate, writes one `record_reopened` event with the supplied reason (a `status` `CONFIRMED -> NEEDS_REVIEW` change, then one change per modified field), and returns the record in `NEEDS_REVIEW`. A `NEEDS_REVIEW` replacement writes one `record_reviewed` or `record_corrected` event, with no changes when nothing differs. Confirmation remains a separate human action. A `CONFIRMED` replacement with no differences returns `422` with `code=RECORD_UPDATE_NO_CHANGES` and `details.reason=NO_CHANGES`, without writing history or changing state. `PENDING`, `PROCESSING`, and `ERROR` records return `409 RECORD_UPDATE_BLOCKED` with `details.reason=INVALID_STATE`.

Laravel calculates the Record's `commission` once over the total income (`SUM(income) × commission_percentage / 100`, decimal arithmetic, `ROUND_HALF_UP` to two decimals) and `return_amount = SUM(income) - commission`, and stores both on the Record in the same transaction as the movements. For the example above, the commission is `15388.18` and the return is `221353.12`. A percentage of `0` or `100` is permitted.

`year` and `week` are business period identifiers: `year` is a calendar year and `week` is an integer from 1 to 53. The backend does not interpret them as ISO week data or derive the dates from them. `week_start_date` and `week_end_date` must be valid dates and the start must not be after the end; the range need not start on Monday or end on Sunday. `company_id`, all period fields, and `commission_percentage` are required. Each detail requires `affiliation`, `bank`, and `income`. The API rejects `affiliation` or `branch` at the Record root. Laravel assigns `source=MANUAL` and `status=CONFIRMED` after successful validation. Creation persists the record, details, and a single history event in one transaction and creates no Image or AIProcessing rows and dispatches no AI job. The creation event has `action=record_created`, the authenticated user, the fixed reason `Registro creado manualmente`, and one `status` change from null to `CONFIRMED`.

On replacement, Laravel accepts a `MANUAL` or `IMAGE` record in `NEEDS_REVIEW` or `CONFIRMED`. It validates the complete new aggregate before atomically updating the Record and replacing its details. For IMAGE records, replacement preserves the associated Image and the existing `AIProcessing` row and result; it does not re-run AI, replace the image, or alter the AI evidence. The request must not change `source` or `status` directly. For a `NEEDS_REVIEW` correction, Laravel writes one event with the authenticated user and the supplied reason, and one change per modified field with canonical previous/new values. The event is `record_reviewed` if the record was never `CONFIRMED`, or `record_corrected` if it has a `status` change to `CONFIRMED` in its history. If the canonicalized aggregate has no differences, the same event is written with no changes, then Laravel responds `200`. For a `CONFIRMED` record with differences, Laravel writes one `record_reopened` event whose first change is `status` `CONFIRMED -> NEEDS_REVIEW`, followed by the field changes; the record remains in `NEEDS_REVIEW` for a separate confirmation. A `CONFIRMED` replacement with no differences responds `422 RECORD_UPDATE_NO_CHANGES` and writes nothing. The aggregate update, detail replacement, and history event share one database transaction under a Record row lock. Because replacement recreates `record_details` rows, detail changes use `details[N].campo` (`affiliation`, `bank`, `income`, `order`) keyed by 1-based `order`. `commission_percentage` is audited as a Record field; the derived `commission` and `return_amount` write no changes.

### Record Resource and Detail

`GET /api/records/{id}` returns `200` with `{ "data": { ...record } }`, including `id`, nullable `company`, `source`, `status`, nullable `year`, `week`, `week_start_date`, and `week_end_date`, nullable `commission_percentage`, ordered `details`, and the totals `income_total`, `commission_total`, and `return_total`. The keys keep their names, but `commission_total` and `return_total` now come from `records.commission` and `records.return_amount` rather than from sums. The Record root does not expose `affiliation` or `bank`. Each detail contains `id`, `affiliation`, `bank`, `income`, and `order`; IMAGE extraction may leave detail values null until review. A total that cannot be calculated is absent (for example `commission_total` and `return_total` on an IMAGE record without a percentage), whereas a calculated zero is returned as `"0.00"`. `ai_processing.normalized_extraction` never includes `document_number` or `completion_date`, which stay only in `AIProcessing.result`. MANUAL creation and all confirmation validation remain strict and reject incomplete business data. A missing record returns `404`. No private file paths are exposed.

The list resource uses the same record fields and may omit detail fields not needed by the list, but it includes nullable company/period fields, state, source, calculated totals, and ordered movement summaries including affiliation and bank. Response types must be kept consistent between list and detail where a field has the same meaning. If a provisional IMAGE aggregate has no calculable total, the corresponding total may be absent; zero totals remain `"0.00"`.

### Confirm a Review-Required Record

`POST /api/records/{id}/confirm` accepts an empty JSON object for records that require separate human review, including IMAGE/AI records. Laravel accepts only a record in `NEEDS_REVIEW`, revalidates its business data, and transactionally updates status to `CONFIRMED` with one `record_confirmed` event (a `status` change from `NEEDS_REVIEW` to `CONFIRMED`) and the authenticated user. The fixed reason is `Registro manual confirmado` for MANUAL records and `Registro de imagen confirmado` for IMAGE records. For every record, revalidation requires `commission_percentage` and checks that the stored `commission` and `return_amount` equal a fresh calculation. For IMAGE records, confirmation additionally requires an active Image, a company, a complete business period, the percentage with its calculated commission and return, and complete movement data (`affiliation`, `bank`, `income`). An IMAGE record without a percentage returns `409 RECORD_CONFIRMATION_BLOCKED` with `details.reason=BUSINESS_VALIDATION_FAILED`. AI issues are review signals and do not block confirmation once the persisted aggregate passes backend validation. Manual creation is different: Laravel validates and confirms it atomically when created, because the Editor enters and reviews the data together. Clients cannot choose the status or supply a confirmation reason.

### Delete a Record

`DELETE /api/records/{id}` takes no body. A body with any field returns `422`, like the other routes without a payload.

Laravel accepts only a record in `NEEDS_REVIEW`, `ERROR`, or `CONFIRMED` (SPEC 37). It locks the record, rechecks its state inside the transaction, and then deletes, in this order: the record's `history_events` (their foreign keys restrict deletion), then the `records` row. The movements, Image, AI processings, Delivery and cash denominations fall through their cascading foreign keys, and so do their history changes. After the commit the Image file is removed from the private `record_images` disk; if the transaction fails, no file is removed. The response is `204` with no body.

A record in `PENDING` or `PROCESSING` returns `409` with `code=RECORD_DELETION_BLOCKED` and `details.reason=INVALID_STATE`. Nothing is deleted: its AI job is still in flight.

Each deletion writes one server log line `record.deleted` with the user id, record id, company id, previous status, and the counts removed. It contains no supplier data. The deletion creates no history event, because the history goes with the record.

Errors: `401` unauthenticated; `403` for `VIEWER`; `404` missing record; `409` blocked state.

`POST /api/records/{id}/cancel` no longer exists (SPEC 37) and returns `404`. The `CANCELED` status is removed everywhere; a migration deleted the existing canceled records before that.

### Daily Purge of ERROR Records

`php artisan records:purge-errors` runs every day at 02:00 in the business time zone through the `tpvs-scheduler` service (`schedule:work`). It deletes `ERROR` records whose `updated_at` is more than 30 days old, in blocks of 100. Each record is locked and rechecked (`ERROR` and age) and then deleted through the same `DeleteRecord` action. A failure on one record is logged and the run continues. The command exits with `0` even when there is nothing to purge, and it writes one summary line to the log.

### Record Errors

- Unauthenticated requests return `401`; a `VIEWER` mutation returns `403`; missing resources return `404`.
- Shape, relationship, invalid-date, inverted date-range, and financial input errors return Laravel's standard `422` validation structure, with errors keyed to the relevant field or detail index where possible.
- A disallowed state transition returns `409` with a stable business code. Use `RECORD_UPDATE_BLOCKED` for replacement, `RECORD_CONFIRMATION_BLOCKED` for confirmation, and `RECORD_DELETION_BLOCKED` for deletion, with a stable reason in `details` such as `INVALID_STATE` or `BUSINESS_VALIDATION_FAILED`.
- Replacing a `CONFIRMED` record without changes returns `422` with `code=RECORD_UPDATE_NO_CHANGES` and `details.reason=NO_CHANGES`.
- All multi-row create, replace, reopen, confirmation, and deletion operations roll back completely if persistence or history creation fails.

### Record History

`GET /api/records/{id}/history` returns the record's history events, newest first (SPEC 31). Each event is one human action with its field changes. It accepts:

| Parameter | Rules | Default |
| --- | --- | --- |
| `page` | Integer greater than or equal to 1. Invalid values return `422`. | `1` |
| `per_page` | Integer from 1 to 100; counts events, not changes. Invalid values return `422`. | `50` |

Events are ordered by `created_at` descending and `id` descending and use Laravel's standard paginated Resource response with `data`, `links`, and `meta`. The list includes the record's own events and those of its delivery. Each event contains:

- `id`, `action`, `reason`, `created_at`, and `delivery_id` (null for record events);
- `user` with `id`, `name`, and `email`;
- `changes`, a list of `{ field_name, previous_value, new_value }` in stored order. The `status` change, when present, comes first. The list is empty for `document_generated` and for a replacement without differences. Change ids are not exposed.

`action` is one of `record_created`, `record_reviewed`, `record_corrected`, `record_reopened`, `record_confirmed`, `delivery_created`, `delivery_updated`, or `document_generated`. Laravel decides it; see [`../data-model.md`](../data-model.md) section 10. Users and changes are eager loaded, so the number of queries does not grow with the number of events or changes.

```json
{
  "data": [
    {
      "id": 7,
      "action": "record_reopened",
      "reason": "Se corrigió el ingreso del movimiento 1",
      "created_at": "2026-12-01T18:00:00.000000Z",
      "delivery_id": null,
      "user": {
        "id": 1,
        "name": "Editor",
        "email": "editor@example.com"
      },
      "changes": [
        { "field_name": "status", "previous_value": "CONFIRMED", "new_value": "NEEDS_REVIEW" },
        { "field_name": "details[1].income", "previous_value": "100.00", "new_value": "120.00" }
      ]
    }
  ],
  "links": {
    "first": "…",
    "last": "…",
    "prev": null,
    "next": null
  },
  "meta": {
    "current_page": 1,
    "from": 1,
    "last_page": 1,
    "per_page": 50,
    "to": 1,
    "total": 1
  }
}
```

Both `EDITOR` and `VIEWER` may read history. Unauthenticated requests return `401`, a missing record returns `404`, and invalid pagination returns `422`. The endpoint never exposes `raw_response`, private storage paths, tokens, stack traces, or AIProcessing data. History is read-only: no update or delete endpoint exists.

## Delivery Preparation (SPEC 11, 14, 28)

SPEC 14 adds the preparation cash tolerance. SPEC 28 splits the official return between transfer and cash, with an extra commission on the cash. Requires Laravel's authenticated Sanctum session. State-changing browser requests require valid CSRF.

| Method | Path | Purpose | Authentication / authorization |
| --- | --- | --- | --- |
| `GET` | `/api/records/{record}/delivery` | Return the record's single delivery or `data: null`. | Authenticated `EDITOR` or `VIEWER` |
| `PUT` | `/api/records/{record}/delivery` | Create or replace the single delivery for a `CONFIRMED` record. | Authenticated `EDITOR` only |

### Delivery Read

`GET /api/records/{record}/delivery` returns `200` with `{ "data": ... }` or `{ "data": null }`. The resource contains `id`, `record_id`, `delivery_date`, `delivered_by_name`, `received_by_name`, `prepared_return_amount`, `current_return_amount`, `is_stale`, `requested_cash_amount`, `transfer_amount`, `cash_commission_percentage`, `cash_commission`, `cash_amount`, ordered `denominations`, `created_at`, and `updated_at`.

```json
{
  "data": {
    "id": 3,
    "record_id": 12,
    "delivery_date": "2026-09-18",
    "delivered_by_name": "Maria Lopez",
    "received_by_name": "Juan Perez",
    "prepared_return_amount": "9800.00",
    "current_return_amount": "10000.00",
    "is_stale": true,
    "requested_cash_amount": "7500.00",
    "transfer_amount": "2300.00",
    "cash_commission_percentage": "0.00",
    "cash_commission": "0.00",
    "cash_amount": "7500.00",
    "denominations": [
      { "value": "1000.00", "quantity": 5 },
      { "value": "500.00", "quantity": 5 }
    ],
    "created_at": "2026-09-18T12:00:00.000000Z",
    "updated_at": "2026-09-18T12:00:00.000000Z"
  }
}
```

`current_return_amount` is the Record's current `return_amount`. `is_stale` is `true` when `prepared_return_amount` differs from `current_return_amount`. `transfer_amount` is not stored: it is `prepared_return_amount − requested_cash_amount`, so a stale Delivery still shows the split it was prepared with. `cash_commission` and `cash_amount` are the stored values Laravel calculated at save time. Denominations are ordered from highest to lowest value. The endpoint never exposes private paths, image bytes, tokens, or AIProcessing data. Unauthenticated requests return `401`; missing records return `404`. A record in any state may be read; mutation remains restricted to `CONFIRMED`.

### Delivery Create or Replace

`PUT /api/records/{record}/delivery` accepts the complete preparation and responds `200` with the same resource shape for both creation and update.

```json
{
  "delivery_date": "2026-09-18",
  "delivered_by_name": "Maria Lopez",
  "received_by_name": "Juan Perez",
  "requested_cash_amount": "100.00",
  "cash_commission_percentage": "10.00",
  "denominations": [
    { "value": "50.00", "quantity": 1 },
    { "value": "20.00", "quantity": 2 }
  ]
}
```

Rules:

- `delivery_date` is required and must be a valid date.
- `delivered_by_name` is required, trimmed, non-empty, and at most 255 characters.
- `received_by_name` is optional and nullable, trimmed, and at most 255 characters; an empty value is normalized to `null`.
- `received_by_name` must be empty, equal to the value already saved on this record's delivery, or a receiver of the record's company (SPEC 41). A receiver matches without case or outer spaces, and the catalog spelling is stored. Any other value returns `422` with `errors.received_by_name = ["The receiver must be one of the company's receivers."]`. An already saved name that has left the catalog stays valid on later saves.
- `requested_cash_amount` is a required decimal string, at least `0`, with at most two decimals.
- `cash_commission_percentage` is a required decimal string between `0` and `100` with at most two decimals; `0` is valid.
- Laravel calculates, with half-up rounding to the cent: `transfer_amount = return − requested_cash_amount`, `cash_commission = requested_cash_amount × cash_commission_percentage`, and `cash_amount = requested_cash_amount − cash_commission`. For return `200.00`, `100.00` at `10.00`% gives transfer `100.00`, commission `10.00`, and cash `90.00`.
- `denominations` is required. It must be empty when `cash_amount` is `0.00`; a non-empty breakdown then returns `422` on `denominations`. With `cash_amount > 0` it may not be empty.
- `denominations.*.value` is a required decimal string with at most two decimals and must be one of `1000`, `500`, `200`, `100`, `50`, `20`, `10`, `5`, `2`, `1`, or `0.50`.
- `denominations.*.quantity` is a required integer greater than or equal to `0`.
- Rows with `quantity = 0` are ignored before duplicate validation and persistence.
- Two positive rows with the same normalized denomination return `422`.
- `prepared_return_amount`, `transfer_amount`, `cash_commission`, `cash_amount`, `record_id`, `status`, `source`, `reason`, `document_return_amount`, `customer_will_give_change`, `change_amount`, and aggregate totals are prohibited client fields.
- Only a `CONFIRMED` Record may be prepared. Other states return `409 DELIVERY_PREPARATION_BLOCKED` with `details.reason=INVALID_RECORD_STATE`.
- Laravel derives `prepared_return_amount` from the current Record return total. A `requested_cash_amount` greater than that return returns `409 DELIVERY_PREPARATION_BLOCKED` with `details.reason=CASH_REQUEST_EXCEEDS_RETURN`, `requested_cash_amount`, and `current_return_amount`; it is checked under the lock.
- At preparation save, Laravel accepts gross cash up to `$1.00` below `cash_amount` or any excess, comparing in integer cents; a shortfall greater than `$1.00` returns `409 DELIVERY_PREPARATION_BLOCKED` with `details.reason=CASH_MISMATCH`, `expected_amount` (the `cash_amount`), `cash_amount` (the gross denomination sum), and `difference`.
- An existing Delivery is updated in place; no new row, version, or delivery status is created.
- A stale Delivery may be updated; the split and the breakdown are validated against the current return total.
- An identical preparation returns `200` without writing history or changing `updated_at`.
- Delivery, denominations, and the history event are written in one transaction under a Record row lock; a failure rolls back all of them.

### Delivery History

Delivery creation writes one `delivery_created` event and an update with differences writes one `delivery_updated` event. Each event has `record_id`, `delivery_id`, the authenticated user, the fixed reason `Preparación de entrega creada` or `Preparación de entrega actualizada`, and one change per field with canonical previous/new values. Audited fields are `delivery_date`, `delivered_by_name`, `received_by_name`, `prepared_return_amount`, `requested_cash_amount`, `cash_commission_percentage`, and `denominations[1000.00]`-style entries using the canonical denomination with two decimals. The derived `transfer_amount`, `cash_commission`, and `cash_amount` are not audited. Delivery events appear in the existing `GET /api/records/{id}/history` response.

### Delivery Errors

- `401` unauthenticated; `403` Viewer mutation; `404` missing Record; `419` invalid CSRF.
- `422` for invalid shape, date, names, requested cash, extra commission percentage, unsupported denomination, duplicate positive denomination, invalid quantity, a client-sent derived amount, or a non-empty breakdown with `cash_amount = 0.00`.
- `409 DELIVERY_PREPARATION_BLOCKED` with `details.reason=INVALID_RECORD_STATE`, `CASH_REQUEST_EXCEEDS_RETURN`, or `CASH_MISMATCH` (cash shortfall greater than `$1.00` against `cash_amount`).

## Delivery Word Document (SPEC 12, 14, 28)

Requires Laravel's authenticated Sanctum session and valid CSRF.

| Method | Path | Purpose | Authentication / authorization |
| --- | --- | --- | --- |
| `POST` | `/api/deliveries/{delivery}/document` | Validate the Delivery and return a generated `.docx` download. | Authenticated `EDITOR` only |

The JSON request body supplies the document-only adjustment and whether the customer will give change. These values are not persisted:

```json
{
  "document_return_amount": "1298.50",
  "customer_will_give_change": true
}
```

`document_return_amount` is a required decimal string with at most two decimals and must be one of the three allowed amounts derived from the Delivery's `cash_amount`, or exactly `0.00` when `cash_amount` is `0.00` (SPEC 28). `customer_will_give_change` is a required boolean. Laravel derives the cash amount and any change from the persisted denominations; the client does not submit a change amount. Missing/malformed fields or an amount outside the three choices return `422`.

The request is authorized for `EDITOR` before body validation. The change amount is derived by Laravel and is not accepted from the client. `PUT /api/records/{record}/delivery` prohibits the document-only fields.

A successful response is `200` with a binary body and:

- `Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document`
- `Content-Disposition: attachment; filename="entrega-registro-{record_id}-semana-{week}-{year}.docx"`
- `Cache-Control: private, no-store`

Laravel locks the Record and Delivery and checks, in order:

1. The Record is `CONFIRMED`; otherwise `details.reason=INVALID_RECORD_STATE`.
2. The Record has an Image; otherwise `details.reason=MISSING_IMAGE`.
3. `prepared_return_amount` equals the current Record return total; otherwise `details.reason=STALE_DELIVERY` with `prepared_amount` and `current_amount`.
4. `document_return_amount` is one of the three allowed amounts derived from `cash_amount` (only `0.00` without cash); an unsupported amount returns `422`.
5. The gross denomination sum is compared with `document_return_amount` in integer cents. A shortfall greater than `$1.00` returns `409 DOCUMENT_GENERATION_BLOCKED` with `details.reason=CASH_MISMATCH`, `expected_amount`, `cash_amount`, and `difference`; an excess greater than `$1.00` requires `customer_will_give_change=true`, or returns `details.reason=CHANGE_REQUIRED` with the same amounts. The backend calculates the change as gross cash minus document amount. Differences within `±$1.00` are accepted without a change line.
6. The private image file is readable; otherwise `details.reason=IMAGE_UNAVAILABLE`. The response never includes paths; the condition is logged.

Each blocked case returns `409` with `code=DOCUMENT_GENERATION_BLOCKED`:

```json
{
  "message": "The delivery document cannot be generated.",
  "code": "DOCUMENT_GENERATION_BLOCKED",
  "details": { "reason": "MISSING_IMAGE" }
}
```

A successful generation writes one `document_generated` event with `delivery_id`, the reason `Documento Word generado`, and no changes. Generation never modifies the Record, Delivery, denominations, or Image. The file is not stored; the temporary copy is deleted after it is sent.

Errors: `401` unauthenticated; `403` Viewer; `404` missing Delivery; `419` invalid CSRF; `422` malformed or unsupported document adjustment; `409 DOCUMENT_GENERATION_BLOCKED` with `INVALID_RECORD_STATE`, `MISSING_IMAGE`, `STALE_DELIVERY`, `CASH_MISMATCH`, `CHANGE_REQUIRED`, or `IMAGE_UNAVAILABLE`; a generic safe `500` if document construction fails, with no history written.

## Reports and Excel (SPEC 13)

Both routes require Laravel's authenticated Sanctum session. They are read-only `GET` requests, so they need no CSRF token. `EDITOR` and `VIEWER` may call both.

| Method | Path | Purpose | Authentication / authorization |
| --- | --- | --- | --- |
| `GET` | `/api/reports` | Official totals, company breakdown, and paginated included records. | Authenticated `EDITOR` or `VIEWER` |
| `GET` | `/api/documents/excel` | Generate and return the `.xlsx` for the same filters. | Authenticated `EDITOR` or `VIEWER` |

### Filters

| Parameter | Rule | Applies to |
| --- | --- | --- |
| `year` | Required, integer `1..9999` | `Record.year` |
| `month` | Optional, integer `1..12` | Month of `Record.week_end_date` |
| `week` | Optional, integer `1..53` | `Record.week` |
| `company_id` | Optional, existing company id | `Record.company_id` |
| `page` | Optional, integer `>= 1`, default `1` | Included-records list only |
| `per_page` | Optional, `1..100`, default `15` | Included-records list only |
| `format` | Optional, `resumen` (default) or `detallado` | `GET /api/documents/excel` only (SPEC 33) |

- `Record.status = CONFIRMED` is always applied; no parameter can include other statuses.
- Filters combine with `AND`; `month` and `week` may be sent together.
- Invalid filters return Laravel's standard `422`.
- `GET /api/documents/excel` ignores `page` and `per_page` and always exports the full filtered set.
- `format` is validated only by `GET /api/documents/excel` (`ExportReportRequest`); any other value returns `422`. `GET /api/reports` does not accept it and ignores it.

### `GET /api/reports`

A successful response is `200`:

```json
{
  "data": {
    "filters": { "year": 2026, "month": 9, "week": 38, "company_id": 7 },
    "period": { "week_start_date": "2026-08-28", "week_end_date": "2026-09-15" },
    "totals": {
      "records_count": 16,
      "income_total": "150000.00",
      "commission_total": "3000.00",
      "return_total": "147000.00"
    },
    "companies": [
      {
        "company": { "id": 7, "name": "Empresa A" },
        "records_count": 8,
        "income_total": "50000.00",
        "commission_total": "1000.00",
        "return_total": "49000.00"
      }
    ],
    "records": [
      {
        "id": 42,
        "company": { "id": 7, "name": "Empresa A" },
        "year": 2026,
        "week": 38,
        "week_start_date": "2026-09-07",
        "week_end_date": "2026-09-13",
        "details_count": 2,
        "income_total": "10000.00",
        "commission_total": "200.00",
        "return_total": "9800.00",
        "delivery_date": "2026-09-15"
      }
    ]
  },
  "meta": { "current_page": 1, "per_page": 15, "total": 16, "last_page": 2 }
}
```

- Filters that were not sent are `null` in `filters`.
- `period` is the earliest `week_start_date` and the latest `week_end_date` of the included records, and `null` when there are none.
- `totals` and `companies` always cover the full filtered set, not only the requested page.
- Amounts are decimal strings with two decimals. With no results, totals are `"0.00"`, `companies` is `[]`, and `records` is `[]`.
- `delivery_date` is `null` when the Record has no Delivery.
- Companies are ordered by name. Records are ordered by company name, `year`, `week`, `week_start_date`, and `id`.
- `commission_total` and `return_total` add up `records.commission` and `records.return_amount`; `income_total` adds up movement incomes in a per-Record subquery, so a Record with several movements is counted once (SPEC 27).

### `GET /api/documents/excel`

A successful response is `200` with a binary body and:

- `Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`
- `Content-Disposition: attachment; filename="Reporte_Semana_38_2026.xlsx"`
- `Cache-Control: private, no-store`

With `format=resumen` or no `format`, the workbook has one sheet, `Reporte`, with a block per company and a `TOTAL GLOBAL` row (SPEC 33); an empty result returns `200` with only `TOTAL GLOBAL` at `0`. With `format=detallado`, the workbook has the sheets `Resumen`, `Registros`, `Detalles`, and `Efectivo` (SPEC 13); an empty result returns `200` with the four sheets. Neither format has an AI extraction sheet or formulas. The file name and headers are the same for both formats. Layouts, number formats, and the file-name rules are defined in [`../document-generation.md`](../document-generation.md). The file is written to a temporary location and deleted after it is sent; the export writes no history.

Errors for both routes: `401` unauthenticated; `422` invalid filters, including a missing `year` or a non-existent `company_id`. A generic, safe `500` is returned if workbook construction fails, with no private details and no temporary file left behind.

## Dashboard (SPEC 18)

`GET /api/dashboard` returns the role-aware summary for the Dashboard work center. It requires an authenticated Sanctum session (`auth:sanctum`) and is read-only, so it needs no CSRF token. `EDITOR` and `VIEWER` may call it. Without a session it returns `401`. It accepts no parameters; unknown parameters are ignored.

The period is the current month in the business time zone `config('tpvs.business_timezone')` (`TPVS_BUSINESS_TIMEZONE`, default `America/Mexico_City`). `app.timezone` is not changed.

Values in this example are illustrative.

```json
{
  "data": {
    "period": { "year": 2026, "month": 11, "timezone": "America/Mexico_City" },
    "status_counts": {
      "needs_review": 4,
      "pending": 3,
      "processing": 2,
      "confirmed_month": 128
    },
    "month_summary": { "confirmed_count": 128, "return_total": "147000.00" },
    "recent_activity": [
      {
        "id": 42,
        "company": { "id": 3, "name": "Company ABC" },
        "year": 2026,
        "week": 38,
        "status": "CONFIRMED",
        "updated_at": "2026-11-09T19:48:00.000000Z"
      }
    ]
  }
}
```

- `status_counts` is present only for `EDITOR`. `VIEWER` receives `period`, `month_summary`, and `recent_activity` only.
- `needs_review`, `pending`, and `processing` count all records in that status, without a period filter. `ERROR` records have no card: they remain visible in `GET /api/records` with a status filter, and the purge removes them after 30 days.
- `confirmed_month` counts records of the current period with the same rule as `GET /api/reports`: `records.year` equals the business year and the month of `week_end_date` equals the business month. Records with a null `week_end_date` are not counted in any month.
- `month_summary.confirmed_count` equals `confirmed_month`. `month_summary.return_total` is the sum of `records.return_amount` for `CONFIRMED` records of the period, with no join to `record_details`, as a decimal string with 2 decimals (`"0.00"` when there is no data). It equals `totals.return_total` of `GET /api/reports` for the same year and month.
- `recent_activity` has at most 5 records of any status, ordered by `updated_at` descending and then `id` descending. `company`, `year`, and `week` may be `null` for IMAGE records that are still provisional. `updated_at` is ISO 8601.
- The response does not include history events, amounts other than the month return, or record details.

Errors: `401` unauthenticated. No `403` exists, because both roles may read.

## Record Images (SPEC 05)

The endpoints below implement private Record image handling. Uploading an image stores and associates the file only; it does not create an AI processing attempt or dispatch a job.

| Method | Path | Purpose | Authentication / authorization |
| --- | --- | --- | --- |
| `POST` | `/api/records/{record}/image` | Upload the first image or replace the active image. | Authenticated `EDITOR` only; stateful SPA requests require CSRF. |
| `GET` | `/api/records/{record}/image` | Stream the associated private image. | Authenticated `EDITOR` or `VIEWER`. |

### Upload

`POST /api/records/{record}/image` accepts `multipart/form-data` with one required `image` file. Accepted detected formats are JPEG, PNG, and WebP; the file must be non-empty and no larger than 10 MiB (10,485,760 bytes). Validate content-derived MIME in addition to client filename and `Content-Type`. The generated storage key uses a server-generated UUID and extension derived from detected MIME. The sanitized original filename is metadata only and never determines a storage path.

The route stores the file on a dedicated private local disk, not the public disk or a disk selected by `FILESYSTEM_DISK`. It accepts any existing Record. The endpoint does not accept client-controlled `record_id`, `file_path`, `mime_type`, or `file_size` fields. Laravel derives association and metadata from the route model, detected file, and stored bytes.

First attachment returns `201` with `{ "data": { "id", "original_file_name", "mime_type", "file_size", "created_at" } }`. A permitted replacement returns `200` with the same shape. Neither response exposes `file_path`, disk root, storage key, or a public URL. Upload does not change Record source/status, create history or `AIProcessing`, or dispatch jobs.

An existing image may be replaced only while it has no associated `AIProcessing` rows. If attempts exist, return `409` with `code=IMAGE_REPLACEMENT_BLOCKED`; keep the current image and all attempts intact. This protects the association between an AI attempt and the bytes it processed. Policy for replacement after AI processing is deferred to the AI pipeline phase.

Store the new file before changing the database reference. Update/create Image metadata in a database transaction while locking the Record and rechecking state and AI attempts. If database persistence fails, remove the new file and preserve the previous association. Delete the old file only after commit. If post-commit cleanup fails, keep the new association active and log the failure for operator cleanup; do not represent the committed database update as rolled back.

### Authorized Image Response

`GET /api/records/{record}/image` returns `200` with the original bytes, the MIME type detected from stored content, `Content-Disposition: inline`, and `Cache-Control: private, no-store`. The response must not redirect to a public URL or disclose physical paths or storage keys. Byte-range behavior is not part of this contract.

If a Record has no associated Image, return `404`.

Unauthenticated requests return `401`; `VIEWER` upload attempts return `403`; missing Records return `404`. Invalid/empty files, unsupported or mismatched content, unsafe/empty sanitized filenames, and files above 10 MiB return Laravel's standard `422` validation response. Storage or metadata persistence failures return `500` with a safe generic message and no exception details or storage paths; the staged file is removed when possible. A post-commit deletion failure does not fail the already committed upload, keeps the new association active, and is logged for operator cleanup. Stateful mutation requests retain Laravel CSRF behavior, including `419` for invalid CSRF.

### Record Image Metadata

The Record resource includes an `image` object or `null`:

```json
{
  "image": {
    "id": 12,
    "original_file_name": "documento.jpg",
    "mime_type": "image/jpeg",
    "file_size": 184320,
    "created_at": "2026-10-15T12:00:00.000000Z"
  }
}
```

The metadata contains no `file_path`, storage key, physical path, or public URL. It is included in Record detail and Record responses where the relation is loaded; a Record without an image reports `image: null`.

## Asynchronous AI Image Extraction (SPEC 08)

These routes require Laravel's authenticated Sanctum session. Stateful browser mutations also require valid CSRF.

| Method | Path | Purpose | Authentication / authorization |
| --- | --- | --- | --- |
| `POST` | `/api/records/from-image` | Accept a private image upload, create a provisional IMAGE Record/Image/AIProcessing aggregate, enqueue extraction after commit, and return `202 Accepted`. | Authenticated `EDITOR`; stateful SPA requests require CSRF. |
| `POST` | `/api/records/{record}/ai-processing/retry` | Retry an IMAGE Record whose Record and AIProcessing statuses are `ERROR`, reusing its single AIProcessing row for exactly one provider call. | Authenticated `EDITOR`; stateful SPA requests require CSRF. |
| `GET` | `/api/records/{id}` | Include the safe `ai_processing` result for an IMAGE record. | Authenticated `EDITOR` or `VIEWER`. |

The creation request accepts only `multipart/form-data` with the `image` field. It does not accept company, status, period, detail, or financial values. Upload type, content validation, size, private disk, and safe metadata follow the Record Image contract above. A successful request creates the Record in `PENDING`, Image association, AIProcessing in `PENDING`, and a single `record_created` history event with a `status` change from null to `PENDING`, the authenticated user, and fixed reason `Registro creado desde imagen`, all atomically, then returns `202` with the provisional Record resource. Queue dispatch occurs only after commit. If persistence fails, the transaction is rolled back and the newly staged file is removed where possible; if dispatch fails after commit, both processing models are moved to `ERROR` with a safe diagnostic code.

`ai_processing` may expose `status`, `provider`, `model`, `started_at`, `completed_at`, `normalized_extraction`, `issues`, and `unconvertible_numeric_count`. It must never expose `raw_response`, private storage metadata, provider host/configuration, stack traces, or unsanitized exceptions. The latest raw provider response is retained in backend persistence for diagnosis but is not serialized or written to public logs.

An extraction that is structurally usable completes as `AIProcessing.COMPLETED` and `Record.NEEDS_REVIEW`, including when fields are missing or issues remain. Structural failures, non-transient provider errors, or five or more non-convertible non-null numeric values complete as `AIProcessing.ERROR` and `Record.ERROR`; no partial domain values are applied for the five-or-more case. Zero through four such values allow the other usable values to be proposed and still require human review. AI never confirms a Record.

Only an IMAGE Record with an active Image and AIProcessing `ERROR` is eligible for manual retry. Other states return `409` with a stable business code. Automatic retries are limited to transient connection, timeout, and HTTP 5xx failures: at most three provider calls in the initial cycle. A manual retry performs one call per request; Editors may request another after a subsequent `ERROR`. Duplicate jobs must not repeat a completed extraction or overwrite a usable result.

Authentication and authorization errors remain `401` and `403`; invalid CSRF remains `419`; missing Record is `404`; invalid upload is `422`; disallowed retry is `409`. Asynchronous provider errors are persisted and do not change the original `202` response.

The `202` response uses the Record resource envelope (`data`) and initially returns `PENDING` states. The API resource never includes the provider response body, private storage key, or internal error detail.
