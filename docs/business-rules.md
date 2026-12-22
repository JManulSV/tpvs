# Business Rules, Validations, and State Machine

## 1. Core Business Principle

For image-based records, AI interprets the image, the backend validates the financial data, and the person reviews and confirms the result. For manual records, the Editor reviews the data while entering it, and Laravel validates and confirms the record when it is saved.

## 2. Record States

### States
- `PENDING`
- `PROCESSING`
- `NEEDS_REVIEW`
- `ERROR`
- `CONFIRMED`

There is no state for a discarded record. An Editor deletes it physically (SPEC 37, see section 12), and it no longer exists.

### State Meaning

| State | Meaning | Included in official reports |
| --- | --- | --- |
| `PENDING` | Record exists but has not started processing | No |
| `PROCESSING` | AI or backend processing is currently running | No |
| `NEEDS_REVIEW` | AI finished, but human review is required | No |
| `ERROR` | A technical failure occurred | No |
| `CONFIRMED` | Record was reviewed, validated, and approved | Yes |

## 3. Allowed Transitions

| From | To | Trigger |
| --- | --- | --- |
| `PENDING` | `PROCESSING` | Processing starts |
| `PROCESSING` | `ERROR` | AI failure, timeout, invalid response, or technical exception |
| `PROCESSING` | `NEEDS_REVIEW` | AI extracted data that needs review |
| `ERROR` | `PROCESSING` | Retry processing |
| `NEEDS_REVIEW` | `CONFIRMED` | User validates and confirms |
| `CONFIRMED` | `NEEDS_REVIEW` | A confirmed record is modified |
| `NEEDS_REVIEW` | `CONFIRMED` | Modified record is revalidated and approved |

Deleting a record in `NEEDS_REVIEW`, `ERROR`, or `CONFIRMED` is not a transition: the record is removed (section 12). `ERROR` records not updated for 30 days are removed the same way by the daily purge.

## 4. Modification Rule for Confirmed Records

A confirmed record cannot be edited in place while remaining confirmed.

Required workflow:
`CONFIRMED` -> modify -> `NEEDS_REVIEW` -> validate -> `CONFIRMED`

Every modification is written to the history as one event with its field changes (SPEC 31). The reason is optional: a modification saved without one stores an empty reason, and the history shows no «Motivo:» line for it (SPEC 36).

## 5. Financial Validation Rules

The commission is one percentage for the whole `Record` (SPEC 27), calculated once over the total income and never per movement:

- Income total = `SUM(record_details.income)`.
- Commission = income total × `commission_percentage` / 100, rounded once to two decimals with `ROUND_HALF_UP`.
- Return = income total − commission.

Example from `test-images/nuevo-formato.png`: `236741.30 × 6.50 / 100 = 15388.1845 → 15388.18`; return `221353.12`. Rounding per movement can differ by a few cents from the printed total, so it is not used: three movements of `100.10` at `6.50%` give `19.52`, not `3 × 6.51 = 19.53`.

`RecordFinancials` is the only implementation of this rule. `CreateManualRecord`, `UpdateRecord`, and `RecordExtractionService` store `commission` and `return_amount` on the `Record` in the same transaction as the movements.

### `commission_percentage`

- type: `DECIMAL(5,2)` on `records`, from `0` to `100` with at most two decimals; `5.00` means 5 percent.
- Required for MANUAL creation, replacement, and confirmation. It may be null only on a provisional IMAGE record whose percentage was not read; the commission and return then stay null too.
- Only percentage commission exists. There is no fixed or mixed commission, and the printed commission is never used as a fallback.

### Limits

- The total income of a Record may not exceed `9999999999.99`, the largest value that `records.commission` and `records.return_amount` (`decimal(12,2)`) can hold. MANUAL capture and replacement return `422` on `details`. An IMAGE extraction adds `RECORD_TOTAL_OUT_OF_RANGE` and leaves the commission and return null.

### Validation Result

A record is valid for confirmation only when it has a percentage, every movement has affiliation, bank, and income, and the stored `commission` and `return_amount` equal a fresh `RecordFinancials` calculation. Otherwise confirmation returns `409 RECORD_CONFIRMATION_BLOCKED` with `details.reason=BUSINESS_VALIDATION_FAILED` and the record stays in `NEEDS_REVIEW`.

## 6. Report Inclusion Rule

Only `CONFIRMED` records are included in official reports, Excel, and Word documents. A deleted record (SPEC 37) is no longer in any report, so the report of a month that contained a confirmed record changes when that record is deleted.

Excluded:
- `PENDING`
- `PROCESSING`
- `NEEDS_REVIEW`
- `ERROR`

## 7. Operational Rules

- A record can contain multiple movement details.
- A record can be created from an image or manually.
- Image-based records may have one image and one AI processing flow.
- Manual records are created without an image and do not create AI processing attempts; an image may be attached to the Record later.
- A Word delivery document requires an image even for manually created records.
- A manual Record may receive an Image later without creating an AI processing attempt for that attachment.
- A confirmed Record may have zero or one Delivery preparation.
- A Delivery centralizes delivery date, delivering/receiving names, the prepared return amount, and cash denominations.
- Delivery preparation does not introduce separate delivery states or versions in the MVP.
- If the Record's current return total differs from the Delivery's prepared return amount, the preparation is stale and must be updated before Word generation.
- Every image processing attempt must be preserved.
- The final image replaces the active one; old images are not part of the active record flow.
- The change history (`history_events` and `history_changes`) is the only required audit mechanism for the MVP. It belongs to its record: deleting the record deletes its history, and the server log keeps the trace of the deletion (SPEC 37).

## 8. Business Week and Year Rule

The business period must be stored as a combination of:
- `week`: the week identifier within the year
- `year`: the calendar year that owns that week number

This means the week is not a standalone label. It must always be interpreted together with the year.

Examples:
- Week 1 of 2026
- Week 32 of 2026

Validation expectations:
- `week` is the business's week identifier and is stored as an integer from 1 to 53.
- `year` is the calendar/business year selected by the Editor and is stored with `week` in `Record`.
- Do not interpret the business week as an ISO week or derive its dates from the number.
- `week_start_date` and `week_end_date` are valid dates chosen according to the operational calendar; they need not be Monday and Sunday.
- `week_start_date` must not be later than `week_end_date`.
- Reports and filters treat week and year as a combined business-period key.
- If a period crosses two months, month-based reports use the month containing `week_end_date`.

## 9. Company Name Rule

Company names can be corrected by an `EDITOR` (SPEC 35). A rename applies everywhere: reports, Excel, Word documents and lists show the new name. The change history of a record keeps the name that was stored when each change happened, because history stores the name text, not the company id.

Validation expectations:
- The `name` field is set on creation.
- An `EDITOR` can rename a company. The name follows the same rule as creation: trimmed, at most 255 characters, and unique after trimming and case-insensitive comparison, excluding the company itself.
- Renaming a company only to change case or spacing is valid.
- A company can be deleted only by an `EDITOR`, with the exact name typed as confirmation (SPEC 35, see the data model).

## 9a. Company Receivers Rule (SPEC 41)

Each company has a catalog of people who receive deliveries, managed by an `EDITOR` in `/companies`.

- A receiver has a name, unique within its company after trimming and case-insensitive comparison. The same name can exist in two companies.
- A company has at most one default receiver. It may have none.
- A delivery stores the receiver's name as a copy in `received_by_name`. Editing or deleting a receiver never changes a saved delivery, its history, its Word document or the Excel.
- Choosing a receiver in a delivery is optional. A saved name that has left the catalog remains valid on later saves; a new name must be a receiver of the record's company.
- Deleting a company deletes its receivers too.

## 10. Record Source Rule

Every record has a source:

- `IMAGE`
- `MANUAL`

### IMAGE

The record was created from an uploaded image.

It may include:
- `Image`
- `AIProcessing`

### MANUAL

The record was created manually by the Editor.

It does not require:
- `Image`
- `AIProcessing`

Manual capture keeps the office working when the image is unreadable, the supplier sent no image, the AI provider is unavailable, or an extraordinary case occurs. It uses the same `Record` model; there is no separate entity.

MANUAL creation requires the company, all period fields, and the global `commission_percentage` (these may be null only on provisional IMAGE records). Each movement requires its own `affiliation`, `bank`, and `income`; its positive `order` comes from its position in the submitted array. MANUAL capture never accepts missing movement values.

A valid manual record is confirmed when the Editor saves it, because the Editor enters and reviews the data in the same workflow. The creation transaction records a single `record_created` event with one `status` change from null to `CONFIRMED`. The audited `CONFIRMED -> NEEDS_REVIEW -> CONFIRMED` editing workflow is available through the record replacement endpoint.

### Shared Rule

Both sources use the same financial business validation rules. Image-derived records require later human review before confirmation. A valid manual record is confirmed during creation because the Editor reviews it while entering the data.

## 11. Delivery Rules

- A Delivery can only be prepared for a `CONFIRMED` Record.
- There is at most one Delivery row per Record in the MVP. Preparing again updates that row; delivery versions are not stored.
- The official return is `Record.return_amount`, calculated once by Laravel over the total income (SPEC 27). The backend derives `prepared_return_amount` from that current value on every successful preparation; clients cannot set it.
- `prepared_return_amount` stores the amount the cash preparation was checked against. Compare it with the current Record return total to detect stale preparation.
- Updating a stale preparation updates this same Delivery row; no delivery versions or delivery status enum are added in the MVP.
- Cash denominations belong to Delivery, not directly to Record.
- **Transfer and cash split (SPEC 28).** The Editor splits the official return between a bank transfer and cash. The stored input is `requested_cash_amount`, the cash the customer asks for: at least `0.00` and at most the current official return, otherwise the save is blocked with `CASH_REQUEST_EXCEEDS_RETURN`. The Editor also enters `cash_commission_percentage`, an extra commission between `0` and `100` that applies only to the cash; there is no default per company or Record. Laravel calculates, with `Money` in integer cents and half-up rounding to the cent:
  - `transfer_amount = prepared_return_amount − requested_cash_amount` (derived, not stored);
  - `cash_commission = requested_cash_amount × cash_commission_percentage`;
  - `cash_amount = requested_cash_amount − cash_commission`, the cash to deliver.
  The transfer carries only the base commission already included in the official return. Clients never send the derived amounts. Example: return `200.00`, cash `100.00` at `10`% → transfer `100.00`, commission `10.00`, cash to deliver `90.00`.
- At preparation save, the gross denomination sum may be up to `$1.00` below `cash_amount` or any amount above it. A larger shortfall blocks the save with `CASH_MISMATCH`. Comparisons use integer cents.
- Only denomination rows with `quantity > 0` are stored. Zero-quantity rows are ignored.
- An empty denomination breakdown is valid only when `cash_amount` is `0.00`; the save-time `$1.00` shortfall allowance does not remove this constraint. With `cash_amount = 0.00` the breakdown must be empty: cash the Word would not show is rejected.
- The official MVP denominations are `1000`, `500`, `200`, `100`, `50`, `20`, `10`, `5`, `2`, `1`, and `0.50`.
- `prepared_return_amount` always remains the current official Record return total; denomination excess is gross cash and does not change the official Record or return.
- Word generation uses one of three ephemeral document amounts derived from `cash_amount`: the same whole-peso amount ending in `.00`, the same whole-peso amount ending in `.50`, or the next whole peso ending in `.00`. For example, `$1,298.57` offers `$1,298.00`, `$1,298.50`, and `$1,299.00`. With `cash_amount = 0.00` the only document amount is `0.00` and there is no customer change.
- For Word reconciliation, compare gross cash with the selected document amount. A difference from `$1.00` below through `$1.00` above is accepted without a change line. A shortfall greater than `$1.00` blocks generation with `CASH_MISMATCH`.
- A gross excess greater than `$1.00` requires the Editor to declare that the customer will give change; otherwise generation is blocked with `CHANGE_REQUIRED`. Laravel calculates change as gross cash minus the selected document amount. Excesses of `$1.00` or less do not print a change line.
- The selected document amount and customer-change declaration are request-time values only. They are not persisted or audited. The Word statement amount and amount in words use the RETURN total, `transfer_amount` plus `cash_amount`, with its cents (SPEC 34); the selected document amount drives the cash breakdown and the «IMPORTE DE ENTREGA» card, and the denomination table continues to show gross cash.
- A stale Delivery keeps its `requested_cash_amount` when prepared again; the transfer becomes the current return minus that cash.
- The transfer and the extra commission do not reach reports, Excel, or the dashboard; those keep using `Record.return_amount`.
- Preparing or updating a Delivery does not change the Record status, fields, or movements.
- Each delivery preparation writes one history event with `delivery_id` and the authenticated user: `delivery_created` with the reason `Preparación de entrega creada`, or `delivery_updated` with `Preparación de entrega actualizada`. The event lists canonical previous/new values per field. An identical update writes no event.
- `received_by_name` is optional. It must be empty, the value already saved on the delivery, or a receiver of the record's company (SPEC 41); the catalog spelling is stored.
- Word generation additionally requires the Record's associated Image.
- A manual Record may be created and confirmed without an Image; an Image must be attached before Word generation.

## 11a. Word Delivery Document Rules

- Only `EDITOR` may generate the Word delivery document.
- Generation requires a `CONFIRMED` Record, an associated Image with a readable file, a Delivery whose `prepared_return_amount` equals the current Record return total, a valid selected document amount, and cash reconciliation against that selected amount.
- A stale Delivery blocks generation; the Editor must update the Delivery first. The document never uses an older amount.
- The amount in words is produced deterministically by `MoneyToWordsService` in the format `... PESOS CC/100 M.N.`; AI is never used.
- Each successful generation writes one `document_generated` event with `delivery_id`, the reason `Documento Word generado`, and no changes. Blocked or failed generation writes no event.
- Generation never changes the Record, Delivery, denominations, or Image. The generated file is not stored.

## 12. Review, Correction, Confirmation, and Deletion Rules

- Only an authenticated `EDITOR` may correct, reopen, confirm, delete, or retry a record. `VIEWER` may read records, images, AI diagnostics, and change history but cannot mutate them.
- A record in `NEEDS_REVIEW` may be corrected by replacing its complete business aggregate: company, business period, and ordered movements. Correction preserves `source`, `status`, the associated Image, and the existing `AIProcessing` result.
- A `CONFIRMED` record may be reopened by submitting the same complete aggregate replacement. The record moves to `NEEDS_REVIEW`; the Editor must confirm it again through the separate confirmation step. Reopening preserves `source`, the associated Image, and the existing `AIProcessing` result.
- Correction and reopening accept an optional reason. They must not re-run AI, replace the image after AI attempts, or alter the normalized/raw AI result.
- A replacement of a `NEEDS_REVIEW` aggregate writes one event with the authenticated user, reason (possibly empty), and timestamp, and one change per modified field with its previous and new value. The event is `record_reviewed` if the record was never `CONFIRMED`, or `record_corrected` if it was. A replacement without differences writes the same event with no changes. Reopening writes one `record_reopened` event whose first change is `status` `CONFIRMED -> NEEDS_REVIEW`, followed by the field changes. A no-change replacement of a `CONFIRMED` record is rejected with `422 RECORD_UPDATE_NO_CHANGES`, keeps the record `CONFIRMED`, and writes no history.
- A record may be confirmed only from `NEEDS_REVIEW`, after backend revalidation of the complete aggregate and financial rules.
- AI issues are review signals, not a permanent confirmation block. Once the Editor has corrected the aggregate so it is complete and valid, unresolved AI issues do not prevent confirmation.
- An `EDITOR` may delete a record in `NEEDS_REVIEW`, `ERROR`, or `CONFIRMED` (SPEC 37). Deletion is physical and irreversible. It removes the record, its movements, its Image and the file on disk, its AI processings, its Delivery and cash breakdown, and its history. The UI asks for confirmation, and no reason is required; the server log keeps the record id, company id, previous state, and the counts removed, without supplier data.
- A `PENDING` or `PROCESSING` record cannot be deleted (`409 RECORD_DELETION_BLOCKED`): its AI job is in flight and would write to a missing row.
- The daily purge `records:purge-errors` (02:00, business timezone) deletes `ERROR` records whose `updated_at` is more than 30 days old. Records in `NEEDS_REVIEW` and `CONFIRMED` are never purged automatically.
- Creation, correction, reopening, confirmation, and deletion are transactional with their history events. A failure must leave no partial record, detail, state, or audit changes. Image files are removed only after the transaction commits.
- History events for this workflow (SPEC 31) use these actions; Laravel chooses the action, the frontend only labels it:
  - `record_created` with a `status` change from null to `CONFIRMED` (manual) or `PENDING` (image);
  - `record_reviewed` for a `NEEDS_REVIEW` replacement of a record that was never `CONFIRMED`, and `record_corrected` once it was. "Was `CONFIRMED`" means the record has a `status` change to `CONFIRMED`;
  - `record_reopened` for a `CONFIRMED` replacement: the `status` change to `NEEDS_REVIEW`, then the field changes;
  - `record_confirmed` with a `status` change to `CONFIRMED` and the source-appropriate fixed reason.

  Deletion writes no history event: the history of the deleted record disappears with it (SPEC 37).

### History Value Conventions

- Dates use `Y-m-d`; amounts and percentages use decimal text with two decimals (for example `100.00`).
- `year`, `week`, and detail `order` use integer text. `status` and `source` use the enum value. A company change uses the company name, not its id.
- Detail fields use `details[N].campo` (`affiliation`, `bank`, `income`, `order`), where `N` is 1-based and matches the movement's `order`. Adding or removing a movement writes null to values or values to null.
- `commission_percentage` is a Record field. The Record's `commission` and `return_amount` are derived and write no events of their own; the change is recorded through the percentage or income that caused it.
- `delivery_id` is set on delivery and Word events. Delivery fields use `delivery_date`, `delivered_by_name`, `received_by_name`, `prepared_return_amount`, `requested_cash_amount`, `cash_commission_percentage`, and `denominations[1000.00]`-style entries using the canonical denomination with two decimals. Denomination values store the quantity as integer text. The derived `transfer_amount`, `cash_commission`, and `cash_amount` write no events (SPEC 28).
- Values are canonicalized before comparison, so changes in formatting alone do not create changes.
- AI transitions, retries, and internal pipeline changes are not written to the history; `AIProcessing` remains their technical evidence.
