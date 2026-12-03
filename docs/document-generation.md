# Document Generation

## 1. Objective

Generate operational documents on demand from the database, not from spreadsheets and not from the AI output.

Document generation is a derived output. PostgreSQL remains the source of truth.

This document defines what each document contains and the business rules for generating it. How the backend handles the files (temporary storage, headers, private image access) is in [`backend/files-and-documents.md`](backend/files-and-documents.md).

## 2. Excel Report

The Excel file is generated on demand from the same query that feeds the reports screen. It is built with `phpoffice/phpspreadsheet`; the sheet and file names are in Spanish. It has two formats, chosen with the optional `format` parameter:

| `format` | Workbook | Defined by |
| --- | --- | --- |
| `resumen` (default) | One sheet, `Reporte`, with a block per company. | SPEC 33 |
| `detallado` | Four sheets: `Resumen`, `Registros`, `Detalles`, `Efectivo`. | SPEC 13 |

Any other `format` value returns `422`. The reports screen does not send `format`, so it downloads `resumen`.

Endpoint:

```text
GET /api/documents/excel?year=2026&month=9&week=38&company_id=7&format=resumen
```

Rules:
- Only include `Record` rows with status `CONFIRMED`.
- `year` is required. `month`, `week`, and `company_id` are optional and combine with `AND`.
- For month filtering, use the month containing `Record.week_end_date`. A week-53 record whose `week_end_date` falls in January of the next year is still reported under its business `year`, and under month `1`.
- When no company filter is provided, include all matching companies.
- The export always contains the full filtered set; `page` and `per_page` do not apply.
- `EDITOR` and `VIEWER` may export.
- PostgreSQL is the source of truth. Totals use decimal arithmetic and are converted to numbers only when a cell is written.
- The Excel is not stored.
- Exporting does not write history.
- No cell holds a formula; every value is the one stored or totaled by Laravel.

Order: companies by name; records by company name, `year`, `week`, `week_start_date`, and `id`; movements follow their record, then `RecordDetail.order`.

### Format `resumen` (SPEC 33)

Reference layout: [`design/templates/ReportWorkbook.xlsx`](design/templates/ReportWorkbook.xlsx). It differs from the template in three ways: the percentage is a `% COMISIÓN` column per row (not in the header), there is one row per record (two records of a company in the same week are two rows with the same label), and cells hold values instead of formulas.

One sheet, `Reporte`, in Calibri 11. Column A is `21.44` wide with wrapped text; columns B–E are `12.66`.

One block per company with records, in name order, with one empty row between blocks:

| Row | A | B | C | D | E |
| --- | --- | --- | --- | --- | --- |
| `n` | Company name | | | | |
| `n+1` | | `INGRESO` | `% COMISIÓN` | `COMISIÓN` | `RETORNO` |
| `n+2` | _(empty)_ | | | | |
| `n+3…` | Week label | `income_total` | `commission_percentage` | `commission` | `return_amount` |
| next | _(empty)_ | | | | |
| next | `TOTAL` | Σ income | _(empty)_ | Σ commission | Σ return |

- The week label comes from `SpanishDateFormatter::shortWeekRange()`: `02 AL 08 DE NOVIEMBRE` within a month, `26 DE OCTUBRE AL 01 DE NOVIEMBRE` across months, and `28 DE DICIEMBRE DE 2026 AL 03 DE ENERO DE 2027` across years. It is vertically centered, and the row height is set from the lines the label takes (`14.4` pt per line), because Excel does not grow wrapped rows when it opens a file.
- The company name is written as stored, bold, with a solid `9DC3E6` fill and a `medium` box. Headers are centered.
- Each block `TOTAL` comes from the company row of `GET /api/reports` (`companies`); B, D, and E are bold.
- A `medium` black outline surrounds `A{n}:E{TOTAL}`. There are no inner borders.
- After the last block, one empty row and `TOTAL GLOBAL` (bold) with the `totals` of `GET /api/reports` in B, D, and E. It has no borders.
- Amounts use the template's accounting format `_-"$"* #,##0.00_-;\-"$"* #,##0.00_-;_-"$"* "-"??_-;_-@_-` (zero shows as `$ -`). `% COMISIÓN` stores `commission_percentage / 100` with format `0.00%` (`8.00` shows `8.00%`).
- An empty result has only the `TOTAL GLOBAL` row, in row 1, with the three amounts at `0`.

### Format `detallado` (SPEC 13)

The four-sheet workbook. An empty result still returns the four sheets and headers; `Resumen` shows only the `TOTAL` row at `0.00`.

Amounts are numeric cells formatted `$#,##0.00`; dates are date cells formatted `dd/mm/yyyy`. Headers are in the first row of every sheet.

#### 1. `Resumen`

Grouped totals by company, with a final `TOTAL` row:

| Empresa | Ingreso | Comisión | Retorno |
| --- | ---: | ---: | ---: |

The `TOTAL` row equals the `totals` returned by `GET /api/reports` for the same filters.

#### 2. `Registros`

One row per included `Record`:

| ID registro | Empresa | Año | Semana | Inicio | Fin | Movimientos | Ingreso | % Comisión | Comisión | Retorno | Fecha de entrega |
| --- | --- | ---: | ---: | --- | --- | ---: | ---: | ---: | ---: | ---: | --- |

`% Comisión` is the Record's global percentage (number format `0.00`). `Comisión` and `Retorno` are `records.commission` and `records.return_amount`, calculated once over the Record's income (SPEC 27). `Fecha de entrega` comes from `Delivery.delivery_date` and is empty when no Delivery exists. There is no status column because every row is `CONFIRMED`. Affiliation and bank belong to movements and appear only in `Detalles`.

#### 3. `Detalles`

One row per movement of the included records:

| ID registro | Orden | Afiliación | Banco | Ingreso |
| --- | ---: | --- | --- | ---: |

Movements carry no commission or return since SPEC 27: those belong to the Record and appear in `Registros`.

#### 4. `Efectivo`

One row per `Delivery` of the included records; records without a Delivery do not appear:

| ID registro | Empresa | Semana | Fecha de entrega | Entrega | Recibe | Importe preparado | 1000 | 500 | 200 | 100 | 50 | 20 | 10 | 5 | 2 | 1 | 0.50 | Total efectivo | Desactualizada |
| --- | --- | ---: | --- | --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | --- |

Official MVP denominations: `1000`, `500`, `200`, `100`, `50`, `20`, `10`, `5`, `2`, `1`, and `0.50`.

- Each denomination column shows the quantity, and `0` when no row is persisted. Only rows with quantity greater than `0` are stored.
- `Total efectivo` is `Σ(denomination × quantity)`.
- `Desactualizada` is `Sí` when `prepared_return_amount` differs from the current Record return total, and `No` otherwise.

Backend validation when saving the Delivery preparation:

```text
Σ(denomination × quantity) >= Delivery.cash_amount - $1.00
```

`cash_amount` is the cash to deliver after the SPEC 28 split (requested cash minus its extra commission). With `cash_amount = 0.00` the breakdown must be empty. The Excel `Importe preparado` column still shows `prepared_return_amount`; reports do not reflect the transfer or the extra commission. Any excess is accepted at preparation time. The exact reconciliation and customer-change declaration are validated against the selected document amount during Word generation.

There is no AI extraction sheet.

### File Name

| Filters | File name |
| --- | --- |
| `year` | `Reporte_2026.xlsx` |
| `year` + `month` | `Reporte_2026_Mes_09.xlsx` |
| `year` + `week` (with or without `month`) | `Reporte_Semana_38_2026.xlsx` |
| Any of the above + `company_id` | `_Empresa_{id}` is added before `.xlsx` |

Both formats use the same file name. Company names are never used in the file name. The response carries `Content-Disposition: attachment` and `Cache-Control: private, no-store`.

## 3. Word Delivery Document

A Word document is generated from a `Delivery` and its associated `Record`.

Endpoint:

```text
POST /api/deliveries/{delivery}/document
```

Delivery information and names are read from the persisted `Delivery`. The request also supplies the ephemeral document amount and whether the customer will give change; neither value is stored.

```json
{
  "document_return_amount": "1298.50",
  "customer_will_give_change": true
}
```

`document_return_amount` must be one of the three options derived from the Delivery's `cash_amount` (SPEC 28); with `cash_amount = 0.00` it must be `0.00`. The options are: the same whole-peso amount ending in `.00`, the same whole-peso amount ending in `.50`, or the next whole-peso amount ending in `.00`. For a `cash_amount` of `$1,298.57`, the options are `$1,298.00`, `$1,298.50`, and `$1,299.00`.

### Delivery and Record Requirements

The associated `Record` must:
- exist;
- be `CONFIRMED`;
- have its details;
- have valid financial calculations;
- have an associated image.

The `Delivery` must:
- exist and be associated with the requested Record;
- have valid delivery data;
- have a cash breakdown that reconciles with the selected document amount under the rules below;
- have `prepared_return_amount` equal to the current Record return total.

Manual records without an image cannot generate Word until an image is attached. A Record may have at most one editable Delivery preparation in the MVP; preparing again updates it rather than creating a version.

Generation is restricted to `EDITOR`. Blocked generation returns `409 DOCUMENT_GENERATION_BLOCKED` with `details.reason`:

| Reason | Condition |
| --- | --- |
| `INVALID_RECORD_STATE` | The Record is not `CONFIRMED`. |
| `MISSING_IMAGE` | The Record has no associated Image. |
| `STALE_DELIVERY` | `prepared_return_amount` differs from the current Record return total. |
| `CASH_MISMATCH` | Gross cash is more than `$1.00` below the selected document amount. |
| `CHANGE_REQUIRED` | Gross cash exceeds the selected document amount by more than `$1.00`, but the request did not declare customer change. |
| `IMAGE_UNAVAILABLE` | The Image metadata exists but its private file cannot be read. |

Checks run in that order, inside a transaction that locks the Record and Delivery. Compare amounts in integer cents. Gross cash from `$1.00` below through `$1.00` above the selected document amount is accepted without a change line. If gross cash exceeds the selected document amount by more than `$1.00`, `customer_will_give_change=true` is required. Laravel calculates the change as gross cash minus the selected amount; the client never sends a change amount. A blocked or failed generation writes no History.

### Document Content

The document follows the layout of [`design/templates/DeliveryReceipt.pdf`](design/templates/DeliveryReceipt.pdf) (SPEC 32). It is built in code with PHPWord rather than from a `.docx` template. It fits on one Letter page.

The document includes, in this order:
- header: «RECIBO DE ENTREGA», «Uso de terminal bancaria», the delivery date, and `Guadalajara, Jalisco`, over a thick black line;
- the statement: delivering person's name, the amount received (the RETURN total: `transfer_amount` plus `cash_amount`, with its cents, SPEC 34) in digits and words, and the week;
- original received image, in a grey panel;
- «FORMA DE ENTREGA»: the split table `TIPO | SOLICITADO | COMISIÓN | RETORNO` with a `TOTAL` row;
- «DESGLOSE DE EFECTIVO», always (in zeros when everything goes by transfer): the denomination table on the left, and on the right the cards «Total en efectivo», «IMPORTE DE ENTREGA», and, when the excess exceeds `$1.00` and was declared, «Cambio que dará el cliente»;
- signatures in the page footer: ENTREGA with the delivering person's name, RECIBE with the receiving person's name or «Nombre y firma».

### Typography and Style

- Calibri everywhere (also as the East Asian font); LibreOffice substitutes Carlito, which has the same metrics.
- Panels and cards are table cells with square corners: grey fills `F2F2F2` (image panel) and `E6E6E6` (table headers, highlighted rows, `TOTAL`, change card), light borders `BFBFBF`, secondary text `808080`.
- Section titles have a `595959` bar on their left.
- «IMPORTE DE ENTREGA» is the largest amount, in a card with a thick black border. The cards are narrower than their column (`CARD_RIGHT_INSET`, 180 twips) so Word does not draw that border past the right margin.
- The body and the footer end with a 1 pt empty paragraph: Word adds a full-size paragraph after a closing table, which would open a blank second page.

### Denomination Table

The table contains:

| DENOMINACIÓN | CANTIDAD | TOTAL |
| --- | ---: | ---: |
| $1,000 |  |  |
| $500 |  |  |
| $200 |  |  |
| $100 |  |  |
| $50 |  |  |
| $20 |  |  |
| $10 |  |  |
| $5 |  |  |
| $2 |  |  |
| $1 |  |  |
| $0.50 |  |  |

`$0.50` is officially included in the model and in the document. Rows with quantity greater than `0` are bold with an `E6E6E6` fill; rows at `0` are grey. The gross total is the «Total en efectivo» card, not a table row.

### Office Format (Reference Mockup)

The PDF case: return `5,236.00`, requested cash `2,636.00` at `0.80`%, document amount `2,614.00`, breakdown `$2,700.00`, change `$86.00`.

```text
RECIBO DE ENTREGA                                   Martes 01 de diciembre de 2026
Uso de terminal bancaria                                      Guadalajara, Jalisco
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━

Mediante la presente hago constar que recibí por parte del C. TEST EDITOR, la
cantidad de $5,214.91 (CINCO MIL DOSCIENTOS CATORCE PESOS 91/100 M.N.) por
concepto del uso de la terminal bancaria, correspondiente a la semana del
16 DE NOVIEMBRE AL 22 DE NOVIEMBRE DE 2026.

┌──────────────────────────────────────────────────────────────────────────────┐
│                               [ IMAGEN ]                                     │
└──────────────────────────────────────────────────────────────────────────────┘

▌FORMA DE ENTREGA                     Mismos que se entregan de la siguiente manera:
 TIPO                  SOLICITADO            COMISIÓN                RETORNO
 Transferencia          $2,600.00               $0.00              $2,600.00
 Efectivo               $2,636.00      0.80% · $21.09              $2,614.91
 TOTAL                  $5,236.00              $21.09              $5,214.91

▌DESGLOSE DE EFECTIVO
 DENOMINACIÓN   CANTIDAD        TOTAL        ┌──────────────────────────────┐
 $1,000             0           $0.00        │ Total en efectivo            │
 $500               5       $2,500.00        │                    $2,700.00 │
 $200               1         $200.00        └──────────────────────────────┘
 $100               0           $0.00        ┏━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━┓
 …                                           ┃ IMPORTE DE ENTREGA           ┃
 $0.50              0           $0.00        ┃                  $2,614.00   ┃
                                             ┗━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━┛
                                             ┌──────────────────────────────┐
                                             │ Cambio que dará el cliente   │
                                             │                       $86.00 │
                                             └──────────────────────────────┘

   ──────────────────────────                 ──────────────────────────
           ENTREGA                                     RECIBE
         TEST EDITOR                                Nombre y firma
```

### Data Mapping

| Element | Source | Format |
| --- | --- | --- |
| Header | «RECIBO DE ENTREGA», «Uso de terminal bancaria»; `Delivery.delivery_date` and the fixed text `Guadalajara, Jalisco` | `SpanishDateFormatter::longDate()`: `Martes 01 de diciembre de 2026` (capitalized weekday, lowercase month) |
| `C. {name}` | `Delivery.delivered_by_name` | Uppercase, bold |
| Official return used for staleness | Current Record return total (equal to `prepared_return_amount`) | Persisted and not adjusted |
| Amount received | `transfer_amount` + `cash_amount`, the same value as the RETORNO cell of the `TOTAL` row (SPEC 34). The selected `document_return_amount` is not used here | Transfer `$2,600.00` + cash `$2,614.91` = `$5,214.91`; all transfer of `200.00`: `$200.00`. Bold |
| Amount in words | `MoneyToWordsService` applied to that sum | `CINCO MIL DOSCIENTOS CATORCE PESOS 00/100 M.N.`, in parentheses, bold with the amount |
| Concept | Fixed text | `uso de la terminal bancaria` |
| Week | `Record.week_start_date`, `week_end_date`, `year` | `16 DE NOVIEMBRE AL 22 DE NOVIEMBRE DE 2026`; when start and end years differ: `29 DE DICIEMBRE DE 2025 AL 04 DE ENERO DE 2026`. Bold, followed by a period |
| Image | The Record's `Image` | In a full-width `F2F2F2` panel, centered and scaled proportionally to fit a `300 × 160 pt` box (SPEC 29; it is never enlarged, so small images keep their size); WebP is converted to a temporary PNG |
| Split table (SPEC 28, SPEC 32) | Under «FORMA DE ENTREGA», always two rows and `TOTAL` | `Transferencia` · `transfer_amount` · `$0.00` · `transfer_amount`; `Efectivo` · `requested_cash_amount` · `{cash_commission_percentage}% · {cash_commission}` · `cash_amount`; `TOTAL` · sum of SOLICITADO · `cash_commission` · sum of RETORNO. SOLICITADO is the base before the extra commission (`SOLICITADO − COMISIÓN = RETORNO`). «COMISIÓN» shows only the extra commission; the base commission is already in the official return. Only RETORNO and the `TOTAL` row are bold |
| `TOTAL` row | Sum of each column with `Money` (BCMath) | The RETORNO total uses `cash_amount` and is the amount of the statement (`$5,214.91`). It can differ from «IMPORTE DE ENTREGA», which shows the rounded document amount (`$2,614.00`) |
| Denomination table | Always. All 11 official denominations, highest first | `$1,000` … `$0.50`; integer quantity, `0` when absent; row total `$0.00` |
| Cards | «Total en efectivo» (gross denomination sum), «IMPORTE DE ENTREGA» (selected document amount), and «Cambio que dará el cliente» when applicable | `$2,700.00`, `$2,614.00`, `$86.00` |
| Signatures | `ENTREGA` / `RECIBE` over a solid line, in the page footer on every receipt (SPEC 29) so they stay at the bottom of the sheet, with or without cash. The bottom margin is `2835` twips to reserve their space; the other margins stay `1134` | `delivered_by_name` in uppercase under ENTREGA; `received_by_name` in uppercase under RECIBE, or «Nombre y firma» in grey when it is empty or blank |

With `cash_amount = 0.00` (everything by transfer) the «DESGLOSE DE EFECTIVO» section is still printed (SPEC 32): the 11 rows in `0` / `$0.00`, «Total en efectivo» and «IMPORTE DE ENTREGA» at `$0.00`, and no change card. The PUT rule (empty breakdown without cash) does not change.

The document does not print the original official return separately. That amount remains in the database and is used to detect a stale Delivery. «Total en efectivo» is always gross cash; customer change is shown as a separate calculated card only when gross cash exceeds the selected document amount by more than `$1.00` and the Editor declared it.

## 4. Generation Rules

### Delivering Person

Required on Delivery preparation.

It is the operational name displayed in the document and is not necessarily the authenticated user's name.

### Receiver Name

Optional.

It may remain empty because it is not always known or needed.

### Image

The original image stored in `Image` is used. It is mandatory for Word generation even when the Record was created manually.

The image is not sent back to the AI during document generation.

### Return in Words

The backend generates it through a deterministic service:

`MoneyToWordsService`

AI is not used to convert money into words.

The format is `{INTEGER IN WORDS} PESOS {CC}/100 M.N.` in uppercase Spanish with accents, using integer-cent arithmetic on `transfer_amount + cash_amount` (SPEC 34; before it, `transfer_amount + document_return_amount`, whose rounding left the cents almost always at `00`). Examples: `UN PESO 00/100 M.N.`, `CERO PESOS 00/100 M.N.`, `MIL PESOS 00/100 M.N.`, `VEINTIÚN PESOS 00/100 M.N.`, `UN MILLÓN DE PESOS 00/100 M.N.`. The supported range is `0.00` to `9,999,999,999.99`.

### History

Each successful generation writes one history event with `action=document_generated`, the reason `Documento Word generado`, `record_id`, `delivery_id`, the authenticated user, and no changes (SPEC 31).

## 5. Layout Rules

[`design/templates/DeliveryReceipt.pdf`](design/templates/DeliveryReceipt.pdf) is the visual reference (SPEC 32). The layout is implemented in code by `DeliveryDocumentBuilder` with PHPWord; there is no `.docx` template in the MVP.

The dynamic data belongs to the system. A future editable template may replace the builder without changing the endpoint.

## 6. Storage Rules

The generated `.docx` is not stored. It is returned as an attachment named `entrega-registro-{record_id}-semana-{week}-{year}.docx`; temporary-file handling is in [`backend/files-and-documents.md`](backend/files-and-documents.md). `Delivery` is a persisted preparation entity, not a stored document or document version. Document versioning, `.docx` history, stored copies, and automatic synchronization are out of scope for the MVP.

## 7. Regeneration Behavior

The document reflects the `Record` and `Delivery` at the moment of generation. If the Record is edited and confirmed again, the existing Delivery is compared with the new return; the Editor updates it if it is stale and generates the document again. Versions are not kept.
