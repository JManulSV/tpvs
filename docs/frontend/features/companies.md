# Companies Feature

## SPECs

SPEC 03 (catalog), SPEC 23 (redesign, templates `Companies`, `CompaniesNew`, `CompaniesMobile`), SPEC 35 (rename and delete), SPEC 41 (people who receive deliveries). Status: [`../../roadmap.md`](../../roadmap.md).

## Goal and Scope

Provide a simple catalog for consulting companies, creating entries, correcting names and deleting companies. Only `EDITOR` can create, rename or delete; `VIEWER` only consults. Laravel does not create companies automatically from AI extraction.

## Routes and Screens

Target route: `/companies`.

- List and search companies.
- Show the count of associated `CONFIRMED` records returned by the API, labelled «Confirmados».
- Provide creation to `EDITOR` only.
- Provide consultation to `VIEWER`.
- Table from a 40 rem container, cards below it. The whole row links to `/records?company_id={id}`.
- Add a link to Companies in the authenticated application shell.

Feature files (`frontend/src/features/companies/`):

- `components/companies-screen.tsx`: state, role split, and container selection. Receives `role`, not `canCreate`.
- `components/companies-header.tsx`, `companies-table.tsx`, `companies-card-list.tsx`, `company-created-notice.tsx`, `company-mark.tsx`, `companies-skeleton.tsx`, `companies-empty-state.tsx`, `companies-pagination.tsx`.
- `components/create-company-form.tsx`: the name form without its container, in `create` or `edit` mode. `components/create-company-container.tsx` holds the shared `CompanyFormContainer` (a `Dialog` or `Sheet`, depending on `useIsMobile()`, that blocks dismissal while the request is pending) and `CreateCompanyContainer`. `components/edit-company-container.tsx` is `EditCompanyContainer`, the same shell in edit mode.
- `components/company-actions-menu.tsx`: the per-row and per-card menu («Editar», «Eliminar»), rendered only for `EDITOR`. Its trigger sits above the row link, so opening it never navigates.
- `components/delete-company-dialog.tsx`: the deletion dialog (impact summary, typed confirmation, pending and error states).
- `utils.ts`: pure text and link helpers, the deletion summary and the confirmation match, with tests in `frontend/tests/companies.test.ts` and `frontend/tests/company-ui.test.ts`.
- `hooks/use-companies.ts`: `useCompanies` keeps the previous data while a new page or search loads (`keepPreviousData`). `useUpdateCompany`, `useDeleteCompany` and `useCompanyDeletionImpact` cover SPEC 35.

Removed: `components/create-company-dialog.tsx`, the hand-made modal with its own focus trap.

## API and Data

The API contract is:

```text
GET  /api/companies?search={text}&page={page}&per_page={page_size}
GET  /api/companies/{id}
POST /api/companies { "name": "Acme" }
```

All endpoints require authentication. Both roles can read; only `EDITOR` can create. The list supports case-insensitive substring search, trimmed to a maximum of 255 characters, and Laravel pagination ordered by company name ascending. `page` defaults to `1`; `per_page` defaults to `15` and accepts values from `1` to `100`; invalid parameters return `422`. List items have `id`, `name`, and `records_count`, where the count includes only `CONFIRMED` records. The paginated response uses Laravel's `data`, `links`, and `meta` shape.

The detail response is `{ "data": { "id": 1, "name": "Acme", "created_at": "..." } }`, without a count; an unknown ID returns `404`. Creation accepts a required name of at most 255 characters and returns `201` with the same shape.

`created_at` is an ISO 8601 instant in UTC. It is present on list, detail and create responses (SPEC 23). The frontend shows it as `dd/mm/aa` in the browser's time zone with `formatShortDate`, not `formatDate`, because `formatDate` expects a `Y-m-d` calendar date. Laravel trims surrounding whitespace. Names duplicated after trimming and case-insensitive comparison return `422`; PostgreSQL enforces the same uniqueness rule. The BFF's existing same-origin proxy forwards these calls without a Companies-specific route handler.

Rename and delete are SPEC 35. A company detail screen (`/companies/[id]`) is still out of scope and is tracked in `docs/BACKLOG.md`.

## Edit and Delete (SPEC 35)

- The row menu is shown only to `EDITOR`. `VIEWER` sees no menu and no action.
- «Editar» opens the same name form as creation, preloaded with the current name, titled «Editar empresa». A duplicate name shows the backend message on the field. On success the dialog closes, the list refreshes and «Empresa actualizada» appears.
- «Eliminar» opens a dialog. It loads `deletion-impact` each time it opens, with a loading state and a retry on error. It summarises what will be removed («Se eliminarán: N registros (…), N entregas, N imágenes, N eventos de historial») and warns that the action cannot be undone.
- The «Eliminar empresa» button stays disabled until the impact has loaded and the typed text equals the company name (surrounding spaces ignored, as the backend does). Closing is blocked while the request is pending.
- On success the dialog closes, the list refreshes and «Empresa eliminada» appears. If the deleted company was the only one on the current page, the list goes back one page. Records, dashboard and reports are invalidated so no view shows the deleted company.
- The footer note «Los nombres se pueden corregir desde el menú de cada empresa» is shown to `EDITOR` only.

## Company receivers (SPEC 41)

- The row menu of each company, shown only to `EDITOR`, has «Personas que reciben». It opens a dialog with the company's receivers: a Dialog from `md` up and a bottom Sheet below it, as in the other company dialogs.
- The dialog has three states: loading («Cargando personas…»), an error with «Reintentar», and the empty message «Esta empresa aún no tiene personas que reciben».
- Adding happens at the top with the name field. Each row shows the name, a «Predeterminada» badge when it is the default, and the actions «Editar» (inline), «Marcar como predeterminada» (or «Quitar predeterminada» on the current default), and «Eliminar».
- «Eliminar» asks for confirmation and says that saved deliveries keep the name. A duplicate name shows the backend message on the field.
- Closing is blocked while a request is pending. The screen resets the dialog with `useResetOnHide`.
- The delete company dialog lists the receivers count in its summary (`receivers_count`).

## Interaction and Visual Scope

- Debounce search input and return to page 1 when the search term changes.
- After successful creation, close and reset the dialog, clear search and pagination, refresh the list, and show success feedback.
- Keep the dialog open on validation failure and associate the backend name error with the input.
- Translate the backend duplicate-name message in the frontend (`getCompanyNameErrorMessage`). The backend text is pinned by `CompaniesApiTest`, so a change to it breaks a test on purpose.
- Keep the previous list visible while a page or search loads. Show the skeleton instead of an empty state when the only data is a stale empty placeholder.
- Pagination: 15 per page, with «Página X de Y» only when there is more than one page.
- Distinguish loading, empty catalog, no search results, request error, and mutation-pending states.
- Form and dialog state restart on every opening: the dialog body mounts only while open.
- The interface is in Spanish and follows the SPEC 23 templates.

## Acceptance Criteria

- Users can search/list companies according to the implemented API.
- An authorized `EDITOR` can create a company and receives backend validation feedback.
- A `VIEWER` can consult but cannot create; Laravel independently enforces this.
- Only `EDITOR` sees the «Editar» and «Eliminar» actions; `VIEWER` sees neither.
- Deleting requires the exact company name before the button enables.
- Search resets pagination and list results reflect the approved paginated API contract.
- The record count shows only associated `CONFIRMED` records as supplied by Laravel.
- Empty, no-search-results, pending, mutation-pending, and error states are distinguishable.

## Related Documents

- `../conventions.md`
- `../conventions.md`
- `../ui-and-accessibility.md`
- [`../../data-model.md`](../../data-model.md) (Company)
- [`../../ui-ux.md`](../../ui-ux.md) (Companies)
- [`../../backend/api-contract.md`](../../backend/api-contract.md)
- [`../../backend/validation-authorization.md`](../../backend/validation-authorization.md)
- [`../../roadmap.md`](../../roadmap.md) (SPEC 03, 23, 35)
