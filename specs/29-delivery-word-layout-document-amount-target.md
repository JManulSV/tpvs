# SPEC 29 — Ajustes al recibo de Word y monto del documento como meta del desglose

> **Status:** Implemented
> **Depends on:** SPEC 12, SPEC 14, SPEC 28
> **Date:** 2026-11-30
> **Objective:** Hacer más compacto el recibo de Word (imagen más chica, firmas fijas al fondo de la hoja y «Total» en lugar de «Efectivo bruto») y que la guía del desglose de efectivo en pantalla use el monto del documento como lo que se entrega.

## Why this spec exists

Cuatro observaciones del uso real después de SPEC 28:

1. La imagen del ticket ocupa casi todo el ancho de la hoja (caja de `420×230 pt`). No necesita ser tan grande.
2. En el recibo de solo transferencia se omite la tabla de denominaciones. El contenido queda corto y las firmas quedan arriba, justo después de la tabla de reparto. El usuario quiere las firmas en la misma posición en todos los recibos, al fondo de la hoja, sin romper los márgenes.
3. La línea «Efectivo bruto: $X» del recibo debe decir «Total: $X».
4. En la pantalla de entrega, la guía del desglose («Debes entregar») apunta al efectivo neto (`cash_amount`, p. ej. `93.55`). Lo que realmente se entrega es el monto del documento elegido (p. ej. `94.00`). La guía y los avisos deben usar ese monto.

## Scope

**In:**

- Word: caja máxima de la imagen `300×160 pt` (antes `420×230 pt`), con la misma escala proporcional y sin ampliar imágenes chicas.
- Word: el bloque de firmas (ENTREGA / RECIBE, líneas y nombres) pasa al pie de página de la sección en **todos** los recibos (con y sin efectivo). El margen inferior crece para reservar ese espacio y que el cuerpo nunca se encime con las firmas.
- Word: el recibo con efectivo (tabla de 11 denominaciones, línea «Cambio que dará el cliente» incluida) cabe en una sola hoja Carta.
- Word: «Efectivo bruto: $X» → «Total: $X». Solo cambia el texto; el monto sigue siendo la suma del desglose.
- Pantalla `/records/[recordId]/delivery`: la guía fija del desglose («Debes entregar», «Llevas», diferencia), el texto de ayuda y el aviso de faltante usan el monto del documento elegido.
- Tests de backend y frontend de lo anterior.
- Actualizar `docs/document-generation.md`, `docs/frontend/features/deliveries.md`, `docs/roadmap.md` y `docs/frontend/verification-log.md`.

**Out of scope (for future specs):**

- Cambios de backend en las reglas de efectivo: el `PUT` sigue cuadrando el desglose contra `cash_amount` con la tolerancia de `$1.00`, y la generación de Word sigue conciliando contra `document_return_amount`. No se guarda el monto del documento.
- Cambiar «Efectivo bruto», «Efectivo total» u otros textos en la pantalla o en la vista de solo lectura.
- La cabecera de montos (`delivery-amounts-hero.tsx`): «Efectivo a entregar» sigue mostrando `cash_amount`.
- Otros cambios al Word: encabezado, frase inicial, tabla de reparto, tabla de denominaciones, fechas, tipografía o tamaño de hoja.
- Encabezado o pie de página con otros datos (folio, número de página, logotipo).
- Reportes, Excel y dashboard.

## Data model

No hay datos nuevos. No cambian la base de datos, los modelos ni el contrato HTTP.

## Word

`App\Domain\Documents\DeliveryDocumentBuilder`:

### Imagen

```php
private const IMAGE_MAX_WIDTH = 300;   // antes 420

private const IMAGE_MAX_HEIGHT = 160;  // antes 230
```

`scaledImageSize()` no cambia: `min(300 / w, 160 / h, 1)`.

### Firmas en el pie de página

- `addSignatures()` escribe la tabla en `$section->addFooter()` en lugar del cuerpo. Se quita el `addTextBreak(2)` previo.
- La tabla conserva su contenido y formato: fila `ENTREGA | RECIBE` en negritas, fila de `900` twips con las líneas `____________________` alineadas abajo y fila con los nombres en mayúsculas a `10` pt. Con `received_by_name` vacío, la celda queda en blanco, igual que hoy.
- La sección conserva los márgenes izquierdo, derecho y superior (`1134` twips). El margen inferior sube lo necesario para que el pie con firmas quepa entre el cuerpo y el borde sin encimarse. Valor de partida: `marginBottom = 2835` (5 cm) y `footerHeight = 1134` (2 cm desde el borde, como los demás márgenes). Se ajustan en la implementación si la revisión visual lo pide, siempre que el recibo con efectivo quede en una hoja.
- Como el pie se repite en cada hoja, si un recibo pasara a dos hojas las firmas saldrían en ambas. El criterio de una sola hoja lo evita.

### Texto «Total»

```php
'Total: '.$this->money($cashTotal)   // antes 'Efectivo bruto: '
```

La línea solo aparece con efectivo, como en SPEC 28. «Importe de entrega» y «Cambio que dará el cliente» no cambian.

## UI contract

Pantalla de entrega, solo con efectivo (`split.hasCash`):

- **Guía fija:** «Debes entregar» muestra el monto del documento elegido (`documentAmount`). «Llevas» no cambia. La diferencia («Faltan» / «Sobran» / «Cuadra») se calcula contra el monto del documento.
- **Texto de ayuda:** «Agrega billetes o monedas hasta cubrir {monto del documento}. Puedes quedar hasta $1.00 por debajo.»
- **`getCashCheck`** (`features/deliveries/utils.ts`):
  - El faltante principal y su etiqueta («Faltan $X en efectivo para cubrir $Y») usan el monto del documento.
  - Se conserva una comprobación contra `cash_amount` con la tolerancia de `$1.00`, porque el `PUT` la sigue aplicando. Solo se muestra si es la que falla. Ejemplo: `cash_amount = 93.55` con monto del documento `93.00` y desglose de `92.20` cumple la tolerancia del documento, pero el `PUT` respondería `CASH_MISMATCH`.
  - El exceso y la declaración de cambio (`CHANGE_REQUIRED`) siguen contra el monto del documento, como hoy.
- **Lista de preparación** (`delivery-readiness-card.tsx`): se mantienen los dos puntos de conciliación con su lógica actual. Solo cambia el texto si menciona «lo que se entrega» refiriéndose a `cash_amount`; debe quedar claro cuál es cuál.
- Sin efectivo, con reparto inválido y en la vista de solo lectura (`VIEWER`), nada cambia.

## Implementation plan

### Fase 1 — Word

1. `DeliveryDocumentBuilder`: constantes de imagen `300×160`. Actualizar `test_large_images_are_scaled_proportionally_to_fit_the_page` con la caja nueva.
2. Firmas al pie: `addSignatures()` escribe en `addFooter()`, se quita el salto previo y se ajustan `marginBottom` y `footerHeight`. Tests: el pie (`word/footer*.xml`) contiene `ENTREGA`, `RECIBE` y los nombres, y el cuerpo (`word/document.xml`) ya no, tanto con efectivo como con todo por transferencia.
3. «Efectivo bruto» → «Total» en el builder y en `DeliveryDocumentBuilderTest` / `DeliveryDocumentApiTest`. Test: el recibo con efectivo contiene `Total: $` y no contiene `Efectivo bruto`.
4. `make test` y `make pint ARGS="<archivos>"` pasan.

### Fase 2 — Pantalla (leer antes `frontend/AGENTS.md`)

5. `getCashCheck` en `utils.ts`: meta principal = monto del documento, comprobación de respaldo contra `cash_amount`. Tests con `cash_amount = 93.55` y monto del documento `93.00`, `93.50` y `94.00`, incluido el caso `92.20` de arriba.
6. `delivery-cash-breakdown.tsx`: «Debes entregar», la diferencia y el texto de ayuda usan `documentAmount`; se elimina o renombra la prop `cashToDeliverCents` si deja de usarse. `delivery-form.tsx` deja de pasarla si sobra. Revisar el texto de `delivery-readiness-card.tsx`.
7. `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build` pasan.

### Fase 3 — Verificación y documentación

8. Checkpoint en el navegador (escritorio y móvil) con un registro de retorno que deje `cash_amount` con centavos (p. ej. `93.55`): la guía cambia al elegir cada monto del documento. Generar y abrir tres `.docx`: todo en efectivo, mixto y todo por transferencia. Confirmar en los tres que la imagen se ve más chica, que las firmas quedan en la misma posición al fondo de la hoja 1 y que el recibo ocupa una sola hoja. Confirmar «Total» en los dos con efectivo. Registrar el resultado en `docs/frontend/verification-log.md`.
9. Actualizar `docs/document-generation.md` (imagen, firmas al pie, «Total», ejemplo de la línea 239) y `docs/frontend/features/deliveries.md` (guía del desglose). Marcar este SPEC como `Implemented` y actualizar las filas 8.12 y 8.13 de `docs/roadmap.md`.

## Acceptance criteria

- [x] Una imagen de `2000×1000` px se inserta escalada a `300×150` pt. Una de `1000×2000` px, a `80×160` pt. Una de `200×100` px conserva su tamaño.
- [x] En el recibo con efectivo y en el de todo por transferencia, `ENTREGA`, `RECIBE`, las líneas de firma y los nombres están en el pie de página y no en el cuerpo.
- [x] Los márgenes izquierdo, derecho y superior siguen en `1134` twips. El margen inferior reserva el espacio del pie y el cuerpo no se encima con las firmas.
- [x] Al abrir los tres `.docx` del checkpoint (todo en efectivo con cambio declarado, mixto y todo por transferencia), cada uno ocupa una hoja Carta y las firmas están en la misma posición al fondo.
- [x] El recibo con efectivo dice `Total: $X` con la suma del desglose y no contiene `Efectivo bruto`. «Importe de entrega» y «Cambio que dará el cliente» no cambian.
- [x] El recibo de todo por transferencia no tiene la línea «Total», igual que hoy no tiene «Efectivo bruto».
- [x] Con `cash_amount = 93.55` y monto del documento `94.00`, la guía muestra «Debes entregar $94.00». Con `93.00`, muestra `$93.00`.
- [x] Con monto del documento `94.00` y desglose de `92.50`, el aviso dice «Faltan $1.50 en efectivo para cubrir $94.00».
- [x] Con `cash_amount = 93.55`, monto del documento `93.00` y desglose de `92.20`, la pantalla avisa del faltante contra `cash_amount` y no permite guardar, igual que el `PUT`.
- [x] Sin efectivo, con reparto inválido y en solo lectura, la pantalla se ve igual que antes.
- [x] La base de datos, los modelos y el contrato HTTP no cambian (sin migraciones ni cambios en `docs/backend/api-contract.md`).
- [x] La suite backend pasa con `make test` y `pint` no reporta cambios en los archivos tocados.
- [x] `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build` pasan.
- [x] `docs/frontend/verification-log.md` registra el checkpoint y los tres `.docx`.

## Decisions

- **Sí:** caja de imagen de `300×160 pt`. Decisión del usuario. Reduce alrededor de 30% y deja espacio para el pie con firmas.
- **Sí:** firmas en el pie de página de Word en todos los recibos. El usuario pidió la misma posición en todos sin romper los márgenes. El pie es la única forma estable de fijarlas al fondo.
- **No:** dejar las firmas en el cuerpo con un espacio en blanco calculado. Depende de la altura de la imagen y de cómo dibuje Word la página.
- **No:** firmas al pie solo en el recibo de solo transferencia. El usuario quiere la misma posición en todos.
- **Sí:** subir el margen inferior en lugar de reducir los demás. Los márgenes laterales y superior se quedan como están.
- **Sí:** «Total» solo en el Word. Decisión del usuario. La pantalla conserva sus textos.
- **Sí:** el monto del documento como meta del desglose, solo en pantalla. Decisión del usuario. El backend ya concilia el Word contra ese monto, y el `PUT` tolera `$1.00` abajo de `cash_amount`, así que no hace falta guardar el monto ni tocar el esquema.
- **No:** guardar `document_return_amount` en `deliveries`. Rompe el contrato de SPEC 14 (es un valor de la solicitud) y agrega columna e historial sin necesidad.
- **Sí:** conservar en pantalla la comprobación contra `cash_amount`. Sin ella, con el monto del documento redondeado hacia abajo, la guía diría «Cuadra» y el `PUT` respondería `CASH_MISMATCH`.
- **No:** cambiar la cabecera «Efectivo a entregar». Sigue siendo el neto del reparto de SPEC 28.

## Risks

| Risk | Mitigation |
| --- | --- |
| El recibo con efectivo pasa a dos hojas y las firmas salen repetidas en el pie de ambas. | Imagen más chica y criterio de una sola hoja, verificado al abrir el `.docx` de todo en efectivo con cambio declarado (el caso más largo). Si no cabe, se ajustan `marginBottom` y `footerHeight` dentro de lo que dice el SPEC. |
| El pie con firmas se encima con el cuerpo en algún visor (LibreOffice o Word). | El margen inferior reserva la altura del pie. El checkpoint abre los tres `.docx`. |
| La guía dice «Cuadra» contra el monto del documento y el guardado falla contra `cash_amount`. | Comprobación de respaldo en `getCashCheck` y un test con el caso `93.55 / 93.00 / 92.20`. |
| Algún test o documento busca el texto «Efectivo bruto» del Word. | Se actualizan `DeliveryDocumentBuilderTest`, `DeliveryDocumentApiTest` y `docs/document-generation.md` en el mismo cambio. |
| Reconstruir la base de desarrollo por error durante los tests. | Usar solo `make test` (`DB_DATABASE=tpvs_test`). |

## What is **not** in this spec

- Cambios de backend a las reglas de efectivo o guardar el monto del documento.
- Cambiar textos de la pantalla o de la vista de solo lectura.
- Cambios a la cabecera de montos.
- Otros cambios al Word fuera de la imagen, las firmas y «Total».
- Folio, número de página o logotipo en el pie o el encabezado.
- Reportes, Excel y dashboard.

Cada uno de estos, si llega, va en su propio SPEC.
