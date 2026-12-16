# SPEC 37 — Eliminación física de registros y retiro del estado CANCELED

> **Status:** Implemented
> **Depends on:** SPEC 09, SPEC 10, SPEC 31, SPEC 35
> **Date:** 2026-12-16
> **Objective:** Permitir que un `EDITOR` elimine físicamente un registro, retirar el estado `CANCELED` y purgar automáticamente los registros en `ERROR` con más de 30 días sin cambios.

## Why this spec exists

Cancelar deja el registro guardado en la base de datos con estado `CANCELED`, con su imagen, su historial y sus procesamientos de IA. En el uso diario eso no tiene valor: el Editor quiere quitar un registro equivocado o repetido, no conservarlo como un estado más.

Este SPEC **revierte dos decisiones previas**:

- SPEC 09: la cancelación con motivo desde `NEEDS_REVIEW` y `ERROR`, y la transición `ERROR -> CANCELED`.
- `docs/business-rules.md` §2 y §3: el estado `CANCELED` y sus transiciones.

Además, el SPEC 31 y el SPEC 10 dejan de tener sentido para registros borrados: el historial de un registro eliminado se borra con él. La trazabilidad de la eliminación queda en el log del servidor, como en SPEC 35 con las empresas.

El dashboard también cambia: solo muestra **Pendientes, Confirmados, Revisar y Procesando**, en ese orden. `Error` y los cancelados del mes salen de la vista.

## Scope

**In:**

- `DELETE /api/records/{record}`: elimina físicamente un registro en `NEEDS_REVIEW`, `ERROR` o `CONFIRMED`. Solo `EDITOR`.
- Eliminar un registro confirmado con entrega borra también la entrega y su desglose de efectivo.
- Eliminar borra el registro y sus filas dependientes: movimientos, imagen, procesamientos de IA e historial. Después de la transacción borra el archivo de imagen del disco `record_images`.
- Log de servidor por cada eliminación, con usuario, registro, empresa, estado anterior y conteos borrados, sin datos personales del supplier.
- Comando `records:purge-errors`: elimina registros en `ERROR` cuya última actualización tenga más de 30 días. Se ejecuta a diario con el scheduler de Laravel.
- Un servicio `tpvs-scheduler` en `compose.yaml` que ejecute el scheduler.
- Migración que elimina los registros `CANCELED` existentes con sus imágenes, procesamientos e historial, y quita `CANCELED` de la restricción de `records.status`, si existe.
- Quitar `CANCELED` del enum `RecordStatus`, de `HistoryAction`, de los filtros de la lista y de los textos de la UI.
- Quitar `POST /api/records/{record}/cancel`, `CancelRecord`, `CancelRecordRequest`, `RecordCancellationBlocked` y el panel de cancelación.
- Reemplazar en el detalle y en la captura la acción «Cancelar» por «Eliminar registro», con un diálogo de confirmación.
- Dashboard: cuatro tarjetas en el orden Pendientes, Confirmados, Revisar, Procesando. Confirmados cuenta solo el mes actual, como hoy.
- Actualizar pruebas backend y frontend, documentación y checkpoint de navegador.

**Out of scope (for future specs):**

- Restaurar un registro eliminado o una papelera.
- Eliminar en lote o desde la lista.
- Pedir un motivo al eliminar.
- Escribir el nombre de la empresa para confirmar la eliminación de un confirmado.
- Ordenar la lista de registros por prioridad de estado. El orden de prioridad es solo del dashboard.
- Respaldo automático de la base de datos. El respaldo previo a la migración lo hace el operador.
- Purga de registros confirmados o en revisión.
- Eliminar archivos de reportes o documentos Word; no se guardan.
- Cambios en el pipeline de IA o en las reglas de imágenes.

## Data model

No se agregan tablas. La eliminación usa las claves foráneas ya existentes:

- `records.id` se borra explícitamente en `DeleteRecord`, porque `history_events.record_id` es `restrictOnDelete`. Los eventos se borran primero, igual que en `DeleteCompany`.
- `record_details`, `images`, `ai_processings`, `deliveries` y `delivery_cash_denominations` tienen `cascadeOnDelete` y caen con el registro.
- `history_changes` cae con su `history_event`.

Cambio de enum: `RecordStatus` queda con `PENDING`, `PROCESSING`, `NEEDS_REVIEW`, `ERROR` y `CONFIRMED`.

Cambio de `HistoryAction`: se quita `RECORD_CANCELED`. Los eventos `record_canceled` y los eventos `status` con `new_value = CANCELED` pertenecen a registros cancelados, que la migración elimina; no quedan filas huérfanas.

Respuesta del dashboard (`GET /api/dashboard`): se quitan las claves `error` y `canceled_month`. Quedan `pending`, `processing`, `needs_review` y `confirmed_month`.

Respuesta `409` nueva:

| Código | `details.reason` | Cuándo |
| --- | --- | --- |
| `RECORD_DELETION_BLOCKED` | `INVALID_STATE` | El registro está en `PENDING` o `PROCESSING`. |

## API contract

Todas las rutas requieren sesión Sanctum y CSRF. Solo `EDITOR` puede eliminar.

| Método | Ruta | Comportamiento | Autorización |
| --- | --- | --- | --- |
| `DELETE` | `/api/records/{record}` | Elimina físicamente el registro en `NEEDS_REVIEW`, `ERROR` o `CONFIRMED`. Responde `204`. | `EDITOR` |
| `POST` | `/api/records/{record}/cancel` | **Se elimina.** | — |

Reglas de `DELETE /api/records/{record}`:

- No recibe cuerpo ni `reason`. Un cuerpo con campos devuelve `422`, como las demás rutas sin payload.
- Bloquea la fila, revalida el estado dentro de la transacción y borra en este orden: `history_events` del registro, luego el `records`. Las demás filas caen por cascada.
- Después de hacer commit, borra el archivo de imagen con `RecordImageStorage::deleteQuietly`.
- Si la transacción falla, no se borra ningún archivo.
- Estados bloqueados: `PENDING` y `PROCESSING` devuelven `409 RECORD_DELETION_BLOCKED`. No se borra nada.
- Errores: `401`, `403`, `404`, `409`.

Comando `records:purge-errors`:

- Selecciona registros con `status = ERROR` y `updated_at < now() - 30 days`, en bloques de 100.
- Para cada uno, bloquea la fila, revalida `ERROR` y la antigüedad, y llama a `DeleteRecord`.
- Escribe en el log un resumen con la cantidad de registros eliminados.
- Sale con código `0` aunque no haya registros.
- Un error en un registro se registra y sigue con el siguiente.

## Implementation plan

1. **Backend: eliminar.** Añadir `DeleteRecord` (acción con transacción y lock), `RecordPolicy::delete` solo para `EDITOR`, la ruta `DELETE /records/{record}` y el método `destroy` en `RecordController`. Excluir `PENDING` y `PROCESSING` con `RecordDeletionBlocked`. Añadir `DeleteRecordTest` en `backend/tests/Feature/Records/`: cascada, bloqueo de estados, `VIEWER` con `403`, archivo borrado después del commit y fallo que no borra nada. El sistema sigue funcionando porque `cancel` aún existe.
2. **Backend: purga.** Añadir `backend/app/Console/Commands/PurgeErrorRecords.php` con la firma `records:purge-errors`, programarlo a diario a las 02:00 en `routes/console.php` y añadir el servicio `tpvs-scheduler` en `compose.yaml` con el mismo `x-laravel-env` y un comando `php artisan schedule:work`. Añadir `PurgeErrorRecordsTest`: registros recientes no se borran, los antiguos sí, `NEEDS_REVIEW` antiguo no se borra y el comando es idempotente.
3. **Frontend: eliminar.** Reemplazar «Cancelar registro» en `record-detail-screen.tsx` y `image-reading-status.tsx` por «Eliminar registro», que usa `RecordActionDialog` con variante destructiva y el texto «Se borran el registro, su imagen, sus procesamientos, su entrega y su historial. No se puede deshacer.». Al éxito, navegar a `/records` e invalidar las consultas de registros y dashboard. Quitar `record-cancel-panel.tsx` y sus textos. Añadir pruebas Vitest del servicio y de la visibilidad por rol y estado.
4. **Backend: retirar CANCELED.** Migración `backend/database/migrations/2026_12_16_000001_delete_canceled_records.php`: borra las imágenes del disco `record_images` después del commit, luego los `history_events` y los `records` con `status = 'CANCELED'`, y quita `CANCELED` de la restricción de `records.status` si la migración original la define. Quitar `CancelRecord`, `CancelRecordRequest`, `RecordCancellationBlocked`, `HistoryAction::RECORD_CANCELED`, el valor `CANCELED` de `RecordStatus` y la ruta `cancel`. Actualizar `ReplaceRecordImage`, `RecordImageController` y sus pruebas, que hoy comparan con `CANCELED`.
5. **Frontend: retirar CANCELED.** Quitar `CANCELED` de los tipos, del filtro de estado de `/records`, de `utils/detail.ts`, de `utils/capture.ts`, de las listas (`records-table.tsx`, `records-card-list.tsx`) y del badge de estado. Quitar el atenuado de importes que dependía de `CANCELED`.
6. **Dashboard.** En `DashboardQuery`, quitar `error` y `canceled_month`. En el frontend, `dashboard/utils.ts` y la tarjeta de cola muestran Pendientes, Confirmados, Revisar y Procesando, en ese orden. Actualizar las pruebas del dashboard.
7. **Documentación.** Actualizar `docs/business-rules.md` (§2, §3, §6, §7 y el registro de estados), `docs/data-model.md`, `docs/backend/api-contract.md`, `docs/backend/validation-authorization.md`, `docs/backend/domain-workflows.md`, `docs/frontend/features/records.md`, `docs/frontend/features/dashboard.md` si existe y `docs/roadmap.md`.
8. **Checkpoint de navegador.** Eliminar un registro `NEEDS_REVIEW`, uno `CONFIRMED` con entrega y uno `ERROR`. Comprobar que el dashboard muestra solo las cuatro tarjetas nuevas y que `VIEWER` no ve la acción. Documentarlo en `docs/frontend/verification-log.md`.

## Acceptance criteria

- [x] `DELETE /api/records/{record}` responde `204` y el registro, sus movimientos, su imagen, sus procesamientos, su entrega, su desglose de efectivo y su historial dejan de existir en la base de datos.
- [x] El archivo de imagen se borra del disco `record_images` después del commit; si la transacción falla, el archivo sigue existiendo.
- [x] Eliminar un `CONFIRMED` con entrega borra también la entrega; el reporte y el Excel del mes ya no incluyen ese registro.
- [x] `DELETE` en `PENDING` o `PROCESSING` responde `409 RECORD_DELETION_BLOCKED` y no borra nada.
- [x] `VIEWER` recibe `403` al eliminar.
- [x] `records:purge-errors` elimina `ERROR` con `updated_at` de más de 30 días y deja los demás intactos.
- [x] `records:purge-errors` se ejecuta una segunda vez sin errores y sin borrar nada.
- [x] El servicio `tpvs-scheduler` aparece en `compose.yaml` y arranca después de la migración.
- [x] `POST /api/records/{record}/cancel` responde `404`.
- [x] La migración borra los registros `CANCELED` con su historial e imágenes, y después no existe ninguna fila con `status = 'CANCELED'` en `records` ni `history_events` con `action = 'record_canceled'`.
- [x] `RecordStatus` no contiene `CANCELED` y el código no contiene `CANCELED` salvo en la migración.
- [x] La lista de registros no ofrece el filtro «Cancelado» y el detalle no muestra la acción «Cancelar».
- [x] El diálogo «Eliminar registro» aparece solo a `EDITOR` en `NEEDS_REVIEW`, `ERROR` y `CONFIRMED`.
- [x] Tras eliminar, la app navega a `/records` y el registro ya no aparece en la lista.
- [x] El dashboard muestra exactamente cuatro tarjetas en el orden Pendientes, Confirmados, Revisar, Procesando, y Confirmados cuenta solo el mes actual.
- [x] Cada eliminación escribe una línea de log con usuario, registro, empresa, estado anterior y conteos.
- [x] `make test` pasa, Pint pasa en los archivos modificados, y `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build` pasan.
- [x] El checkpoint de navegador está documentado en `docs/frontend/verification-log.md`.

## Decisions

- **Sí: eliminar desde `NEEDS_REVIEW`, `ERROR` y `CONFIRMED`.** Elegido por el usuario. Cubre capturas duplicadas o equivocadas ya confirmadas.
- **No: eliminar `PENDING` y `PROCESSING`.** Son trabajo de IA en curso; borrarlos dejaría un job que escribe sobre una fila inexistente. Elegido por el usuario al no pedir cambios en esa regla.
- **Sí: el diálogo de confirmación basta para un confirmado.** Elegido por el usuario. No se pide escribir la empresa.
- **Sí: sin motivo al eliminar.** El registro desaparece junto con su historial, así que el motivo no tendría dónde vivir. La trazabilidad queda en el log del servidor.
- **Sí: borrar los cancelados existentes con la migración.** Elegido por el usuario. Se hace un respaldo antes, a cargo del operador.
- **Sí: purga de errores a los 30 días sin cambios.** Elegido por el usuario. Se mide con `updated_at`, que cambia cada vez que el registro pasa a `ERROR`.
- **Sí: scheduler como servicio de Compose.** Es la forma más simple de programar la purga en Docker. Un cron en el host se descartó porque sale del contenedor.
- **Sí: orden de prioridad solo en el dashboard.** Elegido por el usuario: «estos solo se muestran en el dashboard». La lista de registros mantiene su orden actual.
- **Sí: `Error` sale del dashboard, pero sigue en la lista y se purga.** Un fallo sin atender sigue visible en `/records` con el filtro de estado.
- **Sí: Confirmados cuenta solo el mes actual.** Elegido por el usuario. Mantiene el comportamiento actual.
- **No: papelera o restauración.** Eliminar es irreversible; una papelera sería otro SPEC.
- **No: borrado en lote.** Fuera de alcance, como en SPEC 35.
- **No: quitar `error` de la API del dashboard sin cambiar la lista.** La API deja de enviar `error` solo porque la tarjeta ya no existe; el filtro de estado de `/records` sigue existiendo.

## Risks

| Risk | Mitigation |
| --- | --- |
| Un confirmado eliminado por error no se puede recuperar. | El diálogo describe lo que se borra y dice que no se puede deshacer. El respaldo previo a la migración cubre los cancelados. |
| Eliminar un confirmado cambia reportes y Excel ya entregados. | Las cifras cambian solo al consultarlas de nuevo; el Editor lo sabe al confirmar el diálogo. Queda en el log. |
| La migración borra imágenes antes de que la transacción haga commit. | Los archivos se borran solo después del commit, igual que `DeleteCompany`. |
| Un archivo que no se puede borrar deja basura en disco. | `deleteQuietly` registra el error y no detiene la eliminación. |
| El scheduler no corre y los errores nunca se purgan. | Servicio dedicado en Compose y prueba de arranque del contenedor en el checkpoint. |
| Un error se vuelve a intentar mientras se purga. | El comando bloquea cada fila y revalida `ERROR` y la antigüedad antes de borrar. |
| El cambio de dashboard rompe pruebas del frontend que esperan cuatro tarjetas distintas. | Se actualizan en el paso 6, en el mismo SPEC. |
| SPEC 36 se implementa en paralelo y toca el mismo detalle y la misma barra de captura. | Implementar SPEC 36 primero; SPEC 37 parte de ese resultado. |

## What is **not** in this spec

- Papelera, restauración o borrado en lote.
- Motivo al eliminar.
- Escribir la empresa para confirmar la eliminación.
- Orden de prioridad en la lista de registros.
- Eliminar registros `PENDING` o `PROCESSING`.
- Respaldo automático de la base de datos.
