# SPEC 30 — Detalle del registro más ligero y redirección a edición al generar desde imagen

> **Status:** Implemented
> **Depends on:** SPEC 08, SPEC 09, SPEC 20, SPEC 21, SPEC 22
> **Date:** 2026-11-30
> **Objective:** Mostrar primero la información de entregas en el detalle del registro, plegar el procesamiento automático en un acordeón cerrado, agregar un botón «Visualizar» a la entrega y llevar al usuario a la pantalla de edición cuando termina la lectura de una imagen.

## Why this spec exists

Tres observaciones del uso real después de SPEC 22 y SPEC 21:

1. La tarjeta «Procesamiento automático» (`record-processing-card.tsx`) crece mucho: muestra proveedor, modelo, fechas e incidencias. Ocupa la columna lateral todo el tiempo, aunque el usuario casi nunca la necesita. Mientras tanto, la información de entrega, que se consulta con más frecuencia, queda debajo.
2. La tarjeta «Entrega» tiene un solo botón, cuyo texto depende del estado: «Preparar entrega», «Editar entrega», «Preparar nueva entrega» o «Ver entrega» (solo `VIEWER`). Un `EDITOR` que solo quiere ver la entrega no tiene una acción directa para hacerlo sin entrar a modo edición.
3. Al terminar la lectura de una imagen, `/records/new` muestra un panel con «Editar registro» y «Confirmar registro». El flujo esperado es ir directo a la pantalla de edición. La confirmación debe ocurrir ahí, donde el `EDITOR` ya revisó los datos.

## Scope

**In:**

- Detalle `/records/[recordId]`, columna lateral: el orden pasa a ser **Imagen → Entrega → Procesamiento automático** (hoy es Imagen → Procesamiento → Entrega). Aplica solo a registros con imagen.
- «Procesamiento automático» pasa a un acordeón (disclosure) **cerrado por defecto**. El encabezado siempre visible muestra el título y el estado del último procesamiento. Al expandir se muestra el contenido actual sin cambios de datos.
- Tarjeta «Entrega»: botón nuevo **«Visualizar»** que abre la entrega en modo de solo lectura. Aparece solo cuando existe una entrega (preparada o desactualizada), para `EDITOR` y `VIEWER`.
- Modo de solo lectura de `/records/[recordId]/delivery` activado con `?mode=view`. Reutiliza la vista de solo lectura que ya ve el `VIEWER`: sin formularios editables ni botón de guardar.
- Flujo de imagen en `/records/new`: cuando el registro llega a `NEEDS_REVIEW`, la pantalla redirige a `/records/[recordId]` (la pantalla de edición de ese registro).
- El panel de estado de `/records/new` deja de tener «Confirmar registro» y su diálogo. La confirmación queda solo en el encabezado del detalle (ya existe, solo `EDITOR`, SPEC 09).
- Tests frontend de lo anterior y actualización de `docs/frontend/features/records.md`, `docs/frontend/features/deliveries.md`, `docs/roadmap.md` y `docs/frontend/verification-log.md`.

**Out of scope (for future specs):**

- Cambios de backend, reglas de confirmación o estados. La IA nunca confirma: se mantiene: solo un `EDITOR` confirma, desde el detalle.
- Cambiar el contenido de «Procesamiento automático» (campos, incidencias, reintentos) o agregar datos nuevos.
- Acordeón para otras tarjetas (entrega, imagen, historial).
- Recordar en el navegador si el acordeón quedó abierto o cerrado.
- Descargar o abrir el recibo Word desde «Visualizar».
- Cambiar el flujo de error y cancelación de `/records/new`: siguen igual.
- Cambios en la pantalla de entrega fuera del modo `?mode=view` (formularios, cálculos, reparto).
- Cambios en la pantalla de captura manual (`manual-record-form.tsx`) y su redirección a `/records`.

## Data model

No hay datos nuevos. No cambian la base de datos, los modelos ni el contrato HTTP. Solo cambia la forma del estado de UI que describe la tarjeta de entrega:

```ts
// features/records/utils/detail.ts
export type DeliveryCardState = {
  chip: string;
  tone: "none" | "ready" | "stale";
  actionLabel: string | null;  // existente: «Preparar entrega», «Editar entrega», «Ver entrega»…
  canView: boolean;            // nuevo: true si existe entrega y debe mostrarse «Visualizar»
};
```

`getDeliveryCardState()` devuelve `canView: true` cuando hay `delivery` (con o sin `is_stale`). Sin entrega o con registro no `CONFIRMED`, devuelve `false`.

## UI contract

### Detalle del registro (`record-detail-screen.tsx`)

```ts
const sideCards = [imageCard, deliveryCard, processingCard];
```

Sin cambios de layout en escritorio ni en móvil; solo cambia el orden.

### Procesamiento automático (`record-processing-card.tsx`)

- Encabezado: título «Procesamiento automático», el estado con su etiqueta (`statusLabels`) y un botón de disclosure con `aria-expanded` y `aria-controls`.
- Cerrado por defecto en cada carga de la página. No se guarda en el navegador.
- Abierto: muestra el mismo contenido de hoy (proveedor, modelo, inicio, fin e incidencias), sin cambios de texto.
- Registro sin procesamiento (`ai_processing === null`): el encabezado muestra «Sin procesamiento» y el botón se mantiene para expandir el mensaje «Todavía no hay procesamiento para esta imagen.»

### Tarjeta de entrega (`record-delivery-card.tsx`)

- `DeliveryAction` pasa a mostrar dos enlaces cuando `canView` es verdadero y hay `actionLabel`:
  - «Visualizar» → `/records/[recordId]/delivery?mode=view`, variante `outline`.
  - El botón existente (`actionLabel`) sin cambios de texto ni destino.
- Orden: «Visualizar» antes de la acción principal, a lo ancho de la tarjeta, en dos filas en móvil.
- `VIEWER` sigue viendo solo «Ver entrega» (`canView` es `true` pero `actionLabel` ya es «Ver entrega»): en ese caso no se muestra «Visualizar» para no duplicar. Regla: `canView && actionLabel !== "Ver entrega"`.

### Modo de solo lectura (`features/deliveries/components/delivery-screen.tsx`)

- `app/(app)/records/[recordId]/delivery/page.tsx` lee `searchParams.mode`.
- `canEdit = user.role === "EDITOR" && mode !== "view"`. Con `mode=view`, un `EDITOR` ve la misma pantalla que `VIEWER`.
- Un valor de `mode` distinto de `view` se ignora (comportamiento normal).
- Con `mode=view`, no se muestra botón de guardar, ni formularios editables.
- El título de la pantalla es «Ver entrega» cuando existe una entrega y la pantalla es de solo lectura (`VIEWER` o `mode=view`). Nunca «Preparar entrega» en ese caso.
- Para un `EDITOR` con `mode=view` y registro `CONFIRMED`, en la misma fila que el título, a la derecha, aparece el botón «Editar entrega» (o «Preparar nueva entrega» si la entrega está desactualizada) que lleva a `/records/[id]/delivery`. Solo `EDITOR`. No hay botón de guardar en esa vista. Si el registro no está `CONFIRMED`, aparece «El registro no está confirmado…» y no el botón. `VIEWER` ve el aviso «Tienes acceso de solo lectura…», sin botón.

### Flujo de imagen (`image-reading-status.tsx`)

- Cuando la consulta del registro llega a `NEEDS_REVIEW`, el componente llama `router.replace(`/records/${recordId}`)`.
- `replace` evita que «Atrás» regrese a `/records/new` con estado obsoleto.
- Se quitan: el paso `confirmed`, el botón «Confirmar registro», el diálogo `ConfirmDialog` y el uso de `useConfirmRecord` en este componente.
- Se mantienen: estados `queued`, `reading`, `error` (con «Reintentar» y «Confirmar cancelación»), `canceled` y el enlace «Seguir en segundo plano».
- Si la redirección se dispara mientras el usuario está en `error` o `canceled`, no ocurre: solo se redirige desde `NEEDS_REVIEW`.

## Implementation plan

### Fase 1 — Acordeón de procesamiento y orden de tarjetas

1. `record-detail-screen.tsx`: `sideCards = [imageCard, deliveryCard, processingCard]`.
2. `record-processing-card.tsx`: encabezado con disclosure cerrado por defecto, `aria-expanded`, `aria-controls` y estado en el encabezado.
3. Tests: orden de tarjetas; acordeón cerrado al cargar; expandir muestra el contenido actual.

Al final de la fase, el detalle funciona con el acordeón y el nuevo orden, sin cambios de datos.

### Fase 2 — Botón «Visualizar» y modo de solo lectura

4. `utils/detail.ts`: `getDeliveryCardState()` devuelve `canView`.
5. `record-delivery-card.tsx`: enlace «Visualizar» con la regla `canView && actionLabel !== "Ver entrega"`.
6. `app/(app)/records/[recordId]/delivery/page.tsx`: leer `searchParams.mode` y calcular `canEdit` como se describe en UI contract.
7. Tests: `getDeliveryCardState` para cada combinación (sin entrega, preparada, desactualizada, bloqueada, `EDITOR`, `VIEWER`); enlace con `?mode=view`; pantalla de entrega con `mode=view` sin controles de edición.

Al final de la fase, `EDITOR` puede ver una entrega sin entrar a editarla.

### Fase 3 — Redirección a edición desde imagen

8. `image-reading-status.tsx`: `router.replace` al llegar a `NEEDS_REVIEW`; quitar el paso `confirmed`, el botón y el diálogo de confirmación, y `useConfirmRecord`.
9. Tests: en `NEEDS_REVIEW` se llama a `router.replace` con `/records/[id]`; en `error` y `canceled` no se redirige; el componente ya no contiene «Confirmar registro».
10. Confirmar que el encabezado del detalle sigue mostrando «Confirmar registro» solo para `EDITOR` en `NEEDS_REVIEW` (sin cambios; se cubre con prueba existente o nueva).

### Fase 4 — Verificación y documentación

11. Ejecutar `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build` en `frontend/`.
12. Checkpoint en navegador con un registro de imagen en `NEEDS_REVIEW`, uno `CONFIRMED` con entrega preparada y uno con entrega desactualizada, con usuario `EDITOR` y `VIEWER`.
13. Actualizar `docs/frontend/features/records.md`, `docs/frontend/features/deliveries.md`, `docs/roadmap.md` y `docs/frontend/verification-log.md`.

No hay cambios de backend, así que no se ejecuta `make test`.

## Acceptance criteria

- [x] En `/records/[id]` de un registro con imagen, la columna lateral muestra en este orden: «Imagen», «Entrega», «Procesamiento automático».
- [x] En un registro manual (sin imagen), no aparece «Procesamiento automático», igual que hoy.
- [x] «Procesamiento automático» aparece cerrado al cargar la página. Su encabezado muestra el título y el estado del último procesamiento.
- [x] Al pulsar el encabezado, el contenido se expande, `aria-expanded` pasa a `true`, y el contenido es el mismo que hoy (proveedor, modelo, inicio, fin e incidencias).
- [x] Al recargar la página, el acordeón vuelve a estar cerrado.
- [x] Un `EDITOR` ve «Visualizar» y «Editar entrega» en una entrega `CONFIRMED` preparada. «Visualizar» navega a `/records/[id]/delivery?mode=view`.
- [x] Con `mode=view`, un `EDITOR` ve la entrega sin formularios editables, sin botón de guardar, con el título «Ver entrega» y con el botón «Editar entrega» que lleva a `/records/[id]/delivery`.
- [x] Un `EDITOR` ve «Visualizar» y «Preparar nueva entrega» en una entrega desactualizada.
- [x] Un `VIEWER` ve solo «Ver entrega», sin «Visualizar» duplicado.
- [x] En registros sin entrega o no `CONFIRMED`, no aparece «Visualizar».
- [x] `/records/[id]/delivery?mode=otro` se comporta igual que sin `mode`.
- [x] Al terminar la lectura de una imagen (`NEEDS_REVIEW`), `/records/new` redirige a `/records/[id]` sin pulsar ningún botón.
- [x] La redirección usa `replace`: «Atrás» desde el detalle no regresa a `/records/new`.
- [x] En `error` y `canceled`, `/records/new` no redirige y mantiene sus acciones actuales.
- [x] `/records/new` ya no tiene «Confirmar registro» ni abre diálogo de confirmación, y `image-reading-status.tsx` no importa `useConfirmRecord`.
- [x] En el detalle, un `EDITOR` confirma el registro `NEEDS_REVIEW` con «Confirmar registro» del encabezado. Un `VIEWER` no lo ve.
- [x] No hay cambios en `backend/`, migraciones ni `docs/backend/api-contract.md`.
- [x] `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build` pasan en `frontend/`.
- [x] El checkpoint de navegador de la Fase 4 queda en `docs/frontend/verification-log.md`.

## Decisions

- **Un solo spec para los tres pendientes.** Elegido por el usuario, aunque la recomendación era separar la pantalla de detalle (acordeón y «Visualizar») del flujo de imagen, porque el flujo de imagen toca la confirmación. Mitigación: las fases son independientes y cada una deja el sistema funcionando.
- **Acordeón cerrado por defecto, sin persistencia.** Elegido por el usuario. Se descarta recordar la elección en `localStorage`: agrega estado que no aporta mucho.
- **El encabezado del acordeón muestra el estado.** Decisión propia: así el usuario ve el estado sin expandir, que es lo que más se consulta.
- **Orden de tarjetas: Imagen primero, luego Entrega y Procesamiento.** Pedido del usuario durante la revisión del checkpoint (la primera versión puso Entrega primero). Aplica solo a la columna lateral; el bloque principal no cambia.
- **Título «Ver entrega» en solo lectura.** Decisión tomada durante la revisión: «Preparar entrega» en una pantalla que no permite preparar confunde. Aplica también a `VIEWER`, que ve la misma pantalla.
- **Botón «Editar entrega» en lugar de aviso para `EDITOR` en `mode=view`.** Pedido del usuario durante la revisión. El aviso de texto solo explicaba que no se podía editar desde esa pantalla; el botón deja editar desde la misma vista, y solo para `EDITOR`.
- **«Visualizar» reutiliza la pantalla de entrega con `?mode=view`.** Elegido por el usuario (vista de solo lectura). Se descarta una pantalla nueva de detalle de entrega, porque duplicaría la vista de solo lectura que ya existe. Se descarta descargar el Word porque no es lo pedido.
- **«Visualizar» solo cuando hay entrega.** Decisión propia: sin entrega no hay nada que ver. «Preparar entrega» sigue siendo la acción principal.
- **`VIEWER` no ve un «Visualizar» duplicado.** Decisión propia: en `VIEWER` el botón principal ya es «Ver entrega».
- **Quitar la confirmación de `/records/new` y redirigir al detalle.** Elegido por el usuario. La confirmación no desaparece: pasa al encabezado del detalle, solo para `EDITOR` (SPEC 09). Así se respeta que solo un humano confirma.
- **Redirección automática con `router.replace`.** Decisión propia: el usuario pidió redirigir, no mostrar un botón intermedio. `replace` evita volver a un estado obsoleto con «Atrás».
- **Se mantienen el estado de error y la cancelación en `/records/new`.** Decisión propia: no hay registro listo para editar, así que no hay a dónde redirigir.

## Identified risks

- **Confirmación desde el detalle.** Si el encabezado del detalle no muestra «Confirmar registro» para un registro de imagen en `NEEDS_REVIEW`, el flujo se rompe. Mitigación: criterio de aceptación explícito y prueba en Fase 3.
- **Redirección mientras el usuario lee un error.** Si la consulta del registro falla o cambia de estado después de mostrar error, la redirección no debe ocurrir. Mitigación: solo se redirige desde `NEEDS_REVIEW`.
- **Doble botón en móvil.** Dos enlaces de ancho completo pueden ocupar mucho espacio en la tarjeta. Mitigación: revisar en el checkpoint de Fase 4.
- **Código muerto de confirmación.** Quitar el paso `confirmed` de `image-reading-status.tsx` puede dejar importaciones o tipos sin uso. Mitigación: `npm run lint` y `npx tsc --noEmit` en Fase 4.
