# Data Model Specification

## 0. Implementation Status

This document defines the approved MVP data model. The TPVS domain schema and Eloquent relationships were initially implemented on 2026-10-08 (roadmap phase 8.3); SPEC 07 updates the base Record and RecordDetail schema before production deployment.

Currently present in Laravel migrations:

- `users`
- `password_reset_tokens`
- `sessions`
- Laravel cache and jobs tables

The TPVS entities below have migrations, Eloquent models, relationships, constraints, and aggregate/constraint tests. Local databases must be rebuilt after the SPEC 07 base schema change; development data is not carried forward. Business API behavior must not be inferred from the presence of database tables.

## 1. Entity Overview

The MVP contains 10 core entities:
- `User`
- `Company`
- `Record`
- `RecordDetail`
- `Image`
- `AIProcessing`
- `HistoryEvent` and `HistoryChange` (section 10)
- `Delivery`
- `DeliveryCashDenomination`

## 2. User

Represents a person who uses the platform.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| id | UUID / bigint | Yes | Primary key |
| name | string | Yes | Display name |
| email | string | Yes | Unique |
| password_hash | string | Yes | Stored as a hash |
| role | enum | Yes | `EDITOR` or `VIEWER` |
| created_at | datetime | Yes | Audit timestamp |
| updated_at | datetime | Yes | Audit timestamp |

Relationship:
- `User 1:N HistoryEvent`

## 3. Company

Catalog of companies.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| id | UUID / bigint | Yes | Primary key |
| name | string | Yes | Business name |
| created_at | datetime | Yes | Audit timestamp |
| updated_at | datetime | Yes | Audit timestamp |

Relationship:
- `Company 0:N Record`; a provisional IMAGE Record may not yet match a catalog company.
- `Company 0:N CompanyReceiver` (SPEC 41); deleting the company deletes its receivers.

Important rule:
- Company names can be corrected by an `EDITOR` (SPEC 35). Reports and documents show the current name; history changes keep the name they stored.
- Deleting a company is an explicit, irreversible action (`DeleteCompany`, SPEC 35). It removes the company, its records and their images, AI processings, deliveries, cash denominations, history events and history changes, in one transaction. Foreign keys stay `restrictOnDelete`, so nothing else deletes records or history by accident. Image files are removed from disk after the commit.

### CompanyReceiver (`company_receivers`, SPEC 41)

A person who can receive a delivery, per company. It is a catalog, not a foreign key from `deliveries`.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| id | bigint | Yes | Primary key |
| company_id | FK | Yes | References `companies`, `cascadeOnDelete` |
| name | string(255) | Yes | Trimmed; `CHECK length(btrim(name)) > 0` |
| is_default | boolean | Yes | Default `false` |
| created_at, updated_at | timestamp | Yes | Audit timestamps |

Indexes:
- `company_receivers_company_normalized_name_unique`: unique on `(company_id, LOWER(BTRIM(name)))`.
- `company_receivers_one_default_per_company`: unique partial index on `(company_id) WHERE is_default`.

`deliveries.received_by_name` is unchanged: a nullable string copy of the name.

## 4. Record

Represents one received document/image and the business record attached to it.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| id | UUID / bigint | Yes | Primary key |
| company_id | FK nullable | No for provisional IMAGE | References `Company`; required for MANUAL creation and confirmation |
| source | enum | Yes | `IMAGE` or `MANUAL` |
| status | enum | Yes | `PENDING`, `PROCESSING`, `NEEDS_REVIEW`, `ERROR`, `CONFIRMED`; a DB check constraint enforces it (SPEC 37 removed `CANCELED`) |
| week | integer nullable | No for provisional IMAGE | Week identifier within the year; required for MANUAL creation and confirmation |
| year | integer nullable | No for provisional IMAGE | Calendar year for the record period; required for MANUAL creation and confirmation |
| week_start_date | date nullable | No for provisional IMAGE | Start date for the business period; required for MANUAL creation and confirmation |
| week_end_date | date nullable | No for provisional IMAGE | End date for the business period; determines the month used by month-based reports; required for MANUAL creation and confirmation |
| commission_percentage | decimal(5,2) nullable | No for provisional IMAGE | Global commission percentage for the whole document (SPEC 27), `CHECK 0 <= x <= 100`; required for MANUAL creation and confirmation |
| commission | decimal(12,2) nullable | No for provisional IMAGE | Calculated by Laravel (`RecordFinancials`): `SUM(record_details.income) × commission_percentage / 100`, rounded once with `ROUND_HALF_UP`; `CHECK >= 0`; never sent by the client |
| return_amount | decimal(12,2) nullable | No for provisional IMAGE | Calculated by Laravel: `SUM(record_details.income) - commission`; `CHECK >= 0`; never sent by the client |
| created_at | datetime | Yes | Audit timestamp |
| updated_at | datetime | Yes | Audit timestamp |

Relationships:
- `Company 0:N Record` while IMAGE data is provisional; MANUAL creation and confirmation require a company.
- `Record 0:1 Image`
- `Record 1:N RecordDetail`
- `Record 1:N HistoryEvent`
- `Record 0:1 Delivery`

Deletion (SPEC 37): `DeleteRecord` deletes the `history_events` of the record first, because `history_events.record_id` and `delivery_id` restrict deletion, and then the `records` row. Details, Image, AI processings, Delivery and cash denominations fall through their cascading foreign keys. The Image file is removed from `record_images` after the commit.

Important rule:
- An image-based record has one image.
- A manual record does not require an image.
- A manual record must have an image before a Word delivery document can be generated.
- A record can contain zero or many movement details while IMAGE extraction is provisional; MANUAL creation and confirmation require at least one complete detail.
- `commission` and `return_amount` are derived values that Laravel stores in the same transaction as the movements (`CreateManualRecord`, `UpdateRecord`, `RecordExtractionService`). `ConfirmRecord` recalculates them and blocks confirmation if they differ. Reports, the dashboard, and deliveries read these columns instead of reproducing the rounding in SQL.
- Both stay `null` when the percentage or any income is missing, which can happen only on a provisional IMAGE record. They also stay `null` when the total income exceeds `9999999999.99` (the `decimal(12,2)` limit); MANUAL capture rejects that total with `422`.
- The income total is not stored; it is `SUM(record_details.income)`.
- The record period is defined by `week` plus `year`.

Reporting note:
- If a week spans two months, month-based reports use the month containing `week_end_date`.

## 5. RecordDetail

Represents each movement inside a record.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| id | UUID / bigint | Yes | Primary key |
| record_id | FK | Yes | References `Record` |
| affiliation | string nullable | No for provisional IMAGE | Movement affiliation; required for MANUAL creation and confirmation |
| bank | string nullable | No for provisional IMAGE | Movement bank, free text (no catalog); required for MANUAL creation and confirmation |
| income | decimal(12,2) nullable | No for provisional IMAGE | Gross amount, `CHECK >= 0`; required for MANUAL creation and confirmation |
| order | integer | Yes | Positive display/order sequence, `UNIQUE(record_id, order)` |
| created_at | datetime | Yes | Audit timestamp |
| updated_at | datetime | Yes | Audit timestamp |

Relationships:
 - `Record 1:N RecordDetail`

RecordDetail has no history relation; movement changes are stored as `details[N].field` changes of the Record's events.

Important rule:
- Since SPEC 27 a movement has no commission, percentage, or return: the commission is global to the `Record`. The former `branch`, `commission_percentage`, `commission`, and `return_amount` columns were removed by editing the base migrations; there was no data migration.
- `RecordDetail` owns affiliation and bank; they are not stored on `Record`. A document may contain several banks.
- Database nullability permits incomplete IMAGE data in `PENDING`, `PROCESSING`, `NEEDS_REVIEW`, or `ERROR`. Application validation still requires complete company, period, and movement fields for MANUAL creation and confirmation.

## 6. Image

Represents the original file attached to the record.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| id | UUID / bigint | Yes | Primary key |
| record_id | FK | Yes | References `Record` |
| original_file_name | string | Yes | Original filename |
| file_path | string | Yes | Local file path or storage key |
| mime_type | string | Yes | Example: `image/jpeg` |
| file_size | bigint | Yes | File size in bytes |
| created_at | datetime | Yes | Audit timestamp |
| updated_at | datetime | Yes | Audit timestamp |

Relationship:
- `Record 0:1 Image`
- `Image 1:N AIProcessing`

## 7. AIProcessing

Represents one AI processing attempt.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| id | UUID / bigint | Yes | Primary key |
| image_id | FK | Yes | References `Image` |
| provider | string | No | AI provider name |
| model | string | No | Model name or version |
| status | enum | Yes | Processing status such as `PENDING`, `PROCESSING`, `NEEDS_REVIEW`, `ERROR`, `COMPLETED` |
| result | JSON / text | No | Raw or normalized AI output |
| error_message | text | No | Failure details |
| started_at | datetime | No | Processing start timestamp |
| completed_at | datetime | No | Processing end timestamp |
| created_at | datetime | Yes | Audit timestamp |
| updated_at | datetime | Yes | Audit timestamp |

Relationship:
- `Image 1:N AIProcessing`

Important rule:
- Do not overwrite previous attempts silently.

## 8. Manual Capture Rule

A manual record uses the same `Record` entity.

It does not create `Image` or `AIProcessing` rows.

At manual creation, no `Image` or `AIProcessing` row is created. An `Image` may be attached to the same Record later without invoking AI.

Manual records still use:
- `RecordDetail`
- `HistoryEvent` and `HistoryChange`

and they use the same business validations as image-based records. The Editor reviews the data during entry, and Laravel creates a valid manual Record directly as `CONFIRMED` in the creation transaction; it does not pass through `NEEDS_REVIEW` or a separate confirmation action. Manual creation writes one `record_created` history event with a `status` change from null to `CONFIRMED` and the fixed reason `Registro creado manualmente`. A `Delivery` and its cash denominations are created later during delivery preparation.

## 9. Delivery

Represents the single editable delivery preparation associated with a confirmed `Record`. It centralizes delivery details and the amount against which cash denominations are reconciled. It is not a generated document or a versioned delivery history.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| id | UUID / bigint | Yes | Primary key |
| record_id | FK | Yes | References `Record`; unique to enforce at most one Delivery per Record |
| delivery_date | date | Yes | Planned or actual date of delivery |
| delivered_by_name | string | Yes | Person who delivers the cash |
| received_by_name | string | No | Person who receives the cash: a copy of the name of a receiver in the company's catalog (SPEC 41), not a foreign key. Changing or deleting the receiver does not change it |
| prepared_return_amount | decimal(12,2) | Yes | Return amount derived from the current Record total when the preparation was saved; used to detect stale preparation |
| requested_cash_amount | decimal(12,2) | Yes | Cash the customer asks for (SPEC 28), entered by the Editor; `CHECK 0 <= x <= prepared_return_amount`. The rest of the official return goes by transfer |
| cash_commission_percentage | decimal(5,2) | Yes | Extra commission applied only to the cash (SPEC 28), entered by the Editor per Delivery; `CHECK 0 <= x <= 100` |
| cash_commission | decimal(12,2) | Yes | Derived: `requested_cash_amount × cash_commission_percentage`, half-up to the cent; `CHECK >= 0` |
| cash_amount | decimal(12,2) | Yes | Derived: `requested_cash_amount − cash_commission`, the cash to deliver; `CHECK >= 0` |
| created_at | datetime | Yes | Audit timestamp |
| updated_at | datetime | Yes | Audit timestamp |

Relationships:
- `Record 0:1 Delivery`
- `Delivery 1:N DeliveryCashDenomination`
- `Delivery 1:N HistoryEvent` (delivery preparation and Word generation)

Important rules:
- A Delivery can only be prepared for a `CONFIRMED` Record.
- The current Record return total is calculated from its details and is not duplicated as the source of truth.
- The backend derives `prepared_return_amount` from the current Record return total on every successful create or update; clients cannot set it.
- `prepared_return_amount` stores the amount the cash preparation was checked against. Compare it with the current Record return total to detect stale preparation.
- `transfer_amount` is not a column: it is `prepared_return_amount − requested_cash_amount`, derived by `App\Domain\Deliveries\DeliverySplit` on read. `cash_commission` and `cash_amount` are stored and recalculated by Laravel on every save; clients never send them (SPEC 28).
- At save time, gross denominations may total up to `$1.00` below `cash_amount` or any amount above it; a larger shortfall blocks preparation. The breakdown must be empty exactly when `cash_amount` is `0.00`.
- `prepared_return_amount` remains the official Record return and is not changed to the gross denomination sum or the later document adjustment.
- Updating a stale preparation updates this same Delivery row; no delivery versions or delivery status enum are added in the MVP.
- Preparing or updating a Delivery does not change the Record status, fields, or movements.
- A valid associated Image is required to generate Word, but it is not required to create a manual Record or prepare its Delivery.
- The generated Word file is ephemeral and is not stored in this entity.
- Delivery changes write one history event with `delivery_id`, the authenticated user, a fixed reason, and one change per field. See section 10.

## 10. HistoryEvent and HistoryChange

Store the human change history, grouped by event (SPEC 31). One `HistoryEvent` is one human action: who, when, why, and which action. Its `HistoryChange` rows are the field-level changes of that action. SPEC 31 replaced the former `histories` table (one row per field) with these two tables; old rows were not kept.

### HistoryEvent (`history_events`)

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| id | bigint | Yes | Primary key |
| record_id | FK | Yes | References `Record`; delivery events also carry the delivery's Record |
| delivery_id | FK nullable | No | References `Delivery` for delivery and Word events; null for record events |
| user_id | FK | Yes | Authenticated user who performed the action |
| action | string | Yes | `App\Enums\HistoryAction` value (see below) |
| reason | text | Yes | Editor's optional reason (empty string when none was given) or a fixed reason |
| created_at | datetime | Yes | Action timestamp; no `updated_at` |

Foreign keys to `records`, `deliveries`, and `users` restrict deletion. Deleting a record or a company removes its history explicitly, in the same transaction (SPEC 35 and SPEC 37). `record_id`, `delivery_id`, `user_id`, `action`, and `created_at` are indexed.

### HistoryChange (`history_changes`)

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| id | bigint | Yes | Primary key; defines the order of changes inside the event |
| history_event_id | FK | Yes | References `HistoryEvent`; cascade on delete; indexed |
| field_name | string | Yes | Canonical field name |
| previous_value | text | No | Canonical previous value |
| new_value | text | No | Canonical new value |

Relationships:
- `User 1:N HistoryEvent`
- `Record 1:N HistoryEvent`
- `Delivery 1:N HistoryEvent` (optional delivery reference)
- `HistoryEvent 1:N HistoryChange`, ordered by `history_changes.id`

### Actions

| `action` | Written by | Changes | `reason` | `delivery_id` |
| --- | --- | --- | --- | --- |
| `record_created` | Manual creation | `status` null → `CONFIRMED` | `Registro creado manualmente` | null |
| `record_created` | Image creation | `status` null → `PENDING` | `Registro creado desde imagen` | null |
| `record_reviewed` | Replacement in `NEEDS_REVIEW` of a Record never `CONFIRMED` | one per changed field, or none | Editor's optional reason (may be empty) | null |
| `record_corrected` | Replacement in `NEEDS_REVIEW` of a Record that was `CONFIRMED` before | one per changed field, or none | Editor's optional reason (may be empty) | null |
| `record_reopened` | Replacement of a `CONFIRMED` Record | `status` `CONFIRMED` → `NEEDS_REVIEW`, then one per changed field | Editor's optional reason (may be empty) | null |
| `record_confirmed` | Confirmation | `status` `NEEDS_REVIEW` → `CONFIRMED` | Fixed reason by source | null |
| `delivery_created` | First delivery preparation | null → value for each persisted field and denomination | `Preparación de entrega creada` | Delivery id |
| `delivery_updated` | Delivery update with differences | one per changed field or denomination | `Preparación de entrega actualizada` | Delivery id |
| `document_generated` | Successful Word generation | none | `Documento Word generado` | Delivery id |

Event rules:
- "Was `CONFIRMED` before" means the Record has a `status` change with `new_value=CONFIRMED`. Laravel checks it inside the transaction, with the Record locked. This covers manual creation, confirmation, and reopening.
- Inside an event, the `status` change comes first, then the fields in snapshot order.
- A `NEEDS_REVIEW` replacement without differences writes a `record_reviewed` or `record_corrected` event with no changes. A `CONFIRMED` replacement without differences is rejected and writes nothing.
- An event and its changes are written in the same transaction as the change they describe.

Value conventions:
- Dates use `Y-m-d`; amounts and percentages use decimal text with two decimals.
- `year`, `week`, and detail `order` use integer text; `status` and `source` use enum values.
- Company changes store the company name, not its id.
- Detail fields use `details[N].campo` (`affiliation`, `bank`, `income`, `order`), with `N` 1-based and equal to the movement `order`. Added details produce null-to-value changes; removed details produce value-to-null changes.
- `commission_percentage` is audited as a Record field. The derived `commission` and `return_amount` write no events (SPEC 27).
- Delivery fields use `delivery_date`, `delivered_by_name`, `received_by_name`, `prepared_return_amount`, `requested_cash_amount`, `cash_commission_percentage`, and `denominations[1000.00]`-style entries using the canonical denomination with two decimals; the stored value is the integer quantity. The derived `cash_commission` and `cash_amount` write no events (SPEC 28).
- Delivery creation writes one change per persisted field with a null previous value. Delivery updates write only changed fields; an identical update writes no event.
- Values are canonicalized before comparison, so formatting-only differences do not create changes.
- AI transitions and retries are not written to the history; `AIProcessing` remains their technical evidence.
- The history is append-only: no update endpoint exists, and events and changes cannot be edited by clients. The only deletion is the physical deletion of a record (SPEC 37) or of a company (SPEC 35), which removes its events and changes with it; the server log keeps the trace.

## 11. DeliveryCashDenomination

Represents each cash denomination and quantity in a `Delivery` preparation.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| id | UUID / bigint | Yes | Primary key |
| delivery_id | FK | Yes | References `Delivery` |
| value | decimal(10,2) | Yes | Denomination value such as 1000, 500, 200, or 0.50 |
| quantity | integer | Yes | Quantity of that denomination |
| created_at | datetime | Yes | Audit timestamp |
| updated_at | datetime | Yes | Audit timestamp |

Relationships:
- `Delivery 1:N DeliveryCashDenomination`

Important rules:
- Only rows with `quantity > 0` are stored; zero-quantity input rows are ignored.
- `UNIQUE(delivery_id, value)` must be enforced.
- Database constraints reject non-positive quantities and denominations outside the official MVP list.
- At save time, `SUM(value × quantity)` may be up to `$1.00` below the Delivery's `cash_amount` or any amount above it, compared in integer cents.
- An empty breakdown is valid only when `cash_amount` is `0.00`, and a non-empty one is rejected in that case (SPEC 28).
- The request-time document adjustment and customer-change declaration are not fields of `Delivery` or `DeliveryCashDenomination` and are not persisted.
- The official MVP denominations are `1000`, `500`, `200`, `100`, `50`, `20`, `10`, `5`, `2`, `1`, and `0.50`.

## 12. ERD Description

Textual ERD:

```text
Company 1 ─── N Record 0..1 Image 0..N AIProcessing
                    │
                    ├── 1 ─── N RecordDetail
                    ├── 0..1 ─── 1 Delivery ─── N DeliveryCashDenomination
                    │
                    └── 1 ─── N HistoryEvent 1 ─── N HistoryChange
User 1 ─────────────┘
Delivery 0..1 ─── N HistoryEvent
```

## 13. Recommended Types

- Money fields: `DECIMAL(12,2)`
- Percentage field: `DECIMAL(5,2)` nullable
- Status fields: enums
- File references: string path or object key
- Audit timestamps: UTC datetimes

## 14. Notes for Implementation

- Use strict decimal handling for financial values.
- Keep the schema minimal and aligned to MVP needs.
- Do not add extra tables for reports or totals unless a concrete need appears later.
- Implement every schema change through a Laravel migration.
- Do not modify an already-applied migration to change shared or deployed schema; create a new migration instead.
- Use Eloquent relationships for aggregate navigation and database transactions for multi-entity business operations.
- Add feature tests for constraints and workflows that cannot be expressed reliably through model unit tests alone.
