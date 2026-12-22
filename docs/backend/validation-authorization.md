# Validation and Authorization

## Three Validation Boundaries

```text
HTTP validation
  -> Is the request shape and input acceptable?

Business validation
  -> Does the data obey TPVS rules?

Authorization
  -> Is this user allowed to perform this action?
```

Do not replace one boundary with another.

## HTTP Validation

Use Laravel Form Requests for endpoint payloads. Validate types, required fields, formats, limits, file properties, and relationships before calling an application workflow.

## Business Validation

Business validators must enforce the rules in `docs/business-rules.md`, including financial consistency, state transitions, confirmed-only reporting, delivery cash reconciliation, and human confirmation.

Backend calculations are authoritative. AI values are input for review, never official financial truth.

## Authentication and Authorization Status

Authentication is implemented with Laravel Sanctum stateful SPA authentication backed by the Laravel database session. Authenticated users may read permitted resources; only `EDITOR` may mutate. The `auth:sanctum` and `editor` middleware are available for route groups.

| Action | Editor | Viewer |
| --- | --- | --- |
| View records and reports | Yes | Yes |
| Create or upload | Yes | No |
| Edit, confirm, or delete | Yes | No |
| Prepare delivery | Yes | No |
| Generate reports | Yes | Yes |
| View a Record image | Yes | Yes |

Implement resource-specific permissions with Laravel Policies as each resource is introduced. Feature tests currently verify the central allowed and forbidden role behavior.

Protect state-changing requests with Laravel CSRF validation. The Next.js BFF is the browser-facing same-origin boundary and must forward the session cookie and `X-XSRF-TOKEN`; do not exempt API mutations from CSRF to simplify the proxy.

## Records (SPEC 04, 09, 10)

The Records API contract is documented in [`api-contract.md`](api-contract.md). Keep this validation guidance aligned with the implementation. SPEC 10 adds field-level history and audited reopening.

### Authorization and Allowed Operations

| Operation | `EDITOR` | `VIEWER` |
| --- | --- | --- |
| List and view any record | Yes | Yes |
| Read any record's change history | Yes | Yes |
| Create a manual record | Yes | No (`403`) |
| Replace a `MANUAL` or `IMAGE` record in `NEEDS_REVIEW` or `CONFIRMED` | Yes | No (`403`) |
| Confirm a record in `NEEDS_REVIEW` | Yes | No (`403`) |
| Delete a record in `NEEDS_REVIEW`, `ERROR`, or `CONFIRMED` | Yes | No (`403`) |
| Replace or confirm a record in another state, or delete a `PENDING` or `PROCESSING` record | No (`409`) | No (`403`) |

Every mutation must authorize on the backend, including requests made directly to Laravel or through the BFF. Client-hidden controls are only presentation.

## Company Receivers (SPEC 41)

- `CompanyReceiverPolicy::create()`, `update()` and `delete()` allow only `EDITOR`. Reading the list follows `CompanyPolicy::view()` (`EDITOR` and `VIEWER`).
- `StoreCompanyReceiverRequest` and `UpdateCompanyReceiverRequest` authorize before validating, so a `VIEWER` gets `403` even with an invalid payload. Both share the rules of `ValidatesCompanyReceiverName`: trimmed required name up to 255 characters, optional boolean `is_default`, and a duplicate check within the company that excludes the receiver itself on update.
- Setting the default runs in `SetDefaultCompanyReceiver` under the company row lock; the partial unique index backs it up.
- `UpsertDeliveryRequest` checks `received_by_name` against the record's company catalog and against the value already saved on that record's delivery, and stores the catalog spelling. The check is on the request, so the action only persists validated data.

## Record Images (SPEC 05)

The image endpoint contract is documented in [`api-contract.md`](api-contract.md).

| Operation | `EDITOR` | `VIEWER` |
| --- | --- | --- |
| Upload or replace a Record image | Yes, except an image with AI attempts | No (`403`) |
| View a Record image | Yes | Yes |

Require `auth:sanctum` on both routes. The upload is state-changing and retains stateful CSRF validation. Authorize image access through the parent Record Policy; do not expose an independent public image URL or rely on frontend visibility.

Validate the uploaded file as non-empty JPEG, PNG, or WebP no larger than 10 MiB. Determine MIME from the content and do not trust the supplied content type or extension alone. Sanitize the client filename before persisting it as metadata and generate the storage key on the server. Reject unsupported content, mismatches, invalid filenames, and oversize files with the standard `422` response.

Only `EDITOR` may upload or replace. `VIEWER` mutation attempts return `403`. A Record without an image returns `404` on GET. Replacing an image that has associated `AIProcessing` rows returns `409 IMAGE_REPLACEMENT_BLOCKED`, preserving processing provenance.

The upload must not change source/status, create History or AIProcessing, or enqueue work. Keep file and database consistency with a generated new file, transactionally updated association under a Record lock, compensation on database failure, and post-commit deletion of the old file. Staging/database failures return a generic `500` without internal details; filesystem cleanup failure after commit is diagnostic/operational and must not undo or misreport the committed database association.

## Company Rename and Deletion (SPEC 35)

- `CompanyPolicy::update()` and `CompanyPolicy::delete()` allow only `EDITOR`. `UpdateCompanyRequest` and `StoreCompanyRequest` share the name rules through the `ValidatesCompanyName` trait; the update rule excludes the company itself from the duplicate check.
- `DeleteCompanyRequest` checks `confirm_name` after trimming it, with an exact, case-sensitive comparison against the stored name. A mismatch is a `422` on `confirm_name`, not a `403`.
- Deleting needs no record-level check beyond the company policy: the cascade is an explicit domain action (`App\Domain\Companies\Actions\DeleteCompany`), so no other code path deletes records or history by accident.

### HTTP and Period Validation

Use Form Requests for list, create, replace, confirmation, and deletion inputs. Validate the company relationship, required general fields, detail array shape, decimal precision, mutually exclusive commission inputs, all query filter types, and no payload for deletion. Return the standard Laravel `422` response for malformed or invalid user input.

`year` and `week` are business period identifiers: `year` is the calendar year and `week` is an integer from 1 to 53. Do not validate against ISO or derive dates from these values. Require valid `week_start_date` and `week_end_date` dates with start not after end. Do not impose weekdays or a fixed range length. When a list query supplies `week`, require `year` as well.

### Business Validation and Financial Arithmetic

Manual capture and review correction require one Record-level `commission_percentage` from 0 through 100 with at most two decimal places (SPEC 27). Every detail requires `affiliation`, `bank`, and a non-negative `income` with at most two decimal places. At least one detail is required, and the total income may not exceed `9999999999.99`. `branch`, root `commission`/`return_amount`, and per-detail `branch`, `commission_percentage`, `commission`, and `return_amount` are prohibited. There is no fixed commission.

Use decimal arithmetic, not binary floating-point arithmetic, for financial calculations. `RecordFinancials` calculates the commission once over the total income with `ROUND_HALF_UP` to two decimal places, and `return_amount = total income - commission`; Laravel stores both on the Record. Do not accept a commission, return, or Record-level totals from the client. All values are persisted at their schema's decimal precision.

A valid new manual aggregate is created with `source=MANUAL` and status `CONFIRMED`, because the Editor enters and reviews the data in one operation. Create a single History `record_created` event with null previous value, new value `CONFIRMED`, authenticated actor, and fixed reason `Registro creado manualmente`. Do not create a creation `status` event, an Image, AIProcessing, or an AI job. A Record, its details, and History are persisted in one transaction. Image creation follows the same rule with new value `PENDING` and fixed reason `Registro creado desde imagen`.

Replacement is full-aggregate rather than partial: validate all fields and details, accept an optional reason (`null`, blank, or omitted are stored as `''`; a value is trimmed and limited to 2000 characters), and allow only `MANUAL` or `IMAGE` in `NEEDS_REVIEW` or `CONFIRMED`. Update the Record, replace its details in submitted order, and write one history event with the field-level diff in one transaction under a Record row lock. Canonicalize values before comparison: dates `Y-m-d`; amounts and percentages with two decimals; integers as text; enum values for status/source; company name instead of id; and `details[N].campo` for detail fields, with `N` 1-based and equal to `order`. Write one change per changed field; added details produce null-to-value changes and removed details produce value-to-null changes. `delivery_id` is set only on delivery and Word events.

For `NEEDS_REVIEW`, the event is `record_reviewed` if the record was never `CONFIRMED` and `record_corrected` if it was; if no field differs, the event has no changes, and Laravel responds `200` without changing state. For `CONFIRMED`, a different aggregate writes a `record_reopened` event with the supplied reason, the `status` change `CONFIRMED -> NEEDS_REVIEW` first and then the field diff, and returns the record in `NEEDS_REVIEW`; a no-change replacement returns `422 RECORD_UPDATE_NO_CHANGES` with `details.reason=NO_CHANGES` and writes nothing. Reopening requires a separate confirmation afterward. `PENDING`, `PROCESSING`, and `ERROR` records return `409 RECORD_UPDATE_BLOCKED` with `details.reason=INVALID_STATE`. Do not allow the endpoint to change source/status directly. For IMAGE records, the associated Image and `AIProcessing` row/result must remain unchanged; correction or reopening must not re-run AI, replace the image, or alter AI evidence.

A failure while writing the aggregate, details, or history event and its changes must roll back all of them.

### History Query Validation

`GET /api/records/{id}/history` requires `auth:sanctum` and permits `EDITOR` and `VIEWER`. Validate `page` as an integer of at least 1 and `per_page` as an integer from 1 to 100, defaulting to 50; invalid values return the standard `422` response. Order by `created_at` descending and `id` descending. The response exposes only `id`, `field_name`, `previous_value`, `new_value`, `reason`, `created_at`, and the acting user's `id`, `name`, and `email`. Do not expose AIProcessing data, raw provider responses, private paths, tokens, or exception details. The history is append-only; do not add update or delete endpoints.

Confirmation requires `NEEDS_REVIEW` and a complete, business-valid aggregate. Revalidate the persisted data, allow both `MANUAL` and `IMAGE`, and transactionally persist status `CONFIRMED` with a History status transition. Use the fixed reason `Registro manual confirmado` for MANUAL and `Registro de imagen confirmado` for IMAGE. IMAGE confirmation additionally requires an active Image, company, business period, and complete movement data. AI issues do not by themselves block confirmation after the aggregate passes backend validation. Manual creation confirms in its creation transaction instead. Do not accept a client-provided target state or confirmation reason. Invalid state transitions return `409` with a stable business error code; no partial writes are allowed.

Deletion (SPEC 37) takes no body and no reason; a body with fields returns `422`. It allows only `NEEDS_REVIEW`, `ERROR`, or `CONFIRMED` records for an `EDITOR`. Lock the Record, recheck its state, and delete its history events and then the Record inside one transaction; the rest cascades. Image files are removed after the commit. `PENDING` and `PROCESSING` records return `409 RECORD_DELETION_BLOCKED`, and nothing is written. The server log records the deletion; no history event is created.

The list's `month` filter uses `week_end_date`, consistent with the product reporting convention. Search is a case-insensitive substring over company name and any detail's affiliation or bank. The income total is derived from details; the commission and return are calculated by Laravel and stored on the Record (SPEC 27). Schema nullability supports provisional IMAGE records; create/replace requests and confirmation validation continue to require complete company, period, and movement data.

## Delivery — SPEC 11 Contract Decisions

The delivery contract is documented in [`api-contract.md`](api-contract.md) and is implemented incrementally under SPEC 11. Keep this validation guidance aligned with the verified implementation.

### Authorization and Allowed Operations

| Operation | `EDITOR` | `VIEWER` |
| --- | --- | --- |
| Read a Record's delivery | Yes | Yes |
| Create or update a Record's delivery | Yes, only when the Record is `CONFIRMED` | No (`403`) |
| Prepare a delivery for another Record state | No (`409`) | No (`403`) |

Require `auth:sanctum` on both routes. Authorize reads through the parent Record Policy for both roles and mutations for `EDITOR` only. Do not rely on frontend visibility.

### HTTP and Business Validation

`PUT /api/records/{record}/delivery` replaces the complete preparation. Validate a required valid `delivery_date`, a required trimmed `delivered_by_name`, an optional nullable `received_by_name` that must be empty, the value already saved, or a receiver of the record's company (SPEC 41), and a required `denominations` array. A denomination value must be a decimal string with at most two decimals from the official set `1000`, `500`, `200`, `100`, `50`, `20`, `10`, `5`, `2`, `1`, and `0.50`. Quantity must be an integer greater than or equal to zero. Reject prohibited client fields such as `prepared_return_amount`, `record_id`, `status`, `source`, `reason`, `document_return_amount`, `customer_will_give_change`, `change_amount`, or aggregate totals.

Discard zero-quantity rows before duplicate validation and persistence. Two positive rows with the same normalized denomination return `422`. An empty breakdown is valid only when the current Record return total is `0.00`; the save-time tolerance does not change this constraint.

Only a `CONFIRMED` Record may be prepared. Lock the Record and any existing Delivery, recheck the state, and derive `prepared_return_amount` from the current sum of `RecordDetail.return_amount`. At preparation save, compare in integer cents and allow gross cash up to `$1.00` below the return or any excess; a larger shortfall returns `409 DELIVERY_PREPARATION_BLOCKED` with `details.reason=CASH_MISMATCH`, `expected_amount`, `cash_amount`, and `difference`. Never use binary floating-point arithmetic. Another Record state returns `409 DELIVERY_PREPARATION_BLOCKED` with `details.reason=INVALID_RECORD_STATE`.

For Word generation, validate the required `document_return_amount` and `customer_will_give_change` JSON fields. The document amount must be one of the three values derived from the current official return: same whole pesos with `.00`, same whole pesos with `.50`, or the next whole peso with `.00`. Under the Record and Delivery locks, compare gross cash with this amount: allow differences within `±$1.00` without change; block a shortfall greater than `$1.00` with `CASH_MISMATCH`; require `customer_will_give_change=true` for an excess greater than `$1.00`, otherwise return `CHANGE_REQUIRED`. Derive the change on the server. These request values and the calculated change are not persisted.

An existing Delivery is updated in place; do not create a version, a second row, or a delivery status. A stale Delivery may be updated with a new breakdown that meets the save-time tolerance against the current return total. An identical preparation returns `200` without History or `updated_at` changes.

Persist the Delivery, its positive denominations, and one history event with its field changes in one transaction under the Record lock. Delivery events (`delivery_created`, `delivery_updated`) use `record_id`, `delivery_id`, the authenticated user, canonical values, and the fixed reasons `Preparación de entrega creada` or `Preparación de entrega actualizada`. Audited fields are `delivery_date`, `delivered_by_name`, `received_by_name`, `prepared_return_amount`, and `denominations[1000.00]`-style entries using the canonical denomination with two decimals. A persistence failure rolls back all delivery, denomination, and history changes.

Preparing a Delivery must not change the Record status, fields, movements, Image, or AIProcessing evidence.
