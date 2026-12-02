# SPEC 32 — Nuevo formato del recibo de entrega (Word)

> **Status:** Implemented
> **Depends on:** SPEC 12, SPEC 14, SPEC 28, SPEC 29
> **Date:** 2026-12-02
> **Objective:** Rehacer la maquetación del recibo de entrega en Word para que siga el formato de `docs/design/templates/DeliveryReceipt.pdf`, sin cambiar sus datos ni sus reglas.

## Why this spec exists

El recibo de Word (SPEC 12, 28 y 29) sigue el formato heredado de la oficina: texto corrido, tablas con bordes negros y totales como líneas sueltas. El usuario diseñó un formato nuevo (`recibo-entrega.pdf`). Agrega un título, secciones con encabezado, un panel para la imagen y tarjetas de totales. También resalta las denominaciones que sí se entregan.

Los datos del recibo no cambian: la frase con transferencia + importe de entrega, la tabla de reparto, el desglose, el importe de entrega y el cambio del cliente. Este SPEC cambia la presentación. Hay dos cambios visibles de contenido: el recibo de todo por transferencia vuelve a mostrar el desglose, en ceros, y la tabla de reparto agrega la columna SOLICITADO con un dato que ya se guarda (`requested_cash_amount`) y una fila TOTAL con la suma de transferencia y efectivo.

Ejemplo de referencia del PDF: transferencia `2,600.00` + importe de entrega `2,614.00` = `$5,214.00`. Efectivo neto `2,614.91` (`0.80% · $21.09`). Desglose `$2,700.00` (5 × `$500` + 1 × `$200`). Cambio `$86.00`.

## Scope

**In:**

- Mover `recibo-entrega.pdf` (raíz del repo, sin versionar) a `docs/design/templates/DeliveryReceipt.pdf` y registrarlo en `docs/design/README.md`.
- Tipografía Calibri en todo el recibo (antes Arial).
- Encabezado nuevo: título «RECIBO DE ENTREGA», subtítulo «Uso de terminal bancaria», fecha «Martes 01 de diciembre de 2026», «Guadalajara, Jalisco» y una línea negra gruesa debajo.
- Frase inicial con nombre, monto e importe en letra, y semana en negritas, con punto final.
- Imagen dentro de un panel gris a todo el ancho.
- Sección «FORMA DE ENTREGA»: título de sección y tabla de reparto con estilo nuevo y una columna nueva, SOLICITADO, con la base de cada fila, y una fila TOTAL con la suma de las dos filas. Las demás columnas no cambian.
- Sección «DESGLOSE DE EFECTIVO» a dos columnas: a la izquierda la tabla de denominaciones (`$1,000` … `$0.50`, filas con cantidad resaltadas) y a la derecha las tarjetas «Total en efectivo», «IMPORTE DE ENTREGA» y «Cambio que dará el cliente».
- Recibo de todo por transferencia: la sección «DESGLOSE DE EFECTIVO» aparece en ceros (antes se omitía).
- Firmas en el pie de página con formato nuevo: línea continua, etiqueta y nombre. Debajo de RECIBE, el nombre capturado o «Nombre y firma» si `received_by_name` está vacío.
- `SpanishDateFormatter`: formato de fecha nuevo para el encabezado.
- Actualizar `DeliveryDocumentBuilderTest`, `DeliveryDocumentApiTest` y `SpanishDateFormatterTest`.
- Actualizar `docs/document-generation.md`, `docs/frontend/features/deliveries.md` (línea del contenido del Word), `docs/design/README.md`, `docs/roadmap.md` y `docs/frontend/verification-log.md`.

**Out of scope (for future specs):**

- Cambios a datos, cálculos o reglas: frase, reparto, importe de entrega, conciliación, cambio del cliente, elegibilidad, razones de bloqueo e historial.
- Cambios a la base de datos, modelos, contrato HTTP o nombre del archivo `.docx`.
- Cambios en la pantalla de entrega o en la vista de solo lectura.
- Exportar el recibo a PDF desde el sistema.
- Plantilla `.docx` editable en lugar de `DeliveryDocumentBuilder`.
- Esquinas redondeadas, logotipo, folio o número de página.
- Cambiar el tamaño de la caja de la imagen (sigue en `300×160 pt`, SPEC 29).
- Reportes, Excel y dashboard.

## Data model

No hay datos nuevos. No cambian la base de datos, los modelos, `DeliveryResource` ni el contrato HTTP.

La única API interna nueva es un formato de fecha en `App\Domain\Documents\SpanishDateFormatter`:

```php
public function longDate(CarbonInterface $date): string;
// 2026-12-01 => "Martes 01 de diciembre de 2026"
// 2026-07-08 => "Miércoles 08 de julio de 2026"
```

Día de la semana con mayúscula inicial y acentos, día con dos dígitos y mes en minúsculas. `heading()` solo lo usa el builder. Se elimina junto con sus tests y lo sustituye `longDate()`. `weekRange()` no cambia, sigue en mayúsculas.

## Word

`App\Domain\Documents\DeliveryDocumentBuilder`. La referencia visual es `docs/design/templates/DeliveryReceipt.pdf`. Los tamaños y colores de abajo son valores de partida: se ajustan en la revisión visual mientras se cumpla el criterio de una hoja.

### Página y estilos base

- Hoja Carta. Márgenes de SPEC 29: `1134` twips izquierdo, derecho y superior, `marginBottom = 2835`, `footerHeight = 1134`.
- `FONT = 'Calibri'`, cuerpo `11` pt. Tablas `9.5` pt. Encabezados de tabla y títulos de sección en `8.5`–`10` pt, negritas y mayúsculas.
- Paleta (hex sin `#`):

| Uso | Color |
| --- | --- |
| Texto | `000000` |
| Texto secundario (subtítulo, ciudad, filas en `0`, «Nombre y firma») | `808080` |
| Fondo del panel de la imagen | `F2F2F2` |
| Fondo del encabezado de tabla, de filas con cantidad y de la tarjeta de cambio | `E6E6E6` |
| Bordes delgados (panel, separadores de fila, tarjeta de total) | `BFBFBF` |
| Barra lateral de los títulos de sección | `595959` |

- Sin esquinas redondeadas: los paneles y las tarjetas son celdas de tabla con fondo y borde.

### 1. Encabezado

Una tabla de maquetación de dos columnas, sin bordes, a todo el ancho:

- Izquierda: «RECIBO DE ENTREGA» (`20` pt, negritas) y debajo «Uso de terminal bancaria» (`11` pt, gris).
- Derecha, alineado a la derecha: `longDate(delivery_date)` (`11` pt, negritas) y debajo «Guadalajara, Jalisco» (gris). El texto de la ciudad es fijo.
- Debajo, una línea negra de `2¼ pt` a todo el ancho, como borde inferior de la tabla o del párrafo siguiente.

Desaparece la línea `MIÉRCOLES 08 DE JULIO DE 2026, GUADALAJARA, JALISCO.`

### 2. Frase

Un párrafo justificado con runs (`TextRun`):

> Mediante la presente hago constar que recibí por parte del **C. {DELIVERED_BY_NAME}**, la cantidad de **{monto} ({MONTO EN LETRA})** por concepto del uso de la terminal bancaria, correspondiente a la semana del **{weekRange}**.

El monto sigue siendo `transfer_amount + document_return_amount` (SPEC 28). El nombre sigue en mayúsculas. Se agrega el punto final.

### 3. Panel de la imagen

Una tabla de una celda a todo el ancho, con fondo `F2F2F2`, borde `BFBFBF` de `0.5` pt y relleno interno. La imagen va centrada adentro con la misma escala de SPEC 29: caja de `300×160 pt`, nunca se amplía y WebP se convierte a PNG.

### 4. Forma de entrega

- **Título de sección:** tabla de maquetación de dos columnas sin bordes. Izquierda: «FORMA DE ENTREGA» (negritas, mayúsculas, con borde izquierdo de `3` pt `595959` como barra). Derecha: «Mismos que se entregan de la siguiente manera:» (`9.5` pt, gris, alineado a la derecha).
- **Tabla de reparto** a todo el ancho, sin bordes verticales:
  - Encabezado `TIPO | SOLICITADO | COMISIÓN | RETORNO` con fondo `E6E6E6`, en negritas. TIPO va alineado a la izquierda; SOLICITADO, COMISIÓN y RETORNO a la derecha.
  - Filas separadas por un borde inferior `BFBFBF`. La columna RETORNO va en negritas.
  - Contenido: `Transferencia | transfer_amount | $0.00 | transfer_amount` y `Efectivo | requested_cash_amount | {cash_commission_percentage}% · {cash_commission} | cash_amount`.
  - SOLICITADO es la base de la fila antes de la comisión extra. En efectivo es `requested_cash_amount`, el «Efectivo solicitado» de la pantalla de entrega (SPEC 28), y se cumple `SOLICITADO − comisión = RETORNO`. En transferencia es `transfer_amount`, igual que su retorno, porque la transferencia no paga comisión extra.
  - Sin efectivo, la fila Efectivo queda `$0.00 | {porcentaje}% · $0.00 | $0.00`.
  - Fila final `TOTAL | transfer_amount + requested_cash_amount | cash_commission | transfer_amount + cash_amount`, con fondo `E6E6E6` y toda en negritas. En COMISIÓN va solo el monto, sin porcentaje. Cada columna es la suma de las dos filas: en el caso del PDF el RETORNO total es `$5,214.91`, no el `$5,214.00` de la frase, porque el importe de entrega redondea el efectivo.

### 5. Desglose de efectivo

Aparece **siempre**, con o sin efectivo.

- **Título de sección:** «DESGLOSE DE EFECTIVO» con el mismo estilo de barra lateral, sin texto a la derecha.
- **Tabla de maquetación** de dos columnas sin bordes: alrededor de `58%` para la tabla de denominaciones y `42%` para las tarjetas, con una columna vacía de separación.

**Tabla de denominaciones** (columna izquierda):

- Encabezado `DENOMINACIÓN | CANTIDAD | TOTAL` (con acento; antes `DENOMINACION`) con fondo `E6E6E6`, en negritas. DENOMINACIÓN va a la izquierda, CANTIDAD centrada y TOTAL a la derecha.
- Las 11 denominaciones oficiales, de mayor a menor, con formato de dinero: `$1,000`, `$500`, `$200`, `$100`, `$50`, `$20`, `$10`, `$5`, `$2`, `$1`, `$0.50`. Antes eran `1000` … `0.5`.
- Cantidad entera y total de la fila como dinero (`$2,500.00`).
- Una fila con cantidad `> 0` va en negritas, con texto negro y fondo `E6E6E6`. Una fila en `0` va en texto gris `808080`, sin negritas.
- Filas separadas por un borde inferior `BFBFBF`, sin bordes verticales. No hay fila de total en la tabla.

**Tarjetas** (columna derecha, apiladas con separación entre ellas):

| Tarjeta | Etiqueta | Monto | Estilo | Cuándo aparece |
| --- | --- | --- | --- | --- |
| Total en efectivo | «Total en efectivo» (`9.5` pt) | suma bruta del desglose | `16` pt negritas, a la derecha. Borde `0.5` pt `BFBFBF` | siempre |
| Importe de entrega | «IMPORTE DE ENTREGA» (negritas, mayúsculas) | `document_return_amount` | `24` pt negritas, a la derecha. Borde `1.5` pt negro | siempre |
| Cambio | «Cambio que dará el cliente» (`9.5` pt) | cambio calculado | `16` pt negritas, a la derecha. Fondo `E6E6E6`, sin borde | solo si hay cambio (la regla de SPEC 14 no cambia) |

- «Total en efectivo» sustituye a la línea `Total: $X` de SPEC 29.
- **Sin efectivo** (`cash_amount = 0.00`): el desglose de la `Delivery` está vacío por regla (SPEC 28). Las 11 filas salen en `0` / `$0.00`, en gris. «Total en efectivo» muestra `$0.00` e «IMPORTE DE ENTREGA» muestra `$0.00` (el único `document_return_amount` válido). No hay tarjeta de cambio.

### 6. Firmas (pie de página)

Siguen en `$section->addFooter()`, en todos los recibos (SPEC 29). El formato cambia:

- Una tabla de dos columnas centrada. Cada columna lleva una celda de firma de unos `4300` twips, con separación entre las dos.
- En cada celda, una línea continua: borde superior de `0.75` pt negro. Sustituye a `____________________`.
- Debajo de la línea, la etiqueta «ENTREGA» o «RECIBE» (negritas, `9.5` pt, centrada).
- Debajo de la etiqueta:
  - ENTREGA: `mb_strtoupper(delivered_by_name)` (`10` pt).
  - RECIBE: `mb_strtoupper(received_by_name)` si tiene texto después de `trim`. Si es `null` o está vacío: «Nombre y firma» (`10` pt, gris `808080`).
- Queda espacio en blanco arriba de la línea para firmar a mano (al menos `1.5` cm entre el cuerpo y la línea).

### Mockup de texto

```text
RECIBO DE ENTREGA                                Martes 01 de diciembre de 2026
Uso de terminal bancaria                                   Guadalajara, Jalisco
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━

Mediante la presente hago constar que recibí por parte del **C. TEST EDITOR**, la
cantidad de **$5,214.00 (CINCO MIL DOSCIENTOS CATORCE PESOS 00/100 M.N.)** por
concepto del uso de la terminal bancaria, correspondiente a la semana del
**16 DE NOVIEMBRE AL 22 DE NOVIEMBRE DE 2026**.

┌──────────────────────────────────────────────────────────────────────────────┐
│                               [ IMAGEN ]                                     │
└──────────────────────────────────────────────────────────────────────────────┘

▌FORMA DE ENTREGA                     Mismos que se entregan de la siguiente manera:
 TIPO                  SOLICITADO            COMISIÓN                RETORNO
 Transferencia          $2,600.00               $0.00          **$2,600.00**
 Efectivo               $2,636.00      0.80% · $21.09          **$2,614.91**
 **TOTAL**            **$5,236.00**          **$21.09**          **$5,214.91**

▌DESGLOSE DE EFECTIVO
 DENOMINACIÓN   CANTIDAD        TOTAL        ┌──────────────────────────────┐
 $1,000             0           $0.00        │ Total en efectivo            │
 **$500**         **5**   **$2,500.00**      │                  $2,700.00   │
 **$200**         **1**     **$200.00**      └──────────────────────────────┘
 $100               0           $0.00        ┏━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━┓
 …                                           ┃ IMPORTE DE ENTREGA           ┃
 $0.50              0           $0.00        ┃                  $2,614.00   ┃
                                             ┗━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━┛
                                             ░ Cambio que dará el cliente   ░
                                             ░                     $86.00   ░

          ____________________________           ____________________________
                     ENTREGA                                RECIBE
                   TEST EDITOR                           Nombre y firma
```

## Implementation plan

### Fase 1 — Referencia y base

1. Mover `recibo-entrega.pdf` (no está versionado, así que es un `mv` normal) a `docs/design/templates/DeliveryReceipt.pdf` y agregar en `docs/design/README.md` una sección «Documentos» con la fila «Recibo de entrega (Word) | `DeliveryReceipt.pdf` | SPEC 32».
2. `SpanishDateFormatter::longDate()` con tests (`2026-12-01` → `Martes 01 de diciembre de 2026`, los siete días y los doce meses, acentos en `Miércoles` y `Sábado`). Quitar `heading()` y sus tests. El builder usa `longDate()` en ese mismo commit para que nada quede roto.
3. Tests de `DeliveryDocumentBuilderTest`: cambiar el helper `tableRows($path, $index)` por uno que encuentre la tabla por el texto de su primera fila (`TIPO`, `DENOMINACIÓN`, `ENTREGA`), porque las tablas de maquetación cambian los índices. Sin cambios de comportamiento todavía.

### Fase 2 — Builder, sección por sección

Cada paso deja el recibo generable y actualiza sus asserts en `DeliveryDocumentBuilderTest` y `DeliveryDocumentApiTest`.

4. Calibri y encabezado (título, subtítulo, `longDate`, ciudad y línea gruesa). Tests: `word/styles.xml` declara Calibri. El texto contiene `RECIBO DE ENTREGA`, `Uso de terminal bancaria`, `Martes 01 de diciembre de 2026` y `Guadalajara, Jalisco`, y ya no contiene `GUADALAJARA, JALISCO.`
5. Frase con runs en negritas y punto final. Test: los runs con `<w:b/>` contienen `C. {NOMBRE}`, el monto con su importe en letra y el rango de la semana. La frase termina en `DE 2026.`
6. Panel de la imagen (tabla de una celda con fondo `F2F2F2`). Los tests de escala de imagen siguen pasando sin cambios.
7. Sección «FORMA DE ENTREGA»: título con barra y frase a la derecha, tabla con el estilo nuevo. Los asserts de contenido de SPEC 28 siguen iguales.
8. Sección «DESGLOSE DE EFECTIVO»: maquetación a dos columnas, tabla con `$1,000` … `$0.50`, filas con cantidad resaltadas y tarjetas. Tests: encabezado `DENOMINACIÓN`, etiquetas en orden, la fila `$500` en negritas con fondo `E6E6E6`, la fila `$1,000` sin negritas, `Total en efectivo` + `$920.00`, `IMPORTE DE ENTREGA` + `$900.50`, `Cambio que dará el cliente` + `$19.50` solo con cambio. Ya no hay `Total: $` ni `Importe de entrega: $`.
9. Sin efectivo: la sección aparece en ceros. Test (todo por transferencia `200.00`): la tabla tiene 11 filas en `0` / `$0.00`, `Total en efectivo` y `IMPORTE DE ENTREGA` en `$0.00`, y no aparece `Cambio que dará el cliente`. Se reemplazan los asserts de SPEC 28 que exigían que no hubiera `DENOMINACION` ni `Importe de entrega`.
10. Firmas: línea con borde de celda, etiqueta y nombre o «Nombre y firma». Tests en `word/footer*.xml`: con `received_by_name = null` y con `"   "` aparece `Nombre y firma`. Con `received_by_name = "Juan Perez"` aparece `JUAN PEREZ` y no `Nombre y firma`. Ya no hay `____`. Las firmas siguen fuera de `word/document.xml`.
11. `make test` y `make pint ARGS="<archivos>"` pasan.

### Fase 3 — Verificación y documentación

12. Checkpoint visual: generar y abrir en LibreOffice (y en Word si está disponible) cuatro `.docx`:
    - el caso del PDF (`2,600 / 2,614.91 / 0.80%`, desglose `$2,700`, cambio `$86`);
    - todo en efectivo sin cambio;
    - todo por transferencia;
    - nombre de quien recibe capturado.

    Compararlos con `DeliveryReceipt.pdf`. Ajustar tamaños, colores y espaciados si hace falta, siempre en una hoja Carta. Registrar el resultado en `docs/frontend/verification-log.md`.
13. Columna SOLICITADO en la tabla de reparto (agregada al SPEC durante la implementación, después del checkpoint del paso 12). Tests: encabezado `TIPO | SOLICITADO | COMISIÓN | RETORNO`; caso del PDF `Transferencia | $2,600.00 | $0.00 | $2,600.00` y `Efectivo | $2,636.00 | 0.80% · $21.09 | $2,614.91`; todo por transferencia `Efectivo | $0.00 | 10.00% · $0.00 | $0.00`. Solo RETORNO va en negritas. Repetir el render de los cuatro `.docx` en LibreOffice, confirmar que siguen en una hoja y agregar el resultado al registro del paso 12.
14. Fila TOTAL en la tabla de reparto (agregada al SPEC durante la implementación, después del paso 13). La suma se hace con `Money` (BCMath), sin floats. Tests: caso del PDF `TOTAL | $5,236.00 | $21.09 | $5,214.91`; todo por transferencia de `200.00` `TOTAL | $200.00 | $0.00 | $200.00`; la fila TOTAL tiene fondo `E6E6E6` y sus cuatro celdas en negritas. Repetir el render de los cuatro `.docx` en LibreOffice, confirmar que siguen en una hoja y agregar el resultado al registro del paso 12.
15. Actualizar `docs/document-generation.md`: contenido, mockup de «Office Format», tabla «Data Mapping», tabla de denominaciones, regla sin efectivo y la tipografía. Actualizar la línea del contenido del Word en `docs/frontend/features/deliveries.md`. Marcar este SPEC como `Implemented` y agregar `32` a la fila 8.13 de `docs/roadmap.md`.

## Acceptance criteria

- [x] `docs/design/templates/DeliveryReceipt.pdf` existe, está registrado en `docs/design/README.md` y `recibo-entrega.pdf` ya no está en la raíz.
- [x] `SpanishDateFormatter::longDate('2026-12-01')` devuelve `Martes 01 de diciembre de 2026` y `longDate('2026-07-08')` devuelve `Miércoles 08 de julio de 2026`. `heading()` ya no existe.
- [x] El `.docx` usa Calibri como fuente por defecto.
- [x] El recibo contiene `RECIBO DE ENTREGA`, `Uso de terminal bancaria`, la fecha con `longDate()` y `Guadalajara, Jalisco`. No contiene `GUADALAJARA, JALISCO.`
- [x] En la frase, `C. {NOMBRE}`, el monto con su importe en letra y el rango de la semana están en negritas. La frase termina con punto.
- [x] El monto de la frase sigue siendo transferencia + importe de entrega: `$5,214.00` en el caso del PDF y `$200.00` con todo por transferencia de `200.00`.
- [x] La imagen está dentro de una celda con fondo `F2F2F2` y conserva la escala de SPEC 29 (`2000×1000` px → `300×150` pt).
- [x] El recibo tiene los títulos `FORMA DE ENTREGA` y `DESGLOSE DE EFECTIVO`. La tabla de reparto conserva las filas y montos de SPEC 28.
- [x] La tabla de reparto tiene el encabezado `TIPO | SOLICITADO | COMISIÓN | RETORNO`. En el caso del PDF, la fila Efectivo muestra `$2,636.00 | 0.80% · $21.09 | $2,614.91` y la fila Transferencia `$2,600.00 | $0.00 | $2,600.00`.
- [x] La tabla de reparto termina con la fila `TOTAL`, con fondo `E6E6E6` y en negritas: `$5,236.00 | $21.09 | $5,214.91` en el caso del PDF y `$200.00 | $0.00 | $200.00` con todo por transferencia de `200.00`.
- [x] La tabla de denominaciones tiene el encabezado `DENOMINACIÓN | CANTIDAD | TOTAL` y las etiquetas `$1,000`, `$500`, `$200`, `$100`, `$50`, `$20`, `$10`, `$5`, `$2`, `$1`, `$0.50`, en ese orden.
- [x] Las filas con cantidad `> 0` van en negritas con fondo `E6E6E6`. Las filas en `0` no van en negritas.
- [x] Con efectivo y cambio declarado, el recibo muestra `Total en efectivo`, `IMPORTE DE ENTREGA` y `Cambio que dará el cliente` con sus montos. Sin cambio, no aparece la tarjeta de cambio.
- [x] El recibo ya no contiene `Total: $`, `Importe de entrega: $`, `DENOMINACION` (sin acento) ni `____`.
- [x] Con todo por transferencia, la sección `DESGLOSE DE EFECTIVO` aparece con las 11 filas en `0` / `$0.00`, `Total en efectivo $0.00` e `IMPORTE DE ENTREGA $0.00`, sin tarjeta de cambio.
- [x] Las firmas están en el pie de página y no en el cuerpo, con y sin efectivo.
- [x] Con `received_by_name` `null` o en blanco, debajo de `RECIBE` dice `Nombre y firma`. Con un nombre capturado, aparece el nombre en mayúsculas y no `Nombre y firma`.
- [x] Los cuatro `.docx` del checkpoint ocupan una sola hoja Carta en LibreOffice, con las firmas al fondo, y se parecen a `DeliveryReceipt.pdf` (salvo las esquinas redondeadas).
- [x] La base de datos, los modelos, el contrato HTTP, el nombre del archivo, la elegibilidad, los bloqueos y el historial no cambian. No hay migraciones ni cambios en `docs/backend/api-contract.md`.
- [x] La pantalla de entrega no cambia (sin cambios en `frontend/`).
- [x] La suite backend pasa con `make test` y `pint` no reporta cambios en los archivos tocados.
- [x] `docs/frontend/verification-log.md` registra el checkpoint con los cuatro `.docx`.

## Decisions

- **Sí:** solo cambia la maquetación del Word. Datos, reglas, API y pantalla se quedan igual. El PDF del usuario usa los mismos datos que el recibo actual.
- **Sí:** Calibri. Decisión del usuario. Se parece al PDF, viene con Office y LibreOffice la sustituye por Carlito, que tiene las mismas métricas.
- **No:** Lato. Es idéntica al PDF, pero no viene en Windows/Office y su sustitución podría pasar el recibo a dos hojas.
- **Sí:** paneles y tarjetas con esquinas rectas (celdas de tabla con fondo y borde). Decisión del usuario. Es estable en Word y LibreOffice, y se puede testear en el XML.
- **No:** formas de dibujo con esquinas redondeadas. Son frágiles en PHPWord y LibreOffice.
- **Sí:** desglose y tarjetas a dos columnas con tablas de maquetación sin bordes. Decisión del usuario. Es como el PDF y ahorra alto para caber en una hoja.
- **Sí:** «Nombre y firma» en gris debajo de RECIBE cuando `received_by_name` está vacío. Con nombre se imprime el nombre. Decisión del usuario.
- **Sí:** el recibo de todo por transferencia muestra «DESGLOSE DE EFECTIVO» en ceros. Decisión del usuario: todas las hojas tienen la misma estructura. Sustituye la decisión de SPEC 28 de omitir el desglose en el Word. La regla del `PUT` (desglose vacío sin efectivo) no cambia.
- **No:** tarjeta de cambio sin efectivo. Sin efectivo no puede haber cambio.
- **Sí:** «Total en efectivo» en lugar de «Total» (SPEC 29). Es el texto del PDF.
- **Sí:** columna SOLICITADO en la tabla de reparto, con la base antes de la comisión extra. Decisión del usuario el 2026-12-02, durante la implementación: deja ver de dónde sale el retorno en efectivo (`2,636.00 − 0.80% · 21.09 = 2,614.91`). El nombre coincide con «Efectivo solicitado» de la pantalla de entrega. No es un dato nuevo: `requested_cash_amount` ya se guarda (SPEC 28).
- **Sí:** fila TOTAL en la tabla de reparto, con la suma de cada columna. Decisión del usuario el 2026-12-02, durante la implementación. El RETORNO total es la suma real de la columna (`$5,214.91` en el caso del PDF) aunque difiera de la frase (`$5,214.00`), que usa el importe de entrega redondeado.
- **No:** poner en el RETORNO total transferencia + importe de entrega. Cuadraría con la frase, pero ya no sería la suma de la columna.
- **No:** poner la base dentro de la celda de comisión (`$2,636.00 − 0.80% · $21.09`). Mezcla tres datos en una celda y se aleja más del PDF.
- **Sí:** denominaciones con formato de dinero (`$1,000`, `$0.50`). Es el formato del PDF y quita la ambigüedad de `0.5`.
- **Sí:** se elimina `SpanishDateFormatter::heading()`. Su único uso era el encabezado viejo. No conviene dejar código muerto.
- **Sí:** la caja de la imagen se queda en `300×160 pt`. En el PDF la imagen mide más o menos eso, y SPEC 29 la fijó para caber en una hoja.
- **Sí:** el PDF se versiona en `docs/design/templates/DeliveryReceipt.pdf`. Decisión del usuario. Queda como referencia, igual que las plantillas de pantalla.
- **No:** generar PDF desde el sistema o usar una plantilla `.docx` editable. Son cambios de arquitectura que no pidió el usuario.

## Risks

| Risk | Mitigation |
| --- | --- |
| El recibo con efectivo y cambio (el caso más largo) pasa a dos hojas y las firmas del pie se repiten. | La columna de tarjetas va al lado del desglose y no debajo. Tamaños de partida ajustables. Criterio de una hoja verificado con el caso del PDF. |
| Calibri no está instalada en el servidor o en la máquina que abre el `.docx`. | El `.docx` no incrusta la fuente: la usa quien lo abre. Office trae Calibri y LibreOffice usa Carlito, con las mismas métricas. El checkpoint se hace en LibreOffice. |
| Las tablas de maquetación cambian los índices y rompen `tableRows($path, $index)` en los tests. | Paso 3: el helper encuentra la tabla por el texto de su primera fila antes de tocar la maquetación. |
| LibreOffice y Word dibujan distinto los bordes y los fondos de celda (anchos, rellenos). | Solo se usan bordes y sombreados de celda simples. El checkpoint abre los `.docx` en LibreOffice y, si se puede, en Word. |
| Algún test o documento busca los textos viejos (`Total: $`, `Importe de entrega: $`, `DENOMINACION`, `GUADALAJARA, JALISCO.`). | Se actualizan `DeliveryDocumentBuilderTest`, `DeliveryDocumentApiTest`, `SpanishDateFormatterTest`, `docs/document-generation.md` y `docs/frontend/features/deliveries.md` en el mismo cambio. |
| Reconstruir la base de desarrollo por error durante los tests. | Usar solo `make test` (`DB_DATABASE=tpvs_test`). |

## What is **not** in this spec

- Cambios a datos, cálculos, reglas, API, base de datos o historial de la entrega.
- Cambios en la pantalla de entrega o en la vista de solo lectura.
- Exportar a PDF o usar una plantilla `.docx` editable.
- Esquinas redondeadas, logotipo, folio o número de página.
- Cambiar el tamaño de la imagen.
- Reportes, Excel y dashboard.

Cada uno de estos, si llega, va en su propio SPEC.
