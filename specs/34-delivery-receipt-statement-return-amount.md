# SPEC 34 — Monto de la frase del recibo: retorno total con centavos

> **Status:** Implemented
> **Depends on:** SPEC 28, SPEC 29, SPEC 32
> **Date:** 2026-12-03
> **Objective:** Que la frase «Mediante la presente hago constar…» del recibo de entrega muestre el retorno total (transferencia + efectivo neto) con sus centavos en número y en letra, en lugar de transferencia + importe de entrega.

## Why this spec exists

SPEC 28 definió el monto de la frase como `transfer_amount + document_return_amount`. El importe de entrega es el monto redondeado que se eligió en el desglose (SPEC 29). Por eso la frase casi siempre dice `00/100 M.N.` y no coincide con el retorno real.

Ejemplo del usuario: el retorno final es `26,700.21` y en el desglose se eligió `26,701.00`. La frase debe decir `$26,700.21 (VEINTISÉIS MIL SETECIENTOS PESOS 21/100 M.N.)`, no `$26,701.00 (… 00/100 M.N.)`.

`MoneyToWordsService` ya escribe los centavos (`… PESOS 56/100 M.N.`). Solo se ven en `00` porque el monto que recibe está redondeado. Al cambiar el monto, los centavos aparecen sin tocar el servicio.

Ejemplo del PDF de diseño (SPEC 32): transferencia `2,600.00` + efectivo neto `2,614.91` = `$5,214.91`. Hoy la frase dice `$5,214.00`.

## Scope

**In:**

- En `DeliveryDocumentBuilder`, el monto de la frase pasa a ser `transfer_amount + cash_amount`. Es el mismo valor que la celda RETORNO de la fila TOTAL de la tabla de reparto (SPEC 32). La suma se hace con `Money` (BCMath).
- El monto en letra usa ese mismo valor. Los centavos salen con el formato actual `{CC}/100 M.N.`
- Actualizar `DeliveryDocumentBuilderTest` y `DeliveryDocumentApiTest` en los asserts de la frase.
- Actualizar `docs/document-generation.md` (mockup «Office Format», «Data Mapping» y la regla del monto en letra), `docs/roadmap.md` (fila 8.13) y `docs/frontend/verification-log.md`.

**Out of scope (for future specs):**

- Cambios a `MoneyToWordsService` o al formato del monto en letra (no se agrega «CON» ni otra palabra).
- Cambios en la tabla de reparto, el desglose, las tarjetas «Total en efectivo», «IMPORTE DE ENTREGA» y «Cambio que dará el cliente», la conciliación o la elegibilidad.
- Guardar los `.docx` generados o conservar el monto anterior en recibos viejos. El Word se genera al descargarlo, así que un recibo anterior que se vuelva a descargar mostrará el monto nuevo. El usuario lo aceptó.
- Cambios en la base de datos, modelos, contrato HTTP, pantalla de entrega o `frontend/`.
- Versionado del proyecto (tags, CHANGELOG). Se trató aparte, sin SPEC.

## Data model

No hay datos nuevos. No cambian la base de datos, los modelos, `DeliveryResource` ni el contrato HTTP. `document_return_amount` se sigue recibiendo en la petición. Lo usan el desglose, la tarjeta «IMPORTE DE ENTREGA» y la conciliación, pero ya no la frase.

Cambio en `App\Domain\Documents\DeliveryDocumentBuilder::build()`:

```php
// Antes (SPEC 28): transferencia + importe de entrega redondeado.
$receivedAmount = Money::fromDecimal($split->transferAmount)
    ->add(Money::fromDecimal($documentReturnAmount))
    ->toDecimal();

// Ahora (SPEC 34): transferencia + efectivo neto = RETORNO de la fila TOTAL.
$receivedAmount = Money::fromDecimal($split->transferAmount)
    ->add(Money::fromDecimal($split->cashAmount))
    ->toDecimal();
```

Si la fila TOTAL de `addReturnSplitTable()` ya calcula esa suma, la frase y la tabla usan el mismo valor calculado una sola vez, para que no puedan diferir.

**Implementado:** `compose()` calcula `$returnTotal = $this->sum($split->transferAmount, (string) $delivery->cash_amount)` una sola vez y lo pasa a `addStatement()` y a `addReturnSplitTable()`. Se usa `$delivery->cash_amount`, no `$split->cashAmount`, porque la fila TOTAL ya usaba ese valor; así la frase y la tabla leen exactamente el mismo dato.

| Caso | Transferencia | Efectivo neto | Importe de entrega | Frase antes | Frase ahora |
| --- | --- | --- | --- | --- | --- |
| PDF de diseño | `2,600.00` | `2,614.91` | `2,614.00` | `$5,214.00 (… 00/100 M.N.)` | `$5,214.91 (CINCO MIL DOSCIENTOS CATORCE PESOS 91/100 M.N.)` |
| Mixto 200 / 100 / 10% | `100.00` | `90.00` | `90.00` | `$190.00` | `$190.00` (sin cambio) |
| Todo por transferencia | `200.00` | `0.00` | `0.00` | `$200.00` | `$200.00` (sin cambio) |
| Ejemplo del usuario | — | — | `26,701.00` | `$26,701.00 (… 00/100 M.N.)` | `$26,700.21 (VEINTISÉIS MIL SETECIENTOS PESOS 21/100 M.N.)` |

## Implementation plan

1. En `DeliveryDocumentBuilderTest`, cambiar los asserts de la frase al resultado esperado. Caso del PDF: `la cantidad de $5,214.91 (CINCO MIL DOSCIENTOS CATORCE PESOS 91/100 M.N.)`. Agregar un test con un importe de entrega distinto del retorno. Ejemplo: efectivo neto `900.21`, importe de entrega `901.00`. La frase dice `$900.21 (NOVECIENTOS PESOS 21/100 M.N.)` y no contiene `$901.00 (`. La tarjeta «IMPORTE DE ENTREGA» sigue mostrando `$901.00`. Revisar los casos donde el importe de entrega y el efectivo neto ya difieren (por ejemplo, el de `$900.50`) y ajustarlos a la regla nueva. Los tests fallan.
2. En `DeliveryDocumentBuilder::build()`, calcular `$receivedAmount` como `transferAmount + cashAmount`. Si la fila TOTAL ya hace esa suma, compartir el valor. Actualizar el comentario `// What the customer receives…` para que cite SPEC 34. Los tests del paso 1 pasan.
3. Ajustar en `DeliveryDocumentApiTest` los asserts de la frase que cambien (líneas con `la cantidad de` / `PESOS …/100 M.N.`).
4. `make test` y `make pint ARGS="<archivos tocados>"` pasan.
5. Checkpoint: generar el `.docx` del caso del PDF y uno con centavos distintos de `00`, abrirlos en LibreOffice y confirmar que la frase coincide con el RETORNO de la fila TOTAL y que el recibo sigue en una hoja. Registrar el resultado en `docs/frontend/verification-log.md`.
6. Documentación: en `docs/document-generation.md`, cambiar el mockup «Office Format» (`$5,214.91 (… 91/100 M.N.)`), la fila de la frase en «Data Mapping» y la regla de la línea 318 (`transfer_amount + cash_amount`). Agregar `34` a la fila 8.13 de `docs/roadmap.md` y marcar este SPEC como `Implemented`. Durante la implementación también se actualizó la regla en `docs/business-rules.md` (sección de la entrega), que describía el monto anterior.

## Acceptance criteria

- [x] En el caso del PDF (transferencia `2,600.00`, efectivo neto `2,614.91`, importe de entrega `2,614.00`), la frase dice `la cantidad de $5,214.91 (CINCO MIL DOSCIENTOS CATORCE PESOS 91/100 M.N.)`.
- [x] El monto de la frase es igual a la celda RETORNO de la fila TOTAL de la tabla de reparto en todos los tests del builder.
- [x] Con un importe de entrega distinto del efectivo neto (`901.00` contra `900.21`), la frase usa `900.21` y la tarjeta «IMPORTE DE ENTREGA» muestra `$901.00`.
- [x] Todo por transferencia de `200.00`: la frase sigue diciendo `$200.00 (DOSCIENTOS PESOS 00/100 M.N.)`.
- [x] Los centavos del monto en letra coinciden con los del monto en número (`.91` → `91/100 M.N.`).
- [x] `MoneyToWordsService` y `MoneyToWordsServiceTest` no cambian.
- [x] La tabla de reparto, el desglose, las tarjetas, la conciliación, la base de datos, el contrato HTTP y `frontend/` no cambian.
- [x] La suma se hace con `Money`, sin floats.
- [x] La suite backend pasa con `make test` y `pint` no reporta cambios en los archivos tocados.
- [x] `docs/document-generation.md` describe el monto nuevo y `docs/frontend/verification-log.md` registra el checkpoint.

## Decisions

- **Sí:** el monto de la frase es el retorno total, `transfer_amount + cash_amount`, igual a la celda RETORNO de la fila TOTAL. La frase y la tabla dicen lo mismo.
- **No:** `prepared_return_amount` (columna SOLICITADO del TOTAL, `$5,236.00` en el PDF). Ese valor no descuenta la comisión del efectivo, así que no es lo que se recibe.
- **No:** seguir usando el importe de entrega. Es un monto redondeado para el desglose, no el retorno, y por eso los centavos siempre salían en `00`.
- **Sí:** se conserva el formato `… PESOS {CC}/100 M.N.`, que ya coincide con el ejemplo del usuario. No se agrega «CON».
- **Sí:** los recibos anteriores muestran el monto nuevo al descargarlos otra vez. El Word se genera al descargarlo y no se guarda (SPEC 12), igual que en SPEC 28, 29 y 32.
- **No:** incluir el versionado del proyecto en este SPEC. Es otro tema y se trató solo como guía.

## Risks

- **Diferencia visible entre la frase y «IMPORTE DE ENTREGA».** Cuando el desglose se redondea, la frase (`$26,700.21`) y la tarjeta (`$26,701.00`) muestran montos distintos en el mismo recibo. Es intencional: la frase dice el retorno y la tarjeta el efectivo que se entrega. El checkpoint debe confirmar que se entiende al leerlo.
