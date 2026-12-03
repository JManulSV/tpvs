# Reports Feature

## SPECs

SPEC 13 (reports and Excel), SPEC 24 (redesign), SPEC 27 (global commission), SPEC 33 (Excel by company blocks). Status: [`../../roadmap.md`](../../roadmap.md).

## Goal and Scope

Let `EDITOR` and `VIEWER` review official confirmed-record summaries and request an Excel export. The report month rule, period filters, and workbook contents are defined in [`../../business-rules.md`](../../business-rules.md), [`../../document-generation.md`](../../document-generation.md), and [`../../ui-ux.md`](../../ui-ux.md).

Out of scope: stored or asynchronous Excel files, CSV or PDF export, charts, period comparisons, and non-confirmed records.

## Route and Screen

Route: `/reports`, inside the authenticated `(app)` area, with a `Reportes` link in the main navigation visible to both roles.

Filters (labels `Año`, `Mes`, `Semana`, `Empresa`):

- `Año`: required, defaults to the current year, no `Todos` option;
- `Mes`: all or January through December;
- `Semana`: all or 1 through 53;
- `Empresa`: all or any company from the catalog.

`Limpiar filtros` appears when month, week, or company is set. It returns to the current year with the other filters cleared. A note below the filters explains that the month follows the week's end date and that only confirmed records are included.

Filters and the page number live in the URL so a report can be reloaded and shared.

The screen shows:

- the header `Reportes` with the subtitle `Totales oficiales de los registros confirmados`;
- the resulting period and the `Generar Excel` action in the action bar;
- three total cards with icon and label: `Ingreso`, `Comisión`, and `Retorno`; `Retorno` uses the hero style (`--hero` / `--on-hero`);
- the `Por empresa` table (Empresa, Registros, Ingreso, Comisión, Retorno) with a `Total` footer row taken from `totals`, not summed in the browser;
- on narrow viewports (below `md`), the `Por empresa` and `Registros incluidos` tables are replaced by cards with the same data; the company breakdown ends with a `Total` card;
- the paginated `Registros incluidos` list (15 per page) with Empresa, Semana, Fin de semana, and Retorno. Each row links to `/records/{id}` through the company name, which covers the whole row, and a chevron marks the row. The list has no status column because every row is confirmed.

After a download, the screen shows `Se generó y descargó {archivo}` with the file name returned by the server.

## Business and API Contract

- Only `CONFIRMED` records are included in official reports.
- `year` is required. Month filtering uses the month containing `Record.week_end_date` when a week spans months.
- Week and year must be treated as a combined period.
- Do not calculate official report totals in the browser; show the values returned by Laravel.
- Since SPEC 27, `commission_total` and `return_total` add up each Record's stored `commission` and `return_amount`, calculated once per Record over its total income, and a Record with several movements is counted once. The screen and its response keys did not change.
- `Generar Excel` downloads the `resumen` format (SPEC 33): one sheet, `Reporte`, with a block per company and a `TOTAL GLOBAL` that matches the `Retorno` card. The screen does not send `format` and has no format selector.
- The four-sheet workbook of SPEC 13 (`Resumen`, `Registros`, `Detalles`, `Efectivo`) is only available through the API with `format=detallado`. Its `Registros` sheet includes `% Comisión`, and `Detalles` has `ID registro`, `Orden`, `Afiliación`, `Banco`, `Ingreso`; see [`../../document-generation.md`](../../document-generation.md).
- The reads use `GET /api/reports` with `year`, `month`, `week`, `company_id`, `page`, and `per_page` (default `15`, maximum `100`). Totals and the company breakdown always cover the full filtered set, not only the page.
- The export uses `GET /api/documents/excel` with the same filters. It ignores pagination and always exports the full filtered set.
- Excel is a binary on-demand output. The service requests it with `responseType: "blob"`, reads the file name from `Content-Disposition`, and triggers the browser download. The BFF already preserves `content-type`, `content-disposition`, and the binary body.
- Because the error body of a Blob request also arrives as a `Blob`, the service parses it as JSON before mapping the error.
- Both routes are read-only: no CSRF token and no history are involved.

## UI Behavior

- Loading, error with retry, and empty states are distinct. An empty result shows the card `No hay registros confirmados en este periodo` with the hint to try another week, month, or company and a `Limpiar filtros` button; totals are hidden. A failed request is shown as an error with `Reintentar`, and the totals are hidden too.
- Changing a filter resets the page to `1`.
- `Generar Excel` is available to both roles, shows a spinner and `Generando Excel…` while generating (no duplicate submission), and is disabled when the result is empty.
- A successful export downloads the file with the name chosen by the server. A failed export shows the API error as a message, never as a file.
- The `422` field messages for invalid filters are shown to the user.
- The layout works for narrow viewports (390 px, no horizontal page scroll; the wide tables scroll inside their cards) and keyboard navigation.

Code lives in `src/features/reports/` (`services`, `hooks`, `components`, `types.ts`), following `UI/hooks -> services -> BFF -> Laravel`.

## Acceptance Criteria

- Filters are represented consistently in the URL/request and results.
- The selected filters and resulting period are clear to the user.
- Totals and company breakdowns match backend data; empty results differ from failed requests.
- Both roles can read reports and export; unauthenticated users are redirected to sign in.
- Successful Excel responses download using server content headers; API errors are rendered as errors rather than files.
- The screen works for narrow viewports and keyboard navigation.

## Related Documents

- `../conventions.md`
- `../conventions.md`
- `../ui-and-accessibility.md`
- `../testing.md`
- [`../../business-rules.md`](../../business-rules.md) (report inclusion and period rules)
- [`../../document-generation.md`](../../document-generation.md)
- [`../../ui-ux.md`](../../ui-ux.md) (Reports and Excel)
- [`../../backend/api-contract.md`](../../backend/api-contract.md) (Reports and Excel Contract)
- [`../../roadmap.md`](../../roadmap.md) (SPEC 13, 24, 33)
- [`../../../specs/13-reports-excel-export.md`](../../../specs/13-reports-excel-export.md)
- [`../../../specs/33-report-excel-company-blocks.md`](../../../specs/33-report-excel-company-blocks.md)
