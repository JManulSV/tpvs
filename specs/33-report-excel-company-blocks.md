# SPEC 33 — Formato de Excel por bloques de empresa

> **Status:** Implemented
> **Depends on:** SPEC 13, SPEC 24, SPEC 27
> **Date:** 2026-12-02
> **Objective:** Que `GET /api/documents/excel` entregue por defecto un Excel de una hoja con un bloque por empresa (una fila por registro, total por empresa y total global), siguiendo `docs/design/templates/ReportWorkbook.xlsx`, y conservar el Excel actual de cuatro hojas detrás de `format=detallado`.

## Why this spec exists

El Excel de SPEC 13 tiene cuatro hojas (`Resumen`, `Registros`, `Detalles`, `Efectivo`). La oficina trabaja con otro formato, `ejemplo1.xlsx`: una hoja con un bloque por empresa. Cada bloque trae el ingreso, la comisión y el retorno de cada semana, y la hoja cierra con un total global. Por ahora solo se necesita ese formato.

El formato de cuatro hojas se guarda para usarlo después. No se modifica: sigue en `ReportWorkbookBuilder`, con sus tests, y se pide con `format=detallado`. La pantalla `/reports` no cambia. Su botón «Generar Excel» no manda `format`, así que recibe el formato nuevo.

Hay tres diferencias con el ejemplo, por decisión del usuario:

- **Columna de %.** El ejemplo pone el porcentaje en el encabezado («COMISION 8%»). Desde SPEC 27 el porcentaje es de cada registro, así que va en una columna `% COMISIÓN` por fila.
- **Una fila por registro.** Si una empresa tiene dos registros en la misma semana, salen dos filas con la misma etiqueta de semana.
- **Valores, no fórmulas.** El ejemplo calcula con `=B4*(8%)` y `=B4-C4` sin redondear. Aquí cada celda trae el valor que guardó Laravel, así que el Excel coincide con la pantalla al centavo.

## Scope

**In:**

- Mover `ejemplo1.xlsx` (raíz del repo, sin versionar) a `docs/design/templates/ReportWorkbook.xlsx` y registrarlo en la tabla «Documentos» de `docs/design/README.md`.
- Parámetro opcional `format` en `GET /api/documents/excel`: `resumen` (por defecto) o `detallado`. Cualquier otro valor devuelve `422`.
- Nueva clase `App\Domain\Documents\ReportSummaryWorkbookBuilder` que arma el formato `resumen`.
- `format=detallado` devuelve exactamente el Excel actual de `ReportWorkbookBuilder`.
- Nuevo método `SpanishDateFormatter::shortWeekRange()` para la etiqueta de semana.
- Nuevo Form Request `ExportReportRequest` (los filtros de `IndexReportRequest` más `format`), usado solo por `ReportExcelController`.
- Tests: `ReportSummaryWorkbookBuilderTest` (nuevo), `ReportExcelApiTest`, `SpanishDateFormatterTest`, y un test de `ExportReportRequest`.
- Actualizar `docs/document-generation.md`, `docs/backend/api-contract.md`, `docs/frontend/features/reports.md`, `docs/design/README.md`, `docs/roadmap.md` y `docs/frontend/verification-log.md`.

**Out of scope (for future specs):**

- Cambios a `ReportWorkbookBuilder`, a sus cuatro hojas o a su test `ReportWorkbookBuilderTest`.
- Cambios en el frontend: pantalla `/reports`, servicio, botón o selector de formato.
- Fórmulas en las celdas.
- Colores distintos por empresa o por porcentaje.
- Encabezado de la hoja con título, filtros o periodo.
- Configuración de impresión (orientación, ajustar a página, encabezados repetidos).
- Filas para semanas sin registros.
- Datos de entregas o de efectivo en el formato nuevo.
- Cambios en `GET /api/reports`, `ReportQuery`, las reglas de filtros o los nombres de archivo.
- CSV, PDF, generación asíncrona o guardar archivos.

## Data model

No hay tablas, migraciones ni cambios en `ReportQuery`. El builder nuevo lee:

- `ReportQuery::export($filters)`: los registros `CONFIRMED` filtrados, ya ordenados por empresa (nombre), `year`, `week`, `week_start_date` e `id`, con `company`, `income_total`, `commission_percentage`, `commission_total` y `return_total`.
- `ReportQuery::companies($filters)`: los totales por empresa de la fila `TOTAL` de cada bloque.
- `ReportQuery::totals($filters)`: la fila `TOTAL GLOBAL`.

Los totales salen de las mismas consultas que la pantalla, no se suman en el builder.

### API interna nueva

```php
// App\Domain\Documents\SpanishDateFormatter
public function shortWeekRange(CarbonInterface $start, CarbonInterface $end): string;
// 2026-11-02 / 2026-11-08 => "02 AL 08 DE NOVIEMBRE"
// 2026-10-26 / 2026-11-01 => "26 DE OCTUBRE AL 01 DE NOVIEMBRE"
// 2026-12-28 / 2027-01-03 => "28 DE DICIEMBRE DE 2026 AL 03 DE ENERO DE 2027"
```

- Mismo mes y año: solo el día de inicio.
- Distinto mes, mismo año: día y mes en los dos extremos, sin año.
- Distinto año: día, mes y año en los dos extremos.
- Días con dos dígitos y meses en mayúsculas. `weekRange()` y `longDate()` no cambian.

```php
// App\Domain\Documents\ReportSummaryWorkbookBuilder
public function build(ReportFilters $filters): string; // ruta de un .xlsx temporal; el llamador lo borra
```

Mismo contrato que `ReportWorkbookBuilder::build()`: escribe en `TemporaryFile`, borra el temporal si falla y desconecta las hojas en `finally`.

## Excel `resumen`

La referencia visual es `docs/design/templates/ReportWorkbook.xlsx`. Los tamaños de abajo son valores de partida y se pueden ajustar en la revisión visual.

### Hoja

- Una sola hoja, `Reporte`.
- Fuente Calibri 11 en toda la hoja.
- Anchos de columna: A `21.44` (con ajuste de texto), B–E `12.66`.
- Formato de montos: el formato contable del ejemplo, `_-"$"* #,##0.00_-;\-"$"* #,##0.00_-;_-"$"* "-"??_-;_-@_-`. El cero se ve como `$ -`.
- Formato de `% COMISIÓN`: `0.00%`. La celda guarda `commission_percentage / 100` (`8.00` → `0.08`, se ve `8.00%`).
- Montos como celdas numéricas: los strings decimales de Laravel se convierten a número solo al escribir la celda, igual que en SPEC 13.

### Bloque por empresa

Un bloque por cada empresa con registros, en el orden de `ReportQuery::companies()` (nombre ascendente). Filas del bloque, desde la fila `n`:

| Fila | A | B | C | D | E |
| --- | --- | --- | --- | --- | --- |
| `n` | Nombre de la empresa | | | | |
| `n+1` | | `INGRESO` | `% COMISIÓN` | `COMISIÓN` | `RETORNO` |
| `n+2` | _(vacía)_ | | | | |
| `n+3…` | `shortWeekRange(week_start_date, week_end_date)` | `income_total` | `commission_percentage` | `commission_total` | `return_total` |
| siguiente | _(vacía)_ | | | | |
| siguiente | `TOTAL` | Σ ingreso | _(vacía)_ | Σ comisión | Σ retorno |

- Una fila por registro, en el orden de `export()`. Si dos registros de la empresa son de la misma semana, la etiqueta se repite.
- El nombre de la empresa va tal como está guardado (no se pasa a mayúsculas), en negritas y con relleno sólido `9DC3E6`, el mismo color para todas las empresas.
- Encabezados `INGRESO`, `% COMISIÓN`, `COMISIÓN`, `RETORNO` centrados y con acento.
- Etiquetas de semana con ajuste de texto y alineadas al centro vertical. La altura de cada fila se fija según las líneas que ocupa la etiqueta en el ancho de la columna A (≈ `14.4` pt por línea), porque Excel no reajusta solo las alturas al abrir el archivo.
- `TOTAL`: B, D y E en negritas, con los montos de `companies()` para esa empresa. C vacía.
- Bordes `medium` negros, como en el ejemplo: un recuadro alrededor de la celda del nombre y un contorno alrededor de `A{n}:E{fila TOTAL}`. No hay bordes interiores.
- Entre un bloque y el siguiente queda una fila vacía.

### Total global

- Después del último bloque, una fila vacía y luego `TOTAL GLOBAL` en A (negritas), con B = `income_total`, D = `commission_total` y E = `return_total` de `totals()`, en formato contable. C vacía. Sin bordes.
- Sin resultados, la hoja solo tiene la fila `TOTAL GLOBAL` en la fila 1, con los tres montos en `0`.

### Ejemplo

Empresa `EAGLERS` con dos registros al `8.00%`: semana 2026-10-26 a 2026-11-01 con ingreso `25829.97`, y semana 2026-11-02 a 2026-11-08 con ingreso `37121.16`. Las comisiones guardadas (half-up al centavo) son `2066.40` y `2969.69`.

| | A | B | C | D | E |
| --- | --- | ---: | ---: | ---: | ---: |
| 1 | EAGLERS | | | | |
| 2 | | INGRESO | % COMISIÓN | COMISIÓN | RETORNO |
| 3 | | | | | |
| 4 | 26 DE OCTUBRE AL 01 DE NOVIEMBRE | $ 25,829.97 | 8.00% | $ 2,066.40 | $ 23,763.57 |
| 5 | 02 AL 08 DE NOVIEMBRE | $ 37,121.16 | 8.00% | $ 2,969.69 | $ 34,151.47 |
| 6 | | | | | |
| 7 | TOTAL | $ 62,951.13 | | $ 5,036.09 | $ 57,915.04 |
| 8 | | | | | |
| 9 | TOTAL GLOBAL | $ 62,951.13 | | $ 5,036.09 | $ 57,915.04 |

## API contract

`GET /api/documents/excel?year=2026&month=11&format=resumen`

| Parámetro | Regla |
| --- | --- |
| `year`, `month`, `week`, `company_id`, `page`, `per_page` | Sin cambios (SPEC 13). `page` y `per_page` se validan y se ignoran. |
| `format` | Opcional. `resumen` (por defecto) o `detallado`. Otro valor → `422` con error en `format`. |

- `resumen`: el Excel de una hoja de este SPEC.
- `detallado`: el Excel de cuatro hojas de SPEC 13, sin cambios.
- El nombre del archivo es el mismo en los dos formatos (tabla de SPEC 13, con `ReportWorkbookBuilder::fileName()`).
- Sin cambios en cabeceras, MIME, `Cache-Control: private, no-store`, autorización (`EDITOR` y `VIEWER`), `401`, `422` de filtros, `500` genérico, borrado del temporal ni ausencia de `History`.
- `GET /api/reports` no acepta ni usa `format`: sigue con `IndexReportRequest`.

## Implementation plan

1. **Plantilla.** Mover (el archivo no está versionado) `ejemplo1.xlsx` a `docs/design/templates/ReportWorkbook.xlsx` y agregar su fila a la tabla «Documentos» de `docs/design/README.md` (`Reporte Excel (resumen)` | `ReportWorkbook.xlsx` | `33`).
2. **Formato de fecha.** `SpanishDateFormatter::shortWeekRange()` con tests de los tres casos (mismo mes, cruce de mes, cruce de año) y de días con dos dígitos.
3. **Request.** `ExportReportRequest` extiende `IndexReportRequest` y agrega `'format' => ['sometimes', 'string', 'in:resumen,detallado']`. Tests: sin `format`, `resumen` y `detallado` pasan; `xlsx`, `""` y `RESUMEN` fallan.
4. **Builder.** `ReportSummaryWorkbookBuilder` con el layout de la sección «Excel `resumen`». `ReportSummaryWorkbookBuilderTest` abre el `.xlsx` con PhpSpreadsheet y verifica:
   - una sola hoja `Reporte`;
   - el caso del ejemplo celda por celda (texto, valores numéricos y formatos);
   - dos empresas: orden por nombre, una fila vacía entre bloques y los totales de `companies()`;
   - dos registros de la misma empresa y semana: dos filas con la misma etiqueta;
   - una empresa con registros al `8.00` y al `6.50`%: cada fila con su porcentaje;
   - `TOTAL GLOBAL` igual a `totals()`;
   - el resultado vacío: solo `TOTAL GLOBAL` en `0`;
   - estilos: relleno `9DC3E6` y negritas en el nombre, bordes `medium` del contorno, Calibri y `wrapText` en la columna A;
   - solo registros `CONFIRMED`;
   - no queda el temporal cuando falla.
5. **Controller.** `ReportExcelController::show()` recibe `ExportReportRequest` y elige `ReportSummaryWorkbookBuilder` o `ReportWorkbookBuilder` según `format`. El nombre del archivo sale de `ReportWorkbookBuilder::fileName()` en los dos casos. En `ReportExcelApiTest`:
   - los tests que hoy revisan las cuatro hojas mandan `format=detallado`;
   - sin `format` llega una sola hoja `Reporte`;
   - `format=resumen` llega igual que sin `format`;
   - `format=detallado` llega con las cuatro hojas de SPEC 13;
   - `format=otro` devuelve `422`;
   - el nombre de archivo y las cabeceras son iguales en los dos formatos;
   - los dos roles reciben `200`.
6. **Docs.** `docs/document-generation.md` (sección 2 con los dos formatos, el layout `resumen` y la referencia a la plantilla), `docs/backend/api-contract.md` (`format`), `docs/frontend/features/reports.md` (el botón descarga el formato `resumen`; las hojas detalladas quedan detrás de `format=detallado`).
7. **Checks.** `make test` (contra `tpvs_test`) y `make pint ARGS="<archivos cambiados>"`. El frontend no cambia, así que no se corren sus checks salvo que se toque algo ahí.
8. **Checkpoint visual.** Generar un `.xlsx` `resumen` con datos de prueba: dos empresas, una con dos registros en la misma semana y otra con dos porcentajes distintos, una semana que cruza de mes y otra que cruza de año. Convertirlo a PDF con LibreOffice **Calc** en un contenedor desechable (la imagen `spec32-libreoffice:local` solo trae Writer: `apk add libreoffice-calc font-carlito poppler-utils`) y compararlo con `ReportWorkbook.xlsx` renderizado igual. Revisar que las etiquetas no se corten, que los bordes y el relleno se vean y que los montos usen el formato contable. Después, en el navegador, «Generar Excel» desde `/reports` como `EDITOR` y como `VIEWER`: el archivo trae la hoja `Reporte` y el total global coincide con la tarjeta «Retorno». Registrar el resultado en `docs/frontend/verification-log.md`.
9. **Cierre.** SPEC en `Implemented`, fila 8.14 de `docs/roadmap.md` con `33`.

## Acceptance criteria

- [x] `docs/design/templates/ReportWorkbook.xlsx` existe, `ejemplo1.xlsx` ya no está en la raíz y `docs/design/README.md` tiene su fila con SPEC 33.
- [x] `GET /api/documents/excel` sin `format` devuelve un `.xlsx` con una sola hoja, `Reporte`.
- [x] `format=resumen` devuelve lo mismo que sin `format`.
- [x] `format=detallado` devuelve las hojas `Resumen`, `Registros`, `Detalles` y `Efectivo` de SPEC 13, y `ReportWorkbookBuilder.php` y `ReportWorkbookBuilderTest.php` no tienen cambios en el diff.
- [x] `format` con un valor distinto de `resumen` o `detallado` devuelve `422`. `GET /api/reports` no cambia.
- [x] El nombre del archivo, el MIME y `Cache-Control: private, no-store` son iguales en los dos formatos y siguen la tabla de SPEC 13.
- [x] Hay un bloque por empresa con registros, ordenado por nombre. Cada bloque tiene el nombre, el encabezado `INGRESO | % COMISIÓN | COMISIÓN | RETORNO`, una fila vacía, una fila por registro, una fila vacía y `TOTAL`. Entre bloques queda una fila vacía.
- [x] Cada fila de registro tiene `shortWeekRange()` en A, el ingreso, el porcentaje del registro (`0.00%`), `records.commission` y `records.return_amount`.
- [x] Dos registros de la misma empresa y semana salen en dos filas.
- [x] `TOTAL` de cada bloque es igual a la empresa en `GET /api/reports`, y `TOTAL GLOBAL` es igual a `totals` en `GET /api/reports` con los mismos filtros.
- [x] Ninguna celda tiene fórmula. Los montos son numéricos y usan el formato contable del ejemplo.
- [x] El caso del ejemplo del SPEC se reproduce celda por celda.
- [x] Sin resultados, la respuesta es `200` y la hoja solo tiene `TOTAL GLOBAL` en `0`.
- [x] Solo entran registros `CONFIRMED`.
- [x] El nombre de la empresa va en negritas con relleno `9DC3E6`; el contorno de cada bloque y el recuadro del nombre usan borde `medium`.
- [x] `shortWeekRange()` devuelve `02 AL 08 DE NOVIEMBRE`, `26 DE OCTUBRE AL 01 DE NOVIEMBRE` y `28 DE DICIEMBRE DE 2026 AL 03 DE ENERO DE 2027` para los casos del SPEC.
- [x] No queda archivo temporal tras la respuesta ni tras un fallo, y no se escribe `History`.
- [x] `make test` y Pint pasan.
- [x] El checkpoint en LibreOffice Calc y en el navegador queda registrado en `docs/frontend/verification-log.md`.

## Decisions

- **Sí:** parámetro `format` en la misma ruta, con `resumen` por defecto. Decisión del usuario. El formato de cuatro hojas sigue accesible y probado sin ruta nueva, y el frontend no cambia. **No:** quitarlo de la ruta (quedaría código muerto) ni crear otra ruta.
- **Sí:** una fila por registro. Decisión del usuario. Cada fila corresponde a un registro confirmado y no hay que sumar en el builder.
- **Sí:** columna `% COMISIÓN` por fila. Decisión del usuario. El porcentaje es de cada registro (SPEC 27) y una empresa puede tener varios. **No:** el porcentaje en el encabezado, como en el ejemplo.
- **Sí:** valores guardados por Laravel, sin fórmulas. Decisión del usuario. Laravel es la autoridad de los totales y el Excel coincide al centavo con la pantalla. **No:** las fórmulas del ejemplo, que no redondean.
- **Sí:** totales de bloque y global con `companies()` y `totals()`, las mismas consultas de `GET /api/reports`.
- **Sí:** etiqueta de semana como el ejemplo, sin año salvo que la semana cruce de año. Decisión del usuario. Método nuevo `shortWeekRange()`; `weekRange()` lo sigue usando el Word.
- **Sí:** un solo color (`9DC3E6`, el azul del ejemplo) para todas las empresas. Decisión del usuario. **No:** alternar colores ni un color por porcentaje.
- **Sí:** orden `Semana | INGRESO | % COMISIÓN | COMISIÓN | RETORNO`. Decisión del usuario.
- **Sí:** hoja `Reporte`, valores `resumen` / `detallado` y el mismo nombre de archivo en los dos formatos. Decisión del usuario.
- **Sí:** filas vacías y bordes como en el ejemplo. Decisión del usuario.
- **Sí:** resultado vacío con solo `TOTAL GLOBAL` en `0`, como el Excel vacío de SPEC 13. Decisión del usuario.
- **Sí:** formato fiel al ejemplo: Calibri, formato contable, relleno, bordes y ajuste de texto. Decisión del usuario.
- **Sí:** encabezados con acento (`COMISIÓN`), aunque el ejemplo dice `COMISION`. Es la misma corrección que SPEC 32 hizo con `DENOMINACIÓN`.
- **Sí:** el nombre de la empresa tal como está guardado. El ejemplo mezcla `EAGLERS` y `Big Toro`.
- **Sí:** `ExportReportRequest` separado, para que `GET /api/reports` no acepte `format`.
- **Sí:** el nombre del archivo sale de `ReportWorkbookBuilder::fileName()`, sin mover ese método, para no tocar el builder de cuatro hojas.
- **Sí:** plantilla en `docs/design/templates/ReportWorkbook.xlsx`. Decisión del usuario. Sigue la convención de `DeliveryReceipt.pdf`.

## Risks

| Risk | Mitigation |
| --- | --- |
| Excel no reajusta la altura de las filas con texto ajustado y las etiquetas largas se cortan. | Altura explícita por fila según las líneas de la etiqueta. El checkpoint revisa una semana que cruza de año, la etiqueta más larga. |
| LibreOffice y Excel dibujan distinto los bordes, el relleno o el formato contable. | Solo se usan bordes `medium`, relleno sólido y el formato del ejemplo. El checkpoint compara con la plantilla en Calc. Si el usuario lo abre en Excel y algo se ve mal, se registra. |
| Los totales del bloque no coinciden con la suma de sus filas por redondeo. | Las filas usan `records.commission` y `return_amount` ya redondeados, y los totales salen de SQL `numeric` sobre esos mismos valores. Un test compara `TOTAL` con la suma de las filas. |
| El formato contable muestra `$ -` en vez de `$0.00` con cero, y el usuario lo lee como un error. | Es el formato del ejemplo. Si se pide otro, se cambia la constante. |
| Algún cliente o script depende de que la ruta sin `format` devuelva cuatro hojas. | Solo la pantalla `/reports` llama a la ruta. Los tests de cuatro hojas pasan a `format=detallado`. |
| La imagen `spec32-libreoffice:local` no abre `.xlsx`. | El checkpoint instala `libreoffice-calc` en un contenedor desechable. |

## What is **not** in this spec

- Cambios al Excel de cuatro hojas o al frontend.
- Fórmulas, colores por empresa, encabezado con filtros o configuración de impresión.
- Datos de entregas en el formato nuevo.
- Cambios a filtros, consultas, nombres de archivo o `GET /api/reports`.
