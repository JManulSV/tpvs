# Records Feature

## SPECs

SPEC 04 and 07 (manual capture, list, detail), SPEC 05 (images), SPEC 08 and 09 (AI processing, review, confirmation), SPEC 10 (history), SPEC 19–21 (redesign), SPEC 31 (history grouped by event), SPEC 36 (optional edit reason, compact save bar, collapsed history), SPEC 37 (physical deletion; `CANCELED` removed), SPEC 38 (delivery split history labels; no refetch after deletion). Status: [`../../roadmap.md`](../../roadmap.md).

SPEC 21 left out, as recorded in its Decisions: the «Documento vs Sistema» strip, the `radiogroup` origin selector (the screen uses two option cards), and a dedicated `RecordEditor` edit mode (editing still uses `ManualRecordForm`).

## Goal and Scope

Support record consultation, manual capture, and the human review workflow: a list and detail for all record sources and statuses, manual records that Laravel confirms on save, and the review flow that resolves IMAGE proposals in `NEEDS_REVIEW` and failed records in `ERROR`. Screen details are in [`../../ui-ux.md`](../../ui-ux.md); states, business rules, and the manual capture contract are in [`../../business-rules.md`](../../business-rules.md).

## Target Routes and Screens

```text
/records
/records/new
/records/[recordId]
/records/[recordId]/delivery
```

The list supports case-insensitive substring search by company, affiliation, and bank (searching every movement); filters include company, business year, month, week, status, and source. Provisional IMAGE records may lack company, period, movements, or movement values; the list and detail screens render these as unavailable. Pagination uses `page` and `per_page` (default 15, maximum 100), sorted by `updated_at` descending. Month filtering uses the month containing `week_end_date`. The list can start from `status`, `year`, and `month` in the URL; see [Initial filters from the URL](#initial-filters-from-the-url). Its layout and role differences are described in [List layout (SPEC 19)](#list-layout-spec-19). The detail/review screen presents period, company, the record's global commission percentage, each movement's affiliation/bank/income, backend-calculated amounts, current backend status, the authorized image, and safe AI diagnostics. `/records/new` allows choosing manual capture or image upload. The same `/records/{id}` screen acts as detail and as the review workspace for `NEEDS_REVIEW` and `ERROR` records. Confirmed records also link to `/records/{id}/delivery` for delivery preparation.

## Initial filters from the URL

`/records` reads `status`, `year`, and `month` from the query string once, when the screen mounts, and uses them as the starting filters (SPEC 18). The Dashboard links use this: a status cell or «Ir a revisión» opens the list already filtered.

- Accepted values: `status` must be one of the six record statuses; `year` must be a positive integer up to 9999; `month` must be an integer from 1 to 12. Any other value is dropped and the list loads without that filter. An invalid query never produces an error screen.
- A year outside the last eight years is added to the year select so the value is visible.
- Other parameters (`week`, `company_id`, `source`, `search`) are not read from the URL.
- Changing filters on the screen afterwards does not update the URL. Navigating back or refreshing returns to the URL's filters.
- Parsing lives in `frontend/src/features/records/utils/filters.ts` (select options in `utils/filter-options.ts`) and is covered by `frontend/tests/records.test.ts`.

## List layout (SPEC 19)

`/records` renders inside the shared app shell and follows the `RecordsEditor{,Mobile}` templates in `docs/design/templates/`, translated to the global design tokens. The page keeps a single visible `<h1>` («Registros»); search, «Nuevo registro», and notifications are not repeated in the page because the shell already provides them.

- **Filters:** from `md`, a «Filtros» card with the search field and the Empresa, Estado, Año, Mes, Semana, and Fuente selects. The grid has 4 columns when its container is at least 48 rem wide and 2 below that. Below `md`, a 48 px search field plus a horizontally scrollable row of 44 px chips whose options carry a prefix («Año 2026», «Mes: enero»), and a «N registros» summary line. A chip with a value other than «Todos» uses the accent style.
- **Selects:** the shadcn `Select` (`frontend/src/components/ui/select.tsx`). The empty option uses the internal value `"all"` (`ALL_FILTER_VALUE`), which `selectValueToFilter` turns into no filter; `"all"` is never sent to the backend.
- **Clearing:** «Limpiar filtros» (card, empty state) and «Limpiar» (mobile) reset the search text, every filter, and the page. They only appear when `hasActiveRecordFilters` is true.
- **Table or cards:** a container query (`@container`, 60 rem) chooses the presentation, not the window width, because the sidebar changes the usable space. At 60 rem or more the list is a semantic table with `Empresa · Semana · Fin de semana · Fuente · Retorno · Estado · Acción` and no horizontal scroll; below that it is a list of cards. Both are rendered and CSS hides one with `display: none`, so the hidden one is outside the accessibility tree and the Tab order.
- **Row click:** the whole row or card is clickable. The company name is the `Link` to `/records/{id}`, and a pseudo-element covers the row (`relative` on the `<tr>`/`<li>`). The link carries an `aria-label` from `getRecordRowLabel`, and its focus ring surrounds the whole row.
- **Row content:** the subtitle shows the first movement's affiliation and bank (`Afil. 8889067 · LUUM`) plus «+N movimientos», or a waiting text for `PENDING`, `PROCESSING`, and `ERROR` records without movements. Records without company show «Sin empresa asignada»; missing week, end date, and return render as «—». An amount-less row shows the amount muted. Dates and amounts use `formatDate` and `formatMoney`.
- **Role difference:** the `EDITOR` sees «Revisar» on `NEEDS_REVIEW` rows and «Ver error» on `ERROR` rows; the `VIEWER` sees only the chevron. «Nuevo registro» is the topbar button on desktop and the shell's floating button on mobile, for the `EDITOR` only. The UI is a convenience; the backend still enforces permissions.
- **States:** loading shows five skeleton rows or cards and an `sr-only` «Cargando registros…», never «0 registros». An error shows a `role="alert"` card with «Reintentar». With no records and no filters it shows «Todavía no hay registros.»; with filters and no results it shows «No hay registros con estos filtros» and a «Limpiar filtros» button.
- **Footer:** the table card ends with a footer showing the total (`meta.total`) and «Página X de Y» with «Anterior»/«Siguiente»; on mobile the same pagination sits under the cards without repeating the count. No return total is shown, since the list is paginated and official totals are not computed in the browser.
- **Code:** presentation lives in `frontend/src/features/records/components/list/` (`records-screen`, `records-filter-bar`, `records-table`, `records-card-list`, `records-skeleton`, `records-pagination`). Pure helpers are in `frontend/src/features/records/utils/list.ts`, covered by `frontend/tests/record-list-utils.test.ts`.

## Detail layout (SPEC 20)

`/records/{id}` renders inside the shared app shell with the content of `RecordDetailEditor{,Mobile}.dc.html`. Its components live in `frontend/src/features/records/components/detail/` (`record-detail-screen`, `record-detail-header`, `record-detail-banner`, `record-detail-hero`, `record-period-card`, `record-movements-card`, `record-image-card`, `record-delivery-card`, `record-history-panel`, `record-detail-skeleton`). Pure helpers are in `frontend/src/features/records/utils/detail.ts` (history labels in `utils/history.ts`), covered by `frontend/tests/record-detail-utils.test.ts`.

- **Header:** a «Registros» link, the only `<h1>` (the company name or «Registro sin empresa»), the status badge, the source badge, and the period line. Actions depend on the role and the status: «Reintentar procesamiento», «Eliminar registro», «Confirmar registro», and «Editar registro» or «Reabrir para corregir». «Eliminar registro» and «Confirmar registro» both use `RecordActionDialog`; the delete variant is destructive and has no reason field. The `VIEWER` sees no action.
- **Banner and hero:** the banner follows `getRecordBanner`, and a `CONFIRMED` record shows none. The hero shows «Retorno oficial», Ingreso, and Comisión from the backend totals. The client never adds amounts.
- **Cards:** «Empresa y periodo» (read-only, with the report month), «Movimientos» (#, Afiliación, Banco, and Ingreso as a table at 45 rem or more, cards below, followed by the «Totales del registro» strip with Ingreso total, Comisión %, Comisión, and Retorno from the API), «Imagen recibida» (authorized image, file name, type, and size), and «Entrega» (summary, with «Visualizar» to `/records/{id}/delivery?mode=view` when a delivery exists and the main action to `/records/{id}/delivery`; see SPEC 30).
- **Delivery card:** only `CONFIRMED` records call `useDelivery`, so a blocked record makes no delivery request. The cash total uses `denominationsTotalCents` and `centsToAmount`, the same helpers as the delivery screen.
- **History (SPEC 31):** a timeline with one entry per event. The header shows the action label (`historyActionLabel`), `usuario · fecha`, and `Motivo: …` once when the reason is not empty; below it, the list `Campo: anterior → nuevo`. Past five changes (`HISTORY_VISIBLE_CHANGES`), the first five are shown with a «Ver N más» button (`aria-expanded`, `aria-controls` on the list) that toggles to «Ver menos». The whole panel starts collapsed: a «Ver historial» / «Ocultar historial» button (`aria-expanded`, `aria-controls`) opens it, and the history request is sent only when it opens (SPEC 36). Each event starts collapsed on every load; the open state is not remembered. An event without changes (`document_generated`, or a save without differences) shows only the header and reason. The dot comes from `getHistoryDotClass(action, newStatus)`. `PAGE_SIZE = 20`, paginated by event. The user's email is not shown.
- **Two columns:** the content is in an `@container`. At 60 rem or more the main column holds the hero, period, movements, and history, and the side column holds the image and delivery cards. Below that there is one column. The DOM order is the single-column visual order, so Tab follows what is shown; the two-column layout uses explicit grid placement, not `order-*`.
- **Removed:** the AI attempts list, «Creado por», «Reemplazar imagen», and «Generar recibo (Word)». These are listed as out of scope in SPEC 20 and SPEC 21. «Procesamiento automático» and the field chips are back for `IMAGE` records (SPEC 21, below).

## Detail editing and review (SPEC 21)

- **Side column order (SPEC 30):** image, delivery, then «Procesamiento automático» (only `IMAGE` records). A manual record without an image shows no image card.
- **Processing card:** shows status, provider, model, start, end, and the safe `issues` (code and message). There is no attempts list and no «Creado por». It is a disclosure (SPEC 30): collapsed on every page load, not stored in the browser; its header shows the title and the status label, or «Sin procesamiento».
- **Review of `IMAGE` `NEEDS_REVIEW`:** the main column shows `RecordEditor` read-only: the review banner, the hero with server totals, «Empresa, periodo y comisión» (including «Comisión %»), and each movement («Afiliación», «Banco», «Ingreso») with field chips (`getFieldChip`). Chips are derived from `ai_processing.issues` by field path (`details.{order - 1}.field`, `record.*`).
- **Editing:** «Editar registro» (`NEEDS_REVIEW`) and «Reabrir para corregir» (`CONFIRMED`) render `ManualRecordForm` in the main column. The side column stays visible. «Cancelar» in the form discards the edit.
- **Save bar (SPEC 36):** shows «N cambio(s) sin guardar» only when there are changes (`getDirtyCount`). It holds only «Descartar» and «Guardar corrección», which is disabled without changes. It follows the screen like the delivery action bar: fixed above `AppBottomNav` on mobile and sticky from `md`. The optional edit reason is a single-line textarea at the end of the form (`manual-record-reason`), shown only when editing.
- **Confirmation lock:** «Confirmar registro» is disabled with the text «Guarda o descarta los cambios antes de confirmar.» while there are unsaved changes.
- **Conflicts:** a `409` on save shows the backend message and reloads the record.
- **Reopening:** after the first saved change of a `CONFIRMED` record, the page shows «Este registro se reabrió para corregirlo.» while the record is `NEEDS_REVIEW`.
- **Deletion:** «Eliminar registro» opens `RecordActionDialog` with the title «Eliminar registro», the description «Se borran el registro, su imagen, sus procesamientos, su entrega y su historial. No se puede deshacer.», and a destructive confirm button. It shows for `NEEDS_REVIEW`, `ERROR`, and `CONFIRMED` only, and the server decides. After success the app navigates to `/records` with `replace`, so «Atrás» does not return to the deleted record.

## Record capture screen (SPEC 21)

`/records/new` is `EDITOR`-only; `VIEWER` is redirected to `/records` by the server page. The screen has a single `<h1>` «Nuevo registro» for both origins.

- **Manual capture:** two cards, «Empresa, periodo y comisión» (with the single «Comisión %» field) and «Movimientos» (each with «Afiliación», «Banco», «Ingreso»), and the server-validation column «Qué valida el servidor» at 60 rem or more. There is no commission type and no per-movement commission (SPEC 27). When editing, «Comisión (servidor)» and «Retorno (servidor)» show the last values from the API. «Quitar movimiento» is disabled with one movement. After `201`, the form is replaced by the summary «Registro confirmado» with the server amounts and the actions «Ver registro», «Preparar entrega», and «Crear otro registro».
- **Image capture:** two columns at 60 rem or more. Left: the upload panel (empty, selected, uploading, error) with real upload progress and «Cancelar subida». Right: the extracted data once the record is `NEEDS_REVIEW`. After `202` the left column shows the reading state: queued, reading with elapsed time, error («Reintentar lectura» and «Eliminar registro»). When the record reaches `NEEDS_REVIEW`, the screen calls `router.replace` to `/records/{id}` (SPEC 30), where «Confirmar registro» lives in the header. The status panel has no confirm action and no «Subir otra imagen».
- **Status polling:** `useRecord` polls while the record is `PENDING` or `PROCESSING`.
- **Not in SPEC 21:** the «Documento vs Sistema» strip, the origin `radiogroup`, and «Guardar corrección» on the capture screen.

## Capture and Review Flows

- **Origin selection:** `/records/new` lets the Editor choose manual capture or image upload. `VIEWER` cannot access mutation flows.
- **Manual capture:** require company, business year/week, valid date range (start <= end), one «Comisión %» for the whole record (0–100, up to two decimals), and one or more ordered movements. Week numbers are not ISO validated and dates need not be Monday/Sunday. Each movement requires «Afiliación», «Banco», and «Ingreso». The percentage is a Record-level field; affiliation and bank are movement-level fields. There is no fixed commission (SPEC 27). Do not submit source, status, order, commission, return, or totals. When editing, the record section shows «Comisión (servidor)» and «Retorno (servidor)» from the last API response.
- **Manual save:** Laravel validates and confirms a valid manual record in the create request. It returns the percentage, the calculated commission and return, and the income total. After success, `/records/new` shows the summary with «Comisión %» and those totals; «Crear otro registro» clears the form for the next capture (SPEC 21).
- **Image upload:** accept JPEG, PNG, or WebP up to 10 MiB, send `multipart/form-data` to `POST /api/records/from-image`, and rely on Laravel for content validation. A successful `202` no longer redirects: `/records/new` keeps the reading state and the review side by side (SPEC 21). Show a safe failure state for `422`, `403`, `401`, or network errors.
- **Processing progress:** while the Record is `PENDING` or `PROCESSING`, poll the backend detail at a bounded interval and show the current state. Stop polling when the Record reaches a final state (`NEEDS_REVIEW`, `ERROR`, or `CONFIRMED`).
- **Review:** for `NEEDS_REVIEW`, show the authorized image, status, safe AI issues, and the persisted business data. If AI could not resolve a company, show the extracted company name as a hint and let the Editor choose an existing company. Do not show numeric confidence values in this phase.
- **Correction:** allow `EDITOR` to replace the full aggregate for `MANUAL` or `IMAGE` records in `NEEDS_REVIEW`, with an optional reason. The form is prefilled from backend data. The response remains `NEEDS_REVIEW`; never change source/status from the client. Correction must not re-run AI or alter the image/AI evidence. After success, refresh the record and invalidate its history query.
- **Confirmation:** allow `EDITOR` to confirm `NEEDS_REVIEW` after backend validation. Show a confirmation dialog that makes the human decision explicit. AI issues are review signals and do not block confirmation once the aggregate is valid. Display the backend state after success and invalidate the record history query.
- **Deletion (SPEC 37):** `EDITOR` may delete `NEEDS_REVIEW`, `ERROR`, or `CONFIRMED` records. The mutation calls `DELETE /api/records/{id}`. On success `onRecordDeleted` removes the cached detail and history of that record, invalidates the record lists (the dashboard summary is nested under them) and the reports, and the screen navigates to `/records`. The screens that delete (`record-detail-screen`, `image-reading-status`) call `useRecord(id, { enabled: !deleteRecord.isSuccess })`, and the detail screen renders its skeleton once the delete succeeds, so neither the detail nor the history panel fetches the deleted record again (SPEC 38). `frontend/tests/record-deletion-cache.test.ts` covers it with a real `QueryClient`.
- **Failed processing:** for `ERROR`, show a safe diagnostic summary and offer the existing retry action and deletion. Retry uses `POST /api/records/{record}/ai-processing/retry` and performs one provider call per request.
- **Confirmed-record editing/reopening:** show `Reabrir para corregir` to `EDITOR` for `CONFIRMED` records (SPEC 21). Reuse the current edit form with the optional reason field and explain that saving reopens the record to `NEEDS_REVIEW`. After a successful save, show the reopened state and offer `Confirmar registro`; a `422 RECORD_UPDATE_NO_CHANGES` keeps `CONFIRMED` and shows the backend message. Do not expose the action to `VIEWER` or for other states.
- **Change history:** `/records/{id}` shows a `Historial de cambios` panel for `EDITOR` and `VIEWER`, collapsed by default (SPEC 36), with loading, error, empty, and pagination states. Each event shows its action label, date, user, and reason once, then its changes with field, previous value, and new value. Action labels: `record_created` «Registro creado», `record_reviewed` «Revisión antes de confirmar», `record_corrected` «Registro corregido», `record_reopened` «Registro reabierto», `record_confirmed` «Registro confirmado», `delivery_created` «Entrega preparada», `delivery_updated` «Entrega actualizada», and `document_generated` «Documento Word generado»; an unknown action is shown as is. The frontend never decides between `record_reviewed` and `record_corrected`. Translate fields to readable labels; render `details[N].campo` as `Movimiento N · Campo` (for example `Movimiento 1 · Banco`) and `commission_percentage` as «Porcentaje de comisión» with a `%` value. The delivery split inputs (SPEC 28) show as «Efectivo solicitado» with a money value (`requested_cash_amount`) and «Comisión por efectivo» with a `%` value (`cash_commission_percentage`) (SPEC 38). Use Spanish labels for states. Format amounts, percentages, and dates for display while keeping backend values authoritative.
- **Delivery preparation:** for `CONFIRMED` records, show `Preparación de entrega` to both roles. `EDITOR` opens `/records/{id}/delivery` to create or update the single Delivery; `VIEWER` sees the same route read-only. The screen shows the official return, denominations, gross cash, document amount choices, stale warning, and reconciliation feedback. Word generation uses transient amount/change choices.
- **Role and state:** `EDITOR` may create, upload, review, correct, reopen, confirm, delete, and retry where the state allows, and may read history. `VIEWER` may list, view, and read history only. Do not show mutation actions for `VIEWER` or for states that do not allow the operation; the backend remains authoritative.

Do not calculate official commission, return, totals, or state transitions as client authority. The UI may display backend-provided calculated results, validation explanations, and safe AI diagnostics.

## API Contract

The implemented phase 8.6, SPEC 09, and SPEC 10 contracts are documented in [`../../backend/api-contract.md`](../../backend/api-contract.md): `GET /api/records`, `POST /api/records`, `GET /api/records/{id}`, full-replacement `PUT /api/records/{id}`, `POST /api/records/{id}/confirm`, `DELETE /api/records/{id}`, `GET /api/records/{id}/history`, `POST /api/records/from-image`, `POST /api/records/{record}/ai-processing/retry`, and authorized `GET /api/records/{record}/image`. All browser requests use same-origin services through the Next.js BFF. Standard validation errors are `422`; unauthorized, forbidden, missing-resource, and disallowed transition responses retain `401`, `403`, `404`, and `409` respectively.

The list query uses `search`, `company_id`, `year`, `month`, `week`, `status`, `source`, `page`, and `per_page`. Search spans company name, affiliation, and bank across any movement. A week filter is scoped by business `year`, not ISO; month filters by `week_end_date`. The create payload requires company, business period identifiers and valid date range, the root `commission_percentage`, and non-empty ordered `details`. Each detail includes `affiliation`, `bank`, and `income`. Affiliation and bank are not accepted at the Record root, and legacy `branch` or per-movement commission fields return `422`. Laravel calculates the Record's `commission` and `return_amount` once over the total income and returns them as `commission_total` and `return_total`. Replacement submits the full aggregate plus required `reason` and accepts `MANUAL` or `IMAGE` records in `NEEDS_REVIEW` or `CONFIRMED`; a changed `CONFIRMED` replacement returns `NEEDS_REVIEW`, while a no-change replacement returns `422 RECORD_UPDATE_NO_CHANGES`. Confirmation accepts no client state or reason. Deletion takes no body and accepts `NEEDS_REVIEW`, `ERROR`, or `CONFIRMED`. IMAGE records may expose nullable company, period, and provisional detail fields; this does not relax MANUAL capture or confirmation validation.

History uses `GET /api/records/{id}/history?page=&per_page=` with `per_page` defaulting to 50 and capped at 100, ordered newest first. Since SPEC 31 each item is an event and `per_page` counts events. Each event exposes `id`, `action`, `reason`, `created_at`, `delivery_id`, `user`, and `changes` (`field_name`, `previous_value`, `new_value`). The panel must preserve backend values and never infer changes client-side.

Delivery preparation uses `GET` and `PUT /api/records/{record}/delivery`. `GET` returns `{ "data": null }` or the delivery with `prepared_return_amount`, `current_return_amount`, `is_stale`, and ordered denominations; both roles may read. `PUT` requires `delivery_date`, `delivered_by_name`, optional `received_by_name`, and `denominations`, and is `EDITOR`-only for `CONFIRMED` records. The backend derives `prepared_return_amount`, ignores zero quantities, requires official denominations, accepts gross cash up to `$1.00` below the official return or any excess, and returns `409 DELIVERY_PREPARATION_BLOCKED` for `INVALID_RECORD_STATE` or a larger cash shortfall. Delivery events appear in the record history.

Word generation uses `POST /api/deliveries/{delivery}/document` with the transient `document_return_amount` and `customer_will_give_change` fields. The document amount must be one of the three choices derived from the official return (`.00`, `.50`, or next whole peso `.00`). The Word endpoint compares gross cash with the selected amount: differences within `±$1.00` need no change, shortfalls greater than `$1.00` return `CASH_MISMATCH`, and excesses greater than `$1.00` require the change declaration or return `CHANGE_REQUIRED`. Laravel calculates change and does not persist the adjustment or declaration.

Mutation errors are handled from the backend response: `RECORD_UPDATE_BLOCKED`, `RECORD_CONFIRMATION_BLOCKED`, and `RECORD_DELETION_BLOCKED` (a `PENDING` or `PROCESSING` record) for invalid states or failed business validation; `RECORD_UPDATE_NO_CHANGES` for a no-change `CONFIRMED` edit; `IMAGE_REPLACEMENT_BLOCKED` for an image with AI attempts; and the existing AI retry errors. On `409`, refresh the Record so the UI reflects the current backend state. On `422`, preserve and display `code` and `details` when present.

## Acceptance Criteria

- List search and filters are reflected in requests and results, with distinct loading, empty, filtered-empty, and error states.
- Manual creation does not trigger AI processing, returns `CONFIRMED`, and clears the form after success while remaining on `/records/new`.
- Manual forms collect all required general fields and ordered movements, and map Laravel validation errors to relevant fields.
- Commission, return, totals, and state displayed by the UI come from the backend resource; they are not client-authoritative calculations.
- Only an Editor can create, upload, review, correct, confirm, delete, or retry; a Viewer can consult records only.
- Replacement accepts an optional reason and replaces the full aggregate for `MANUAL` or `IMAGE` records in `NEEDS_REVIEW` or `CONFIRMED`.
- Image upload sends the expected file types and size limits through the BFF, shows a `202`, redirects to the Record, and handles validation/authorization errors safely.
- Processing states poll at a bounded interval and stop on final states.
- The review screen shows the authorized image, current status, safe AI issues, and backend data; no private paths or raw AI response are exposed.
- Correction preserves source/status and never re-runs AI or replaces the image/AI evidence.
- Editing a `CONFIRMED` record is available to `EDITOR` only, reopens it to `NEEDS_REVIEW`, and offers confirmation afterward; `VIEWER` never sees the action.
- A `422 RECORD_UPDATE_NO_CHANGES` keeps the record `CONFIRMED` and displays the backend message without reopening it.
- The `Historial de cambios` panel is available to `EDITOR` and `VIEWER`, shows loading/error/empty/pagination states, and displays one entry per event with action, date, user, and reason, then each translated field with previous and new value; more than five changes collapse behind «Ver N más».
- The history panel refreshes after correction, reopening, confirmation, or delivery preparation.
- A `CONFIRMED` record shows the delivery preparation link to `EDITOR` and `VIEWER`; the route remains directly accessible for read-only states and explains when preparation requires confirmation.
- The delivery screen displays the official return, gross cash, the three document amount choices, stale warning, and backend cash-reconciliation details.
- Word generation sends the selected document amount and customer-change declaration only with the document request; neither value is persisted.
- Word generation is blocked until unsaved cash denomination changes are saved.
- Delivery preparation is editable by `EDITOR` and read-only for `VIEWER`; the UI never sends `prepared_return_amount`.
- Delivery history entries use readable labels, including `denominations[1000.00]`-style entries, and appear in the existing history panel.
- Confirmation is available only for `NEEDS_REVIEW`; it revalidates on the backend and shows the resulting state. Unresolved AI issues do not block a complete, valid aggregate.
- Deletion needs no reason, is available for `NEEDS_REVIEW`, `ERROR`, and `CONFIRMED`, and removes the record. A `PENDING` or `PROCESSING` record offers no delete action.
- `ERROR` records offer the existing retry action and deletion, with safe diagnostics.
- A `409` from a concurrent state change refreshes the Record and shows the backend message.
- The form never shows a record as confirmed or deleted before Laravel responds successfully.
- Invalid financial data, forbidden actions, and invalid transitions are handled using backend responses.
- The flow supports keyboard navigation and accessible validation/status messaging.

## Phase 8.6 Verification

- Backend feature suite, Vitest, lint, TypeScript, production build, and changed-file Pint checks pass.
- Browser acceptance with `EDITOR` and `VIEWER` is documented in [`../testing.md`](../testing.md).
- Checkpoint evidence is recorded in [`../verification-log.md`](../verification-log.md).

## Phase 8.10 Verification

Verified on 2026-10-22:

- Backend feature suite (133 tests, 778 assertions), Vitest, lint, TypeScript, production build, and changed-file Pint checks pass.
- Browser acceptance with `EDITOR` and `VIEWER` covers upload, processing, review, correction, confirmation, deletion, retry, and stale-state `409` handling as documented in [`../testing.md`](../testing.md).
- The live AI provider was Ollama `qwen2.5vl:3b`; its documented structural limitation produced an `ERROR` proposal, so the review/confirmation path used a controlled IMAGE Record in `NEEDS_REVIEW`. The same checkpoint covered the real upload, retry, and cancellation flow (before SPEC 37 replaced cancellation with deletion).
- Checkpoint evidence is recorded in [`../verification-log.md`](../verification-log.md).

## Phase 8.11 Verification

Verified on 2026-10-26:

- History contract tests cover pagination, ordering, role access, and response shape.
- `CONFIRMED` editing tests cover the reopen flow, the no-change `422`, and role visibility.
- The browser checkpoint demonstrates manual and image creation, correction with diff, confirmation, reopening with preserved source/Image/AI evidence, reconfirmation, cancellation, history display and pagination, loading/error/empty states, and `VIEWER` read access. The evidence is recorded in [`../testing.md`](../testing.md).
- Backend suite (149 tests, 922 assertions), Pint, Vitest (36 tests), ESLint, TypeScript, and production build pass.
- Checkpoint evidence is recorded in [`../verification-log.md`](../verification-log.md).

## Related Documents

- `../conventions.md`
- `../conventions.md`
- `../conventions.md`
- `../ui-and-accessibility.md`
- `../testing.md`
- [`../../business-rules.md`](../../business-rules.md)
- [`../../data-model.md`](../../data-model.md)
- [`deliveries.md`](deliveries.md)
- [`../../../specs/11-delivery-preparation.md`](../../../specs/11-delivery-preparation.md)
- [`../../business-rules.md`](../../business-rules.md)
- [`../../ui-ux.md`](../../ui-ux.md) (Records and Review)
- [`../../backend/api-contract.md`](../../backend/api-contract.md)
- [`../../backend/validation-authorization.md`](../../backend/validation-authorization.md)
- [`../../roadmap.md`](../../roadmap.md) (SPEC 04–10, 19–21)
