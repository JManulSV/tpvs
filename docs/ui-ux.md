# UI/UX

## 1. Objective

Design the user experience before implementation.

## 2. General Principle

The interface shows first the action the user needs to perform and then the information the user needs to consult.

The system has two technical roles:

- `EDITOR` - operations user
- `VIEWER` - manager

Both roles use the same application. Available actions change by role.

## 3. Navigation

```text
System
- Dashboard
- Records
- Companies
- Reports
```

No more modules are added in the MVP.

## 4. Dashboard

The dashboard works as a work center, not as an analytics dashboard.

### Editor

```text
Good morning, Maria                    + New

Needs review      4
Errors            1
Pending           3
Processing        2

Confirmed        128
Canceled           5

Recent activity
- Company A · Week 38 · Confirmed
- Company B · Week 38 · Needs review
```

### Viewer

```text
Summary

Confirmed records     128
Accumulated return $147,000

Recent activity
```

No charts are required for the MVP dashboard.

## 5. Records

This is the main operational screen.

```text
Records                                  + New record

Search company, affiliation, bank...

Company    Year    Month    Week    Status    Source
[All]      [2026]   [Sep]    [38]    [All]     [All]
---------------------------------------------------
Company A    38    15/09/26    $9,800      Needs review
Company B    38    15/09/26    $7,200      Confirmed
Company C    37    08/09/26    $5,500      Processing
```

Search supports:

- Company
- Affiliation
- Branch

Filters support:

- Company
- Year
- Month
- Week
- Status
- Source

The full row is clickable.

## 6. Review Record

This is the most important screen in the system for image-based records that require human review. A valid manual record is reviewed by the Editor during capture and is confirmed by Laravel when saved; it does not pass through a separate review or confirmation screen.

Current implementation (SPEC 21): image review happens side by side on `/records/new` (the image on the left, the extracted data on the right), and the record detail keeps a read-only review with field chips for `NEEDS_REVIEW`. The mockup below still shows «Document» and «System» totals; the «Documento vs Sistema» strip is not implemented yet and is pending a follow-up spec.

### Image-based record: review and confirmation

```text
Image                         NEEDS REVIEW

Company                       [ Company ABC ]
Year                          [ 2026 ]
Week                          [ 38 ]
Start                         [ 28/08/26 ]
End                           [ 15/09/26 ]
Affiliation                   [ 123456 ]
Branch                        [ Guadalajara ]

Movements
- Op. 10231
  Income     $10,000
  Commission   2%
  Return     $9,800

Document: $9,800
System:    $9,800  ✓

Confirm
```

### Manual record: capture and confirm on save

```text
New manual record

Company       [ Company ABC ]
Year          [ 2026 ]
Week          [ 38 ]
Start date    [ 28/08/26 ]
End date      [ 15/09/26 ]

Movements
- Income   Commission
  $10,000  2%

Income total       $10,000
Commission total      $200
Return total         $9,800

The server validates and calculates the official amounts.
If valid, the record is confirmed when saved.

[ Save and confirm ]
```

The Editor reviews the entered fields and server-calculated amounts as part of this capture workflow. Saving a valid record creates it directly as `CONFIRMED`; it does not create an intermediate `NEEDS_REVIEW` state or require a second confirmation action.

### AI field states

These states apply to information extracted from an image and shown for human review. They do not apply to manual capture.

Numeric confidence values are not shown.

Shown states:

- High confidence
- Review
- Missing information
- Inconsistency

Always show on image-based review screens:

`Information extracted automatically. Review before confirming.`

## 7. Core AI Rule

Even if AI extracts everything correctly:

- Company
- Week
- Income
- Commission
- Return

It is never auto-confirmed. This rule applies to AI/image records; a valid manual record is confirmed on save because the Editor reviews it during entry.

Flow:

```text
Image
  -> AI
  -> Backend validation
  -> NEEDS_REVIEW
  -> Human review
  -> Confirm
  -> CONFIRMED
```

The AI interprets. The backend validates. The human reviews and confirms.

Manual flow:

```text
Manual capture
  -> Editor reviews entered data
  -> Backend validation and calculations
  -> Save
  -> CONFIRMED
```

The Editor reviews manual data during entry, so no separate confirmation screen is shown after save.

## 8. Prepare Delivery

Only available after `CONFIRMED`.

```text
Prepare delivery

Company ABC · Week 38

Official return         $9,800.00
Document amount         [ $9,800.00 | $9,800.50 | $9,801.00 ]

Delivery data
Date       [18/09/2026]
Deliverer  [Maria Lopez]
Receiver   [Juan Perez]

Associated document
- Preview

Cash breakdown
Denomination    Quantity       Total
$1,000             5          $5,000
$500               5          $2,500
$200              10          $2,000
$100               3            $300

Total cash                 $9,800
                          Coincides

If cash exceeds the selected document amount by more than $1.00:
[x] El cliente dará cambio · $30.00 (calculated)

[ Generate receipt ]
```

The cash table represents gross cash. The document prints the selected document amount and the calculated customer change, when applicable. The selection and declaration are sent only when generating Word; the official return remains the persisted preparation amount.

### Implemented layout (SPEC 22, 28)

The screen follows the `DeliveryPrepare` template, with one component for new, stale, and read-only states:

- Header with «Registro», the title «Preparar entrega» (or «Preparar nueva entrega» when stale), status, source, and period.
- Amounts hero («Retorno oficial», «Transferencia», «Efectivo a entregar», SPEC 28) with a status strip: «Coincide con el monto del documento», «Excede por … · requiere declarar cambio», «Faltan … en efectivo», or «Todo el retorno va por transferencia».
- «Datos de la entrega», with «Entrega» prefilled from the signed-in user's name when there is no saved delivery.
- «Forma de retorno» (SPEC 28): presets «Todo por transferencia» / «Todo en efectivo», the linked fields «Por transferencia» and «En efectivo, lo que pide el cliente», «Comisión extra por efectivo» (%, `0.80` for a new delivery, hidden when everything goes by transfer), a proportion bar, and the ledger down to «Efectivo a entregar».
- «Monto del documento» as a radio group derived from the cash to deliver («No aplica» without cash), and «Desglose de efectivo» with a sticky «Debes entregar / Llevas / Faltan» guide, in «Billetes» and «Monedas» with `−` / input / `+`.
- «Documento asociado» and a «Para generar el recibo» checklist in the side column.
- A single action bar: status text, «Cancelar», «Guardar entrega» / «Actualizar entrega», and «Generar recibo (Word)» («Exportar» on mobile). It replaces the separate «Documento Word» section.

Viewers, and editors on a record that is not `CONFIRMED`, see the same layout read-only, without inputs, the document amount, the checklist, or the action bar. They see the stored split in a read-only «Forma de retorno».

## 9. Record Image

Current implementation (SPEC 21 and SPEC 22): the image column appears only when the record has an image. An Editor can attach an image to a manual record without one from the delivery screen (SPEC 22). Replacing an existing image is still out of scope.

New decision for the MVP:

- There is no `DeliveryImage` entity.
- `Record` has `Image (0..1)`.
- The image may exist from the start or be added later.
- A manually created record can exist without an image.
- The image is required to generate the Word delivery document.
- Delivery date, deliverer, receiver, prepared amount, and cash breakdown are stored together in one `Delivery` associated with the `Record`.
- A `Record` can have at most one editable `Delivery` in the MVP. Preparing a new delivery updates the existing preparation; no versions or delivery states are introduced.
- Delivery cash denominations belong to `Delivery`, not directly to `Record`.
- If the Record return changes after preparation, the UI indicates that the Delivery is stale and allows the Editor to update it.

If a manual record has no image, the UI must block Word generation and ask the user to attach one first.

On the delivery screen (SPEC 22), a manual record without an image shows the «Documento asociado» card with the text «Este registro se capturó de forma manual y no tiene imagen. Puedes guardar la entrega, pero el Word requiere la imagen.» and, for an Editor on a `CONFIRMED` record, an «Adjuntar imagen» button. The button checks the file type and size before uploading. Once the upload finishes, the card shows the image, the «Imagen asociada» checklist item becomes «Listo», and «Generar recibo (Word)» is enabled if the rest is ready. The record is not re-processed, and its status does not change.

## 10. Outdated Delivery

If a record changes after a delivery was prepared:

```text
Original return     $9,800
Prepared delivery   $9,800

change

Current return      $10,000
Prepared delivery   $9,800
```

The interface shows:

`The delivery was prepared with an older amount.`

And:

`Prepare new delivery`

No delivery versioning or delivery states are added for the MVP. The stale preparation is updated in the same `Delivery`.

## 11. Companies

Catalog of companies. Implemented layout (SPEC 23):

- Header: `<h1>` «Empresas», with the subtitle «Catálogo de empresas para tus registros» for `EDITOR` and «Catálogo de empresas» for `VIEWER`. The subtitle is hidden below `md`. A search field («Buscar empresa…») and, for `EDITOR` from `md`, the «Nueva empresa» button.
- Success notice «Creaste la empresa {nombre}.» after a create, with a button «Cerrar aviso».
- List:
  - from a 40 rem container, a table with the columns «Empresa», «Confirmados», «Creada» (`dd/mm/aa`) and «Acción» («Ver registros»). The whole row links to `/records?company_id={id}`;
  - below that, cards with the name, «N confirmados · creada dd/mm/aa», and «Nueva» if applicable.
- The newly created company gets the «Nueva» badge and a highlighted background, only while it is on the visible page and until the screen is left.
- Footer: «N empresas» (`meta.total`), the note «Los nombres no se pueden cambiar ni eliminar», and «Página X de Y» with «Anterior» and «Siguiente» when there is more than one page. On mobile the note and the pagination go below the cards.
- Create:
  - from `md`, a dialog with the title «Nueva empresa»;
  - below `md`, a bottom sheet opened from a floating «Nueva empresa» button above the bottom navigation (`EDITOR` only);
  - the field «Nombre» with the help text «Después de crearla no podrás cambiar el nombre.»; errors replace the help text.
- States: skeleton rows while loading; a «No se pudieron cargar las empresas.» card with «Reintentar» on error; «Todavía no hay empresas en el catálogo.» (with «Nueva empresa» for `EDITOR`) when the catalog is empty; «No encontramos empresas con ese nombre» with «Limpiar búsqueda» when a search finds nothing.

Decisions:

- Do not delete companies in the MVP.
- `EDITOR` creates; company names cannot be changed after creation.
- `VIEWER` only consults.
- AI does not create companies automatically.
- Laravel tries to associate the extracted name with an existing company.
- Company names are not modified after creation in the MVP.
- The count is only `CONFIRMED` records and is labelled «Confirmados». Counts for other states («por revisar») are not shown.
- Creation date is shown in the browser's time zone, because it is an instant.

## 12. Reports

With the new month decision:

```text
Reports

Year       Month          Week       Company
[2026]     [September]    [All]      [All]

[ Generate Excel ]
-----------------------------------------------
Week 38 · 28 August - 15 September

INCOME      COMMISSION      RETURN
$150,000    $3,000          $147,000

By company
Company       Records   Income   Commission   Return
Company A        8      $50,000    $1,000    $49,000
Company B        5      $40,000      $800    $39,200
Company C        3      $60,000    $1,200    $58,800

Included records
- Company A · Week 38 · $9,800 · Confirmed
```

Reports only use `CONFIRMED` records.

Never include:

- `PENDING`
- `PROCESSING`
- `NEEDS_REVIEW`
- `ERROR`
- `CANCELED`

## 13. Excel

`Generar Excel` downloads `Reporte_Semana_38_2026.xlsx` in the `resumen` format (SPEC 33): one sheet, `Reporte`, with a block per company and a `TOTAL GLOBAL` row.

The four-sheet workbook of SPEC 13 (Summary, Records, Details, Cash) is available only through the API with `format=detallado`; the screen has no format selector.

There is no AI extraction sheet.

## 14. Role Differences

| Functionality | EDITOR | VIEWER |
| --- | --- | --- |
| Consult | Yes | Yes |
| Search/filter | Yes | Yes |
| Create record | Yes | No |
| Upload image | Yes | No |
| Review | Yes | No |
| Edit | Yes | No |
| Confirm | Yes | No |
| Cancel | Yes | No |
| Prepare delivery | Yes | No |
| Generate Word | Yes | No |
| Generate Excel | Yes | Yes |
| Create company | Yes | No |
| Change company name | No | No |

`Review` and the separate `Confirm` action apply to records in `NEEDS_REVIEW`, including image-based records and records reopened for correction. For a new manual record, the Editor reviews the data during capture and Laravel confirms it in the successful save transaction; no separate confirmation action follows.

## 15. Full UX Flow

```text
SUPPLIER
  -> WhatsApp
  -> Image
  -> New record
  -> Image capture
  -> AI extraction
  -> Backend validation
  -> NEEDS_REVIEW
  -> Human review and confirmation
  -> CONFIRMED
  -> Prepare delivery
  -> Cash
  -> Word
  -> Reports
  -> Excel
```

Manual alternative:

```text
New record
  -> Manual capture
  -> Editor reviews entered data
  -> Backend validation and calculations
  -> Save and confirm
  -> CONFIRMED
  -> Prepare delivery
  -> Cash
  -> Word (after an image is attached)
  -> Reports
  -> Excel
```

## 16. Confirmed Business Decisions

These decisions are part of the MVP rules:

1. Week to month

When a week crosses two months, the report month is the month containing `week_end_date`.

2. Historical company name

Company names remain fixed in the MVP, so historical naming does not change.

3. Image for Word

The image is mandatory to generate the Word receipt.
