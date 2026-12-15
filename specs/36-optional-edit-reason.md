# SPEC 36 — Motivo de edición opcional, barra de guardado compacta e historial colapsado

> **Status:** Implemented
> **Depends on:** SPEC 09, SPEC 10, SPEC 21, SPEC 31
> **Date:** 2026-12-15
> **Objective:** Editar un registro sin que se exija motivo ni estorben elementos en pantalla, con una barra de guardado compacta y el historial colapsado.

## Why this spec exists

En el uso diario el motivo obligatorio no aporta información y frena cada corrección. La barra de guardado es alta porque lleva dentro el cuadro del motivo y tapa campos mientras se edita.

Este SPEC **revierte dos decisiones**: la regla «Every modification must include a reason» (`docs/business-rules.md` §4) y la exclusión de SPEC 31 de hacer opcional el motivo en las correcciones. El historial sigue guardando quién, cuándo, qué acción y qué campos cambiaron.

## Scope

**In:**

- `PUT /api/records/{record}` acepta `reason` ausente, `null` o en blanco, tanto en `NEEDS_REVIEW` como al reabrir un `CONFIRMED`. Con valor, se recorta y admite máximo 2000 caracteres.
- Sin motivo, el evento de historial guarda `reason = ''` y el panel no muestra la línea «Motivo:».
- La barra de guardado sigue a la pantalla, como la de la entrega (`delivery-action-bar.tsx`), pero solo lleva el contador de cambios, «Descartar» y «Guardar corrección».
- El campo «Motivo (opcional)» sale de la barra y queda al final del formulario de edición, como un campo compacto de una sola línea visible que se puede agrandar.
- La barra mantiene su comportamiento actual: aparece solo cuando hay cambios sin guardar.
- El panel «Historial de cambios» empieza colapsado en el detalle del registro y se abre con un clic.
- Textos, pruebas y documentación que hoy dicen que el motivo de edición es obligatorio.

**Out of scope (for future specs):**

- El motivo de cancelación sigue obligatorio. Cancelar se reemplaza por eliminar en SPEC 37.
- Borrado físico de registros, retiro de `CANCELED`, purga de registros en `ERROR` y orden por prioridad de estado (SPEC 37).
- La barra de acciones de la entrega (`delivery-action-bar.tsx`), que sigue flotante.
- Cambiar qué se audita, las acciones del historial o los motivos fijos.
- Recordar si el historial quedó abierto.

## Data model

No hay tablas ni migraciones. `history_events.reason` sigue siendo `text NOT NULL`; la cadena vacía significa «sin motivo».

Contrato de `PUT /api/records/{record}`:

| Campo | Antes | Después |
| --- | --- | --- |
| `reason` | `required`, `string`, `max:2000` | `nullable`, `string`, `max:2000` |

Los middlewares globales de Laravel recortan el texto y convierten `""` en `null`. `UpdateRecord` convierte `null` o ausente en `''` antes de llamar a `RecordHistoryService::writeEvent`.

## Implementation plan

1. **Backend.** Cambiar la regla de `reason` en `UpdateRecordRequest` a `nullable` y pasar `$validated['reason'] ?? ''` en `UpdateRecord`. Ajustar `backend/tests/Feature/Records/UpdateRecordTest.php` y `backend/tests/Unit/Records/UpdateRecordTest.php`: guardar sin motivo y en blanco responde `200`, y más de 2000 caracteres responde `422`.
2. **Frontend, motivo opcional.** Quitar el mínimo de `reason` en `updateManualRecordFormSchema` y su tipo de entrada en `types.ts` si lo exige. `getSaveBarState` (`utils/capture.ts`) deja de mirar el motivo. `manual-record-form.tsx` quita la validación «El motivo de la edición es obligatorio» y ajusta los textos de `formIntro`. Un error `422` sobre `reason` se muestra como error del formulario. Actualizar `frontend/tests/records.test.ts` y `record-capture-utils.test.ts`.
3. **Frontend, barra compacta.** En `correction-save-bar.tsx`, dejar en la barra solo el contador y los dos botones, con las clases de posición, borde, relleno y sombra de `DeliveryActionBar` (`fixed` en móvil sobre `AppBottomNav`, `sticky` desde `md`). Ajustar o quitar el espaciador `h-44` para que la barra no tape el final del formulario. Mover el campo «Motivo (opcional)» a `manual-record-form.tsx`, al final de la columna del formulario, solo en modo edición, con los componentes y estilos existentes (`FormField`, `textareaControl`) y una altura de una línea.
4. **Frontend, historial colapsado.** En `record-history-panel.tsx`, la tarjeta muestra el título y un botón «Ver historial» / «Ocultar historial» con `aria-expanded` y `aria-controls`. La consulta del historial se hace solo al abrir. Actualizar `frontend/tests/record-history-panel.test.ts`.
5. **Documentación.** Actualizar `docs/business-rules.md` §4, `docs/data-model.md`, `docs/backend/api-contract.md`, `docs/backend/validation-authorization.md`, `docs/backend/domain-workflows.md` y `docs/frontend/features/records.md`.
6. **Cierre.** Actualizar `docs/roadmap.md` y añadir el checkpoint de navegador a `docs/frontend/verification-log.md`.

## Acceptance criteria

- [x] `PUT /api/records/{record}` sin `reason` responde `200` en un registro `NEEDS_REVIEW` y el evento queda con `reason = ''`.
- [x] El mismo guardado sin motivo sobre un `CONFIRMED` lo reabre a `NEEDS_REVIEW` y escribe `record_reopened` con sus cambios.
- [x] Con motivo, el texto recortado se guarda y se ve en el historial.
- [x] Un motivo de más de 2000 caracteres responde `422`.
- [x] `POST /api/records/{record}/cancel` sin motivo sigue respondiendo `422`.
- [x] Un evento sin motivo no muestra la línea «Motivo:».
- [x] La barra contiene solo el contador, «Descartar» y «Guardar corrección», y se mueve con la pantalla como la de la entrega.
- [x] En escritorio (1280 px de ancho) la barra ocupa una sola franja.
- [x] En móvil (390 px de ancho) la barra queda sobre `AppBottomNav` y, al desplazarse al final, no tapa el campo del motivo.
- [x] Sin cambios la barra no se ve. Con un cambio y el motivo vacío, «Guardar corrección» está habilitado.
- [x] El historial aparece colapsado al cargar el detalle y no se hace la petición `/history` hasta abrirlo.
- [x] El botón del historial abre y cierra el panel, y su `aria-expanded` refleja el estado.
- [x] `make test`, Pint de los archivos modificados, `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build` pasan.

## Decisions

- **Sí: motivo opcional también al reabrir un `CONFIRMED`.** Elegido por el usuario. Una sola regla para toda edición.
- **No: motivo obligatorio solo para confirmados.** Descartado por el usuario.
- **Sí: sin motivo no se muestra nada.** Elegido por el usuario.
- **No: texto automático «Sin motivo especificado».** Añade ruido en cada evento.
- **Sí: guardar `''` en lugar de `NULL`.** Evita una migración y el panel ya oculta la cadena vacía.
- **Sí: barra que sigue a la pantalla, como la de la entrega, solo con los botones.** Elegido por el usuario: lo más compacta posible y con los estilos existentes.
- **No: todo quieto al final del formulario.** Se eligió primero y se descartó al revisar el spec: obliga a bajar en cada guardado.
- **No: columna lateral.** Descartada por el usuario.
- **Sí: el motivo queda al final del formulario.** Es opcional y era lo que hacía alta la barra.
- **Sí: historial colapsado.** Elegido por el usuario frente a fijarlo en la columna lateral.
- **No: barra visible sin cambios.** Ocuparía pantalla sin nada que guardar.
- **Sí: pedir el historial solo al abrirlo.** Evita una petición que casi nunca se mira.
- **No: tocar la cancelación.** Desaparece en SPEC 37.

## Risks

| Risk | Mitigation |
| --- | --- |
| Se pierde el «por qué» de reaperturas de registros confirmados. | El evento conserva usuario, fecha y valores anteriores y nuevos; el motivo se puede seguir escribiendo. |
| La barra sigue tapando una franja del formulario, más alta en móvil. | Solo lleva contador y botones; el espaciador deja visible el final del formulario. |

## What is **not** in this spec

- Eliminar registros ni cambiar estados (SPEC 37).
- Motivo de cancelación opcional.
- Cambios en la barra de la entrega.
