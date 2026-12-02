# SPEC 31 — Historial agrupado por evento

> **Status:** Implemented
> **Depends on:** SPEC 10, SPEC 11, SPEC 12, SPEC 25, SPEC 30
> **Date:** 2026-12-01
> **Objective:** Guardar y mostrar el historial de registros y entregas como un evento por acción humana (usuario, motivo, fecha y tipo una sola vez) con su lista de cambios por campo, en lugar de una fila suelta por campo.

## Why this spec exists

Hoy `RecordHistoryService::writeFieldChanges` y `DeliveryHistoryService::writeFieldChanges` escriben una fila de `histories` por campo cambiado. Cada fila repite el usuario, el motivo y la fecha. Un solo guardado genera muchas entradas sueltas en el panel «Historial de cambios»:

- La primera revisión de un registro de imagen corrige casi todo lo que leyó la IA. Desde SPEC 30, `/records/new` lleva directo a esa edición. El resultado es una lista larga de entradas con el mismo motivo (`UpdateRecord.php:81`).
- Al crear una entrega se escribe una fila por campo y por denominación con «Preparación de entrega creada».
- Al reabrir un `CONFIRMED`, el cambio de estado y el diff quedan como entradas separadas, aunque fueron una sola acción.

SPEC 10 exige que toda modificación quede en el historial (`docs/business-rules.md`). Esta spec **mantiene esa regla**: las ediciones previas a la primera confirmación se siguen guardando, pero agrupadas y con su propia etiqueta. Lo que cambia es la forma, no qué se audita.

La aplicación todavía no está desplegada (8.18 pendiente) y no hay datos de historial que conservar. Por eso se elige el modelo normalizado (tabla padre de eventos) en lugar de una columna de grupo.

## Scope

**In:**

- Tabla nueva `history_events`, una fila por acción humana, con `record_id`, `delivery_id`, `user_id`, `action`, `reason` y `created_at`.
- Renombrar `histories` a `history_changes`, que guarda solo los cambios por campo (`history_event_id`, `field_name`, `previous_value`, `new_value`).
- Quitar de `history_changes` las columnas que pasan al evento (`record_id`, `delivery_id`, `user_id`, `reason`, `created_at`) y la columna sin uso `record_detail_id`.
- Enum `App\Enums\HistoryAction` con el catálogo de acciones de este documento.
- Modelos `HistoryEvent` y `HistoryChange`. Sale el modelo `History`.
- Reescribir los escritores para crear un evento y sus cambios en la misma transacción: `CreateManualRecord`, `CreateRecordFromImage`, `UpdateRecord`, `ConfirmRecord`, `CancelRecord`, `PrepareDelivery` y `GenerateDeliveryDocument`.
- Distinguir en Laravel `record_reviewed` (el registro nunca estuvo `CONFIRMED`) de `record_corrected` (ya estuvo `CONFIRMED` alguna vez).
- Guardar las transiciones de estado como un cambio `status` dentro de su evento.
- `GET /api/records/{record}/history` devuelve eventos con `changes[]`, paginados por evento. Es un cambio incompatible del contrato. El único consumidor es el frontend y se actualiza en esta spec.
- Panel «Historial de cambios»: una entrada por evento, con encabezado (etiqueta, usuario, fecha, motivo) y lista de cambios visible. Si hay más de 5 cambios, se ven los 5 primeros con «Ver N más».
- Factories, pruebas backend y frontend, y documentación afectada.

**Out of scope (for future specs):**

- Conservar o migrar filas existentes de `histories`. El entorno se resetea con seed (decisión del usuario).
- Cambiar qué se audita: campos auditados, canonicalización de valores, motivos fijos y la exclusión de las transiciones de IA siguen como en SPEC 10, SPEC 11, SPEC 12 y SPEC 27.
- Dejar de guardar las ediciones previas a la primera confirmación.
- Hacer opcional el motivo en las correcciones de `NEEDS_REVIEW`.
- Endpoint de historial propio de la entrega, filtros por acción o usuario, exportar, editar o borrar historial.
- Reconciliar movimientos por identidad estable: se siguen identificando por `details[N]`.
- Recordar en el navegador si «Ver N más» quedó abierto.

## Data model

### Tablas

```text
history_events                          (nueva)
  id                 bigint PK
  record_id          FK records, required, restrictOnDelete, index
  delivery_id        FK deliveries, nullable, restrictOnDelete, index
  user_id            FK users, required, restrictOnDelete, index
  action             string, required (valor de HistoryAction), index
  reason             text, required
  created_at         timestamp, useCurrent, index   (sin updated_at)

history_changes                         (antes histories)
  id                 bigint PK
  history_event_id   FK history_events, required, cascadeOnDelete, index
  field_name         string, required
  previous_value     text, nullable
  new_value          text, nullable
```

Una sola migración nueva, `2026_12_01_000001_group_history_into_events.php`, hace lo siguiente:

1. Crea `history_events`.
2. Borra las filas existentes de `histories` (`DB::table('histories')->delete()`). Queda documentado en el comentario de la migración, porque no hay datos que conservar.
3. Renombra `histories` a `history_changes`.
4. Quita `record_id`, `record_detail_id`, `delivery_id`, `user_id`, `reason` y `created_at` con sus índices y FKs.
5. Agrega `history_event_id`.

`down()` revierte el esquema (recrea las columnas, renombra a `histories` y borra `history_events`) sin restaurar datos.

No se modifica `2026_10_08_000011_create_histories_table.php`.

### Modelos y relaciones

- `App\Models\HistoryEvent`: `UPDATED_AT = null`, `action` casteado a `HistoryAction`, relaciones `record()`, `delivery()`, `user()`, `changes()` (HasMany ordenado por `id`).
- `App\Models\HistoryChange`: `$timestamps = false`, relación `event()`.
- `Record::historyEvents()`, `Delivery::historyEvents()` y `User::historyEvents()` reemplazan a `histories()`.
- Sale `RecordDetail::histories()`.
- Factories: `HistoryEventFactory` y `HistoryChangeFactory` reemplazan a `HistoryFactory`.

### Catálogo de acciones (`App\Enums\HistoryAction`)

| `action` | Escritor | Cambios del evento | `reason` | `delivery_id` |
| --- | --- | --- | --- | --- |
| `record_created` | `CreateManualRecord` | `status` null → `CONFIRMED` | `Registro creado manualmente` | null |
| `record_created` | `CreateRecordFromImage` | `status` null → `PENDING` | `Registro creado desde imagen` | null |
| `record_reviewed` | `UpdateRecord` en `NEEDS_REVIEW`, registro que nunca estuvo `CONFIRMED` | un cambio por campo modificado, o ninguno | motivo del Editor | null |
| `record_corrected` | `UpdateRecord` en `NEEDS_REVIEW`, registro que ya estuvo `CONFIRMED` | un cambio por campo modificado, o ninguno | motivo del Editor | null |
| `record_reopened` | `UpdateRecord` en `CONFIRMED` | `status` `CONFIRMED` → `NEEDS_REVIEW` y después un cambio por campo | motivo del Editor | null |
| `record_confirmed` | `ConfirmRecord` | `status` `NEEDS_REVIEW` → `CONFIRMED` | `Registro manual confirmado` o `Registro de imagen confirmado` | null |
| `record_canceled` | `CancelRecord` | `status` estado anterior → `CANCELED` | motivo del Editor | null |
| `delivery_created` | `PrepareDelivery`, entrega nueva | un cambio null → valor por campo y denominación | `Preparación de entrega creada` | id de la entrega |
| `delivery_updated` | `PrepareDelivery`, entrega existente con diferencias | un cambio por campo o denominación modificado | `Preparación de entrega actualizada` | id de la entrega |
| `document_generated` | `GenerateDeliveryDocument` | ninguno | `Documento Word generado` | id de la entrega |

Reglas:

- **«Ya estuvo `CONFIRMED`»** significa que existe algún `history_changes` del registro con `field_name = status` y `new_value = CONFIRMED`. Esto cubre el manual creado confirmado, la confirmación y la reapertura. Lo calcula `RecordHistoryService` dentro de la transacción con el `Record` bloqueado.
- Un `PUT` sin diferencias en `NEEDS_REVIEW` escribe un evento `record_reviewed` o `record_corrected` sin cambios (reemplaza al antiguo `record_updated`). Sigue respondiendo `200`.
- Un `PUT` sin diferencias en `CONFIRMED` sigue respondiendo `422 RECORD_UPDATE_NO_CHANGES` sin escribir nada.
- Una actualización de entrega idéntica sigue sin escribir nada.
- Orden de los cambios dentro de un evento: el cambio `status`, si existe, va primero. Después van los campos en el orden del snapshot. Se lee por `history_changes.id` ascendente.
- Los nombres de campo (`company`, `details[N].income`, `denominations[500.00]`…) y la canonicalización de valores no cambian (SPEC 10, SPEC 11, SPEC 27, SPEC 28).
- `record_updated` y los eventos `status` sueltos dejan de existir como `field_name`.
- Las transiciones de IA y los reintentos siguen sin escribir historial.

## API contract

`GET /api/records/{record}/history` mantiene la ruta, la autorización (`EDITOR` y `VIEWER`), los parámetros (`page` ≥ 1, `per_page` 1–100, por defecto 50) y los errores (`401`, `403`, `404`, `422`). Cambia el contenido:

- Cada elemento de `data` es un evento. `per_page` cuenta eventos.
- Incluye los eventos del registro y los de su entrega (`record_id` igual al registro).
- Orden: `created_at` descendente y después `id` descendente.
- `changes` se carga con eager loading. No hay N+1.

```json
{
  "data": [
    {
      "id": 7,
      "action": "record_reopened",
      "reason": "Se corrigió el ingreso del movimiento 1",
      "created_at": "2026-12-01T18:00:00.000000Z",
      "delivery_id": null,
      "user": { "id": 1, "name": "Editor", "email": "editor@example.com" },
      "changes": [
        { "field_name": "status", "previous_value": "CONFIRMED", "new_value": "NEEDS_REVIEW" },
        { "field_name": "details[1].income", "previous_value": "100.00", "new_value": "120.00" }
      ]
    }
  ],
  "links": { "first": "…", "last": "…", "prev": null, "next": null },
  "meta": { "current_page": 1, "from": 1, "last_page": 1, "per_page": 50, "to": 1, "total": 1 }
}
```

- `HistoryResource` pasa a `HistoryEventResource`, con `HistoryChangeResource` para los elementos de `changes`.
- `history_changes.id` no se expone.
- Sin cambios en los demás endpoints. `PUT`, `confirm`, `cancel`, la preparación de entrega y la generación del Word responden igual que hoy.

## UI contract

`record-history-panel.tsx` muestra una entrada por evento:

- **Encabezado:** etiqueta de la acción, `usuario · fecha` y `Motivo: …` una sola vez.
- **Cambios:** debajo, la lista `Campo: anterior → nuevo`, con las etiquetas y formatos actuales de `utils/history.ts` (`historyFieldLabel` y `historyValue`).
- **Más de 5 cambios:** se ven los 5 primeros y un botón «Ver N más» (con `aria-expanded`) que muestra el resto. Al recargar, vuelve a mostrar solo 5.
- **Sin cambios** (`document_generated` o un guardado sin diferencias): solo el encabezado y el motivo.
- El punto de la línea de tiempo se calcula por `action`. `getHistoryDotClass` pasa a recibir la acción y el estado nuevo si existe.
- Paginación «Anterior / Siguiente» igual que hoy, por eventos. `PAGE_SIZE = 20`.
- Estados de carga, error con «Reintentar» y vacío («Sin cambios registrados.») sin cambios.

Etiquetas de acción (`utils/history.ts`):

| `action` | Etiqueta |
| --- | --- |
| `record_created` | Registro creado |
| `record_reviewed` | Revisión antes de confirmar |
| `record_corrected` | Registro corregido |
| `record_reopened` | Registro reabierto |
| `record_confirmed` | Registro confirmado |
| `record_canceled` | Registro cancelado |
| `delivery_created` | Entrega preparada |
| `delivery_updated` | Entrega actualizada |
| `document_generated` | Documento Word generado |

Una `action` desconocida se muestra con su valor en bruto.

El frontend no decide si un evento es `record_reviewed` o `record_corrected`. Solo traduce lo que manda Laravel.

## Implementation plan

Antes de tocar `frontend/`, leer `frontend/AGENTS.md`. Las pruebas backend se ejecutan solo con `make test` (base `tpvs_test`).

### Fase 1 — Esquema y modelos

1. Crear `App\Enums\HistoryAction` con las 9 acciones.
2. Crear la migración `2026_12_01_000001_group_history_into_events.php` como se describe en Data model, con `down()`.
3. Crear `HistoryEvent` y `HistoryChange` con sus factories. Reemplazar las relaciones `histories()` en `Record`, `Delivery` y `User`, quitar `RecordDetail::histories()` y borrar `History` y `HistoryFactory`.
4. Actualizar `tests/Feature/DatabaseSchemaTest.php` con las dos tablas, columnas, FKs e índices.

Al final de la fase compilan el esquema y los modelos. Los escritores se migran en las fases 2 y 3, en la misma rama.

### Fase 2 — Escritores de registros

5. `RecordHistoryService`: reemplazar `writeFieldChanges`, `writeRecordCreated`, `writeRecordUpdated` y `writeStatusChange` por un método que crea un `HistoryEvent` con su `action`, su motivo y su lista ordenada de cambios. Agregar `hasBeenConfirmed(Record)`. `snapshot`, `snapshotFromValidated` y `diff` no cambian.
6. `CreateManualRecord` y `CreateRecordFromImage`: evento `record_created` con el cambio `status`.
7. `UpdateRecord`: `record_reopened` (status y después campos), `record_reviewed` o `record_corrected` según `hasBeenConfirmed`, con o sin cambios. Mantener el `422` de no-op en `CONFIRMED`.
8. `ConfirmRecord` y `CancelRecord`: eventos `record_confirmed` y `record_canceled` con el cambio `status`, usando el servicio en lugar de `histories()->create`.
9. Actualizar las pruebas de `tests/Feature/Records/*`, `tests/Unit/Records/*`, `RecordHistoryServiceTest`, `RecordFromImageTest`, `ProcessImageJobTest` y `AiProcessingRetryTest`.

### Fase 3 — Escritores de entregas

10. `DeliveryHistoryService`: crear eventos `delivery_created`, `delivery_updated` y `document_generated` con `record_id` y `delivery_id`.
11. `PrepareDelivery` y `GenerateDeliveryDocument`: usar los métodos nuevos. Una actualización idéntica sigue sin escribir.
12. Actualizar `tests/Unit/DeliveryHistoryServiceTest.php`, `tests/Feature/Deliveries/*`, `DeliveryDocumentApiTest`, `ReportApiTest` y `ReportExcelApiTest` (los que usen la factory vieja).

### Fase 4 — Endpoint

13. `RecordController::history`: paginar `HistoryEvent` por `record_id` con `with(['user', 'changes'])` y orden `created_at`/`id` descendente.
14. Crear `HistoryEventResource` y `HistoryChangeResource` y borrar `HistoryResource`.
15. Reescribir `tests/Feature/Records/RecordHistoryApiTest.php`: forma del JSON, paginación por eventos, orden de eventos y de cambios, eventos de entrega incluidos, roles y errores, sin N+1.
16. Ejecutar `make test` y `make pint ARGS="<archivos cambiados>"`.

### Fase 5 — Frontend

17. `features/records/types.ts`: `RecordHistoryEntry` pasa a `{ id, action, reason, created_at, delivery_id, user, changes: RecordHistoryChange[] }`.
18. `utils/history.ts`: agregar `historyActionLabel(action)` con la tabla de etiquetas. Quitar `record_created`, `record_updated` y `document_generated` de `eventLabels`, porque ya no son `field_name`. Ajustar `historyValue` para `status`.
19. `utils/detail.ts`: `getHistoryDotClass` recibe la acción y el estado nuevo.
20. `record-history-panel.tsx`: encabezado por evento, lista de cambios, «Ver N más» a partir de 5 y entradas sin cambios.
21. Pruebas Vitest de etiquetas, del punto, de la agrupación y de «Ver N más». Ejecutar `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build`.

### Fase 6 — Verificación y documentación

22. Checkpoint en navegador:
    - Registro de imagen revisado dos veces antes de confirmar.
    - Confirmación.
    - Reapertura con diff.
    - Corrección posterior.
    - Entrega creada y actualizada.
    - Word generado.
    - Manual creado, reabierto y corregido.
    - Lectura como `VIEWER`.
23. Actualizar los documentos:
    - `docs/data-model.md` (sección 10 y relaciones).
    - `docs/business-rules.md` (eventos de historial).
    - `docs/backend/api-contract.md`.
    - `docs/backend/domain-workflows.md`.
    - `docs/backend/testing.md`, si menciona `HistoryFactory`.
    - `docs/frontend/features/records.md`.
    - `docs/frontend/features/deliveries.md`.
    - `docs/document-generation.md`, si menciona la fila `document_generated`.
24. Marcar este SPEC como `Implemented`, agregar su fila a `docs/roadmap.md` y registrar el checkpoint en `docs/frontend/verification-log.md`.

## Acceptance criteria

- [x] Existen las tablas `history_events` y `history_changes`. `histories` ya no existe y `history_changes` no tiene `record_id`, `record_detail_id`, `delivery_id`, `user_id`, `reason` ni `created_at`.
- [x] `php artisan migrate:fresh --seed` y el `down()` de la migración nueva funcionan sin error.
- [x] No existen el modelo `History`, `HistoryFactory` ni `HistoryResource`.
- [x] Crear un registro manual escribe un evento `record_created` con un solo cambio `status` null → `CONFIRMED`.
- [x] Crear un registro desde imagen escribe un evento `record_created` con un solo cambio `status` null → `PENDING`, en la misma transacción que Record, Image y AIProcessing.
- [x] Corregir varios campos de un registro de imagen que nunca se confirmó escribe **un** evento `record_reviewed` con un cambio por campo modificado y el motivo una sola vez.
- [x] Guardar sin diferencias un `NEEDS_REVIEW` escribe un evento `record_reviewed` o `record_corrected` sin cambios y responde `200`.
- [x] Reabrir un `CONFIRMED` escribe **un** evento `record_reopened` cuyo primer cambio es `status` `CONFIRMED` → `NEEDS_REVIEW`, seguido de los campos modificados.
- [x] Corregir un `NEEDS_REVIEW` que ya estuvo `CONFIRMED` (incluido un manual reabierto) escribe `record_corrected`, no `record_reviewed`.
- [x] Un `PUT` sin cambios sobre `CONFIRMED` responde `422 RECORD_UPDATE_NO_CHANGES` y no escribe eventos.
- [x] Confirmar escribe `record_confirmed` con `status` `NEEDS_REVIEW` → `CONFIRMED` y el motivo fijo según la fuente.
- [x] Cancelar desde `NEEDS_REVIEW` o `ERROR` escribe `record_canceled` con el estado anterior correcto → `CANCELED`.
- [x] Crear una entrega escribe **un** evento `delivery_created` con `delivery_id` y un cambio por campo y denominación.
- [x] Actualizar una entrega con diferencias escribe un `delivery_updated`. Una actualización idéntica no escribe nada.
- [x] Generar el Word escribe un `document_generated` sin cambios.
- [x] Las transiciones de IA y los reintentos no escriben eventos.
- [x] Un fallo de persistencia en cualquier escritor no deja eventos ni cambios a medias.
- [x] `GET /records/{id}/history` devuelve eventos con `action`, `reason`, `created_at`, `delivery_id`, `user` y `changes[]`. Pagina por eventos (50 por defecto, máximo 100), ordena del más reciente al más antiguo e incluye los eventos de la entrega.
- [x] El endpoint ejecuta un número de consultas constante, sin depender de cuántos eventos o cambios haya.
- [x] `EDITOR` y `VIEWER` leen el historial. Anónimo recibe `401`, un registro inexistente `404` y una paginación inválida `422`.
- [x] El panel muestra una entrada por evento, con la etiqueta de la tabla, el usuario, la fecha y el motivo una sola vez.
- [x] Un evento con más de 5 cambios muestra 5 y «Ver N más». Al pulsarlo se ven todos y `aria-expanded` pasa a `true`.
- [x] Un evento sin cambios muestra solo el encabezado y el motivo.
- [x] La primera revisión de un registro de imagen aparece como «Revisión antes de confirmar» y una corrección posterior a una reapertura, como «Registro corregido».
- [x] `make test`, Pint sobre los archivos cambiados, `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build` pasan.
- [x] El checkpoint de navegador de la Fase 6 queda en `docs/frontend/verification-log.md`.

## Decisions

- **Sí: tabla padre `history_events` en lugar de una columna de grupo en `histories`.** Elegido por el usuario después de comparar las dos opciones. El usuario, el motivo, la fecha y el tipo se guardan una vez y el esquema garantiza su consistencia. La paginación es un `paginate()` normal. Los eventos sin cambios no necesitan filas de relleno.
- **No: columna `change_group` (uuid).** Es una migración más pequeña, pero duplica el usuario, el motivo y la fecha por fila y no tiene dónde guardar el tipo del evento. Además obliga a paginar con subconsulta. Solo valía la pena si existieran datos reales que cuidar.
- **No: una fila con JSON de cambios.** Se pierde la consulta por campo.
- **Sí: renombrar `histories` a `history_changes` y crear los modelos `HistoryEvent` y `HistoryChange`.** Elegido por el usuario. Así nadie confunde la `History` vieja con la nueva.
- **Sí: no conservar las filas existentes.** Elegido por el usuario: no hay datos que cuidar y el entorno se resetea con seed. La migración las borra explícitamente para no fallar al agregar la FK obligatoria.
- **Sí: seguir guardando las ediciones previas a la primera confirmación, agrupadas.** Elegido por el usuario. Se conserva la regla de SPEC 10 de que toda modificación queda en el historial y el rastro de lo que el humano corrigió sobre lo que leyó la IA.
- **No: dejar de guardar el diff, o todo, antes de la primera confirmación.** Rompe la regla de SPEC 10 y pierde la evidencia de las correcciones a la IA.
- **Sí: acción propia `record_reviewed` decidida por Laravel.** Elegido por el usuario. El frontend no decide reglas de negocio y no podría deducirlo con el historial paginado.
- **Sí: «ya estuvo `CONFIRMED`» se calcula con los cambios `status → CONFIRMED` del propio historial.** Decisión propia. El registro no tiene `confirmed_at`, y este criterio cubre al manual creado confirmado, que nunca pasa por `record_confirmed`.
- **Sí: el agrupamiento también aplica a las entregas.** Elegido por el usuario. Aparecen en el mismo panel, y crear una entrega era la mayor fuente de filas sueltas.
- **Sí: en una reapertura, el cambio de estado va en el mismo evento que el diff.** Elegido por el usuario. Fue una sola acción con un solo motivo.
- **Sí: el estado se guarda como un cambio `status` dentro del evento.** Elegido por el usuario. Conserva el estado anterior explícito, por ejemplo para cancelar desde `ERROR` o desde `NEEDS_REVIEW`.
- **Sí: eliminar `record_detail_id`.** Elegido por el usuario. Siempre fue null, porque los movimientos se recrean y se identifican por `details[N]`.
- **Sí: cambio incompatible del endpoint actual, paginado por eventos.** Elegido por el usuario. El único consumidor es el frontend. Se descarta un endpoint paralelo porque dejaría dos contratos que mantener.
- **Sí: encabezado y lista visible, con «Ver N más» a partir de 5 cambios.** Elegido por el usuario. Se descartan plegar todo por defecto y mostrar siempre todo.
- **Sí: el guardado sin diferencias en `NEEDS_REVIEW` pasa a ser un evento sin cambios.** Decisión propia. Sustituye al `record_updated` con valores null y mantiene la respuesta `200`.
- **Sí: el cambio `status` va primero dentro del evento.** Decisión propia. Es lo más importante de una reapertura y así aparece primero en la vista.

## Identified risks

| Risk | Mitigation |
| --- | --- |
| La migración borra el historial del entorno de desarrollo. | Decisión explícita del usuario. El comentario de la migración lo dice y el entorno se rehace con `migrate:fresh --seed`. Las pruebas corren solo contra `tpvs_test` (`make test`). |
| Algún escritor se queda con `histories()->create` y falla en tiempo de ejecución. | Se elimina el modelo `History`, así que cualquier uso restante falla en las pruebas. Hay criterios de aceptación por cada escritor. |
| `hasBeenConfirmed` mal calculado etiqueta mal una corrección. | Pruebas para imagen nunca confirmada, imagen confirmada y reabierta, y manual reabierto. Se calcula dentro de la transacción con el `Record` bloqueado. |
| Muchas pruebas dependen de `HistoryFactory` y de la forma plana del historial. | Fases 2 a 4 actualizan las pruebas por área. `make test` debe pasar antes de la Fase 5. |
| N+1 al cargar los cambios de cada evento. | `with(['user', 'changes'])` y un criterio de aceptación de consultas constantes. |
| La entrega y el registro comparten el panel y pueden confundir al lector. | Las etiquetas de acción distinguen «Entrega preparada» y «Entrega actualizada». `delivery_id` va en la respuesta por si la vista lo necesita después. |

## What is **not** in this spec

- Migrar o conservar filas existentes de `histories`.
- Dejar de auditar las ediciones previas a la primera confirmación o hacer opcional su motivo.
- Cambiar los campos auditados, la canonicalización o los motivos fijos.
- Historial de transiciones de IA o reintentos.
- Endpoint de historial propio de la entrega, filtros, exportación, edición o borrado de historial.
- Reconciliar movimientos por identidad estable.
- Recordar en el navegador el estado de «Ver N más».

Cada una de esas, si llega, va en su propio spec.
