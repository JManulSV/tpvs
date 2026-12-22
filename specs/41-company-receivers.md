# SPEC 41 — Personas que reciben por empresa

> **Status:** Implemented
> **Depends on:** SPEC 03, SPEC 11, SPEC 22, SPEC 35
> **Date:** 2026-12-18
> **Objective:** Permitir que cada empresa tenga un catálogo de personas que reciben las entregas, administrado por un `EDITOR` en `/companies`, para elegir el campo «Recibe» de la entrega desde esa lista.

## Why this spec exists

Hoy «Recibe» (`deliveries.received_by_name`) es texto libre y opcional (SPEC 11). Cada entrega se captura a mano, aunque cada empresa recibe casi siempre con las mismas una o dos personas. Eso provoca errores de escritura y nombres distintos para la misma persona en el Word y en el Excel.

El catálogo no cambia cómo se guarda la entrega: `received_by_name` sigue siendo una **copia del nombre**. Editar o eliminar a una persona del catálogo no altera entregas ya guardadas, su historial, su Word ni el Excel.

## Scope

**In:**

- Tabla `company_receivers`: personas que reciben, por empresa, con nombre único por empresa y como máximo una predeterminada.
- `GET /api/companies/{company}/receivers`: lista de la empresa. `EDITOR` y `VIEWER`.
- `POST`, `PUT` y `DELETE` sobre `/api/companies/{company}/receivers[/{receiver}]`. Solo `EDITOR`.
- `CompanyReceiverPolicy` (o métodos en `CompanyPolicy`) con escritura solo para `EDITOR`.
- Marcar una persona como predeterminada desmarca a la anterior de la misma empresa. Puede no haber ninguna.
- Validación en Laravel de `received_by_name` al guardar la entrega: vacío, igual al valor ya guardado en esa entrega, o el nombre de una persona del catálogo de la empresa del registro.
- Al eliminar una empresa (SPEC 35), sus personas se borran con ella y `deletion-impact` agrega `receivers_count`.
- Frontend `/companies`: opción «Personas que reciben» en el menú de acciones de cada empresa (solo `EDITOR`). Abre un diálogo con la lista y permite crear, editar, eliminar y marcar la predeterminada.
- Frontend de entrega: el campo «Recibe» pasa de input a selector con las personas de la empresa, una opción vacía y una opción «Agregar persona…» que crea la persona en el catálogo y la selecciona.
- En una entrega nueva se preselecciona la persona predeterminada, si existe.
- En una entrega guardada cuyo nombre ya no está en la lista, el selector muestra ese nombre como opción actual con la marca «no está en la lista».
- Tests backend y frontend, documentación y checkpoint en navegador con `EDITOR` y `VIEWER`.

**Out of scope (for future specs):**

- Sembrar el catálogo con los nombres ya usados en entregas existentes. El catálogo empieza vacío.
- Convertir `received_by_name` en una llave foránea (`receiver_id`).
- Datos extra de la persona (cargo, teléfono, firma, identificación).
- Editar o eliminar personas desde el formulario de entrega. Ahí solo se agregan.
- Bitácora o historial de cambios del catálogo.
- Hacer «Recibe» obligatorio.
- Catálogo para «Entrega» (`delivered_by_name`).
- Cambios en el formato del Word o del Excel.
- Pantalla de detalle `/companies/[id]` (sigue en `docs/BACKLOG.md`).

## Data model

Tabla nueva `company_receivers`, migración `backend/database/migrations/2026_12_18_000001_create_company_receivers_table.php`:

| Columna | Tipo | Nulo | Notas |
| --- | --- | --- | --- |
| `id` | bigint | No | PK |
| `company_id` | bigint | No | FK a `companies.id`, `cascadeOnDelete` |
| `name` | string(255) | No | Con `trim`. Check `length(btrim(name)) > 0` |
| `is_default` | boolean | No | Default `false` |
| `created_at`, `updated_at` | timestamp | Sí | |

Índices:

- `company_receivers_company_normalized_name_unique`: único en `(company_id, LOWER(BTRIM(name)))`, igual que `companies_normalized_name_unique`.
- `company_receivers_one_default_per_company`: único parcial en `(company_id) WHERE is_default`.

Modelo `App\Models\CompanyReceiver` y relación `Company::receivers()` (`hasMany`, orden por `name`).

`deliveries.received_by_name` no cambia: sigue siendo `string` nullable con su check actual.

### Contrato de API

Todas las rutas requieren sesión Sanctum y CSRF. El `{receiver}` usa scoped binding: una persona de otra empresa devuelve `404`.

`GET /api/companies/{company}/receivers` devuelve `200`, sin paginación, ordenado por `name`:

```json
{
  "data": [
    { "id": 3, "company_id": 1, "name": "Ana López", "is_default": true, "created_at": "2026-12-18T17:04:11.000000Z" },
    { "id": 4, "company_id": 1, "name": "Luis Pérez", "is_default": false, "created_at": "2026-12-18T17:05:02.000000Z" }
  ]
}
```

`POST /api/companies/{company}/receivers` acepta `{ "name": "Ana López", "is_default": false }` y devuelve `201` con `{ "data": { ... } }`.

`PUT /api/companies/{company}/receivers/{receiver}` acepta `{ "name": "Ana López", "is_default": true }` y devuelve `200` con `{ "data": { ... } }`.

`DELETE /api/companies/{company}/receivers/{receiver}` devuelve `204` sin cuerpo.

Reglas:

- `name` requerido, `trim`, hasta 255 caracteres.
- Un nombre equivalente (trim y sin distinguir mayúsculas) al de **otra** persona de la **misma** empresa devuelve `422` con `errors.name = ["A receiver with this name already exists for this company."]`. El mismo nombre en otra empresa es válido. Cambiar solo mayúsculas o espacios de la misma persona es válido.
- `is_default` opcional en `POST` (default `false`) y en `PUT` (si falta, se conserva).
- Con `is_default = true`, dentro de una transacción con la empresa bloqueada (`lockForUpdate()`), se desmarca la predeterminada anterior y se marca esta.
- Eliminar a la predeterminada deja a la empresa sin predeterminada.
- La carrera de dos altas equivalentes la resuelve el índice único: `422`, como en empresas.
- `401` sin sesión, `403` para `VIEWER` en `POST`, `PUT` y `DELETE`, `404` si la empresa o la persona no existe.

### Cambio en la entrega

`UpsertDeliveryRequest` agrega una regla a `received_by_name` (después del `trim` existente). Es válido si es:

1. `null` (vacío), o
2. igual (exacto, tras `trim`) al `received_by_name` ya guardado en la entrega de ese registro, o
3. igual, sin distinguir mayúsculas ni espacios externos, al nombre de una persona del catálogo de la empresa del registro. Se guarda el nombre tal como está en el catálogo.

Si no, `422` con `errors.received_by_name = ["The receiver must be one of the company's receivers."]`.

### Impacto al eliminar empresa

`GET /api/companies/{id}/deletion-impact` agrega `"receivers_count": 2`. `DeleteCompany` no cambia su orden: las personas caen por `cascadeOnDelete` al borrar la empresa.

### Estructuras frontend

```ts
type CompanyReceiver = {
  id: number;
  company_id: number;
  name: string;
  is_default: boolean;
  created_at: string;
};
```

Archivos nuevos en `frontend/src/features/companies/`:

- `services/company-receivers.service.ts`: `listCompanyReceivers`, `createCompanyReceiver`, `updateCompanyReceiver`, `deleteCompanyReceiver`.
- `hooks/use-company-receivers.ts`: consulta con la key `["companies", companyId, "receivers"]` y las tres mutaciones, que invalidan esa key.
- `schemas/company-receiver.schema.ts`: nombre requerido, hasta 255.
- `components/company-receivers-dialog.tsx`: lista, alta, edición en línea, confirmación de borrado y marca de predeterminada.

Archivos nuevos en `frontend/src/features/deliveries/components/`:

- `received-by-select.tsx`: selector de «Recibe».
- `add-receiver-dialog.tsx`: alta rápida desde la entrega.

`CompanyDeletionImpact` del frontend agrega `receivers_count`.

## Implementation plan

1. **Backend, tabla y lectura.** Crear la migración, `CompanyReceiver`, `Company::receivers()`, la factory `CompanyReceiverFactory`, `CompanyReceiverResource` y `GET /api/companies/{company}/receivers` en `CompanyReceiverController::index`. Tests en `backend/tests/Feature/CompanyReceiversApiTest.php`: orden por nombre, solo los de la empresa, `VIEWER` lee, `401`, `404`. Un test en `DatabaseSchemaTest` comprueba los dos índices y el check.
2. **Backend, escritura.** Agregar `store`, `update` y `destroy`, los Form Requests `StoreCompanyReceiverRequest` y `UpdateCompanyReceiverRequest` (con la regla de nombre único por empresa, excluyendo la propia persona), la policy y la acción `App\Domain\Companies\Actions\SetDefaultCompanyReceiver` con el bloqueo de la empresa. Traducir la violación del índice único a `422`. Tests: alta, duplicado `422`, mismo nombre en otra empresa `201`, cambio de mayúsculas `200`, marcar predeterminada desmarca la anterior, eliminar la predeterminada deja ninguna, persona de otra empresa `404`, `VIEWER` `403`. Agregar las tres rutas a `ViewerAuthorizationMatrixTest`.
3. **Backend, entrega e impacto.** Agregar la regla de `received_by_name` en `UpsertDeliveryRequest` y guardar el nombre con la grafía del catálogo. Agregar `receivers_count` a `CompanyDeletionImpact`. Tests en `backend/tests/Feature/Deliveries/`: nombre del catálogo `200`, nombre ajeno `422`, nombre viejo ya guardado se conserva `200`, vacío `200`, nombre de otra empresa `422`. Tests en `CompanyDeletionTest`: el conteo y que las personas desaparecen. Comprobar que `EndToEndJourneyTest` y las pruebas de entrega existentes siguen pasando; las que usan un `received_by_name` libre crean antes la persona.
4. **Backend, calidad.** `make test` y `make pint ARGS="<archivos tocados>"` pasan.
5. **Frontend, servicio y hooks.** Antes de tocar código Next.js, leer `frontend/AGENTS.md`. Crear el servicio, los hooks y el esquema. Tests unitarios del servicio.
6. **Frontend, `/companies`.** Agregar «Personas que reciben» a `company-actions-menu.tsx`, que abre `company-receivers-dialog.tsx` (Dialog en escritorio, Sheet en móvil, como `edit-company-container.tsx`). El diálogo muestra estado de carga, error con reintento y lista vacía («Esta empresa aún no tiene personas que reciben»). Cada fila muestra el nombre, la insignia «Predeterminada» y acciones «Editar», «Marcar como predeterminada» y «Eliminar» (con confirmación simple que aclara que las entregas guardadas conservan el nombre). El estado del diálogo se reinicia con `useResetOnHide`. Mostrar `receivers_count` en el resumen de `delete-company-dialog.tsx`.
7. **Frontend, entrega.** Crear `received-by-select.tsx` con `ui/select.tsx` y usarlo en `delivery-form.tsx` en lugar del input, con el `FormField` «Recibe» y la insignia de opcional. Opciones: «Sin nombre» (vacío), las personas de la empresa del registro, el nombre guardado si no está en la lista (con «no está en la lista») y «Agregar persona…». Esta última abre `add-receiver-dialog.tsx`, que crea la persona con `is_default = false` y la selecciona. En una entrega nueva (`delivery === null`), cuando la lista carga y el campo no se ha tocado, se asigna la predeterminada. Si la lista falla, el selector muestra el error con reintento y conserva el valor actual. Tests de componente: preselección, nombre viejo, alta rápida, error del backend en el campo.
8. **Frontend, calidad.** En `frontend/`: `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build` pasan.
9. **Documentación y checkpoint.** Actualizar `docs/business-rules.md` (regla nueva del catálogo y de `received_by_name`), `docs/data-model.md`, `docs/backend/api-contract.md`, `docs/backend/validation-authorization.md`, `docs/frontend/features/companies.md` y `docs/frontend/features/deliveries.md`. Agregar la fila de este SPEC en `docs/roadmap.md` y quitar la referencia «SPEC 41» de los respaldos en la fila 8.18 y en `docs/BACKLOG.md` (los respaldos quedan sin número asignado). Hacer el checkpoint en navegador y registrarlo en `docs/frontend/verification-log.md`. Marcar este SPEC como `Implemented`.

## Acceptance criteria

- [x] `GET /api/companies/{id}/receivers` devuelve solo las personas de esa empresa, ordenadas por nombre, a `EDITOR` y a `VIEWER`.
- [x] `POST` como `EDITOR` crea la persona y devuelve `201`; un nombre equivalente al de otra persona de la misma empresa devuelve `422`; el mismo nombre en otra empresa devuelve `201`.
- [x] `PUT` con `is_default = true` deja exactamente una predeterminada en la empresa.
- [x] `DELETE` devuelve `204`; eliminar a la predeterminada deja a la empresa sin predeterminada.
- [x] Una persona de otra empresa en la URL devuelve `404`.
- [x] `VIEWER` recibe `403` en `POST`, `PUT` y `DELETE`; sin sesión, `401`.
- [x] Guardar una entrega con un `received_by_name` que no está en el catálogo ni es el valor ya guardado devuelve `422` en `received_by_name`.
- [x] Guardar una entrega existente sin cambiar un nombre que ya no está en el catálogo devuelve `200` y conserva el nombre.
- [x] Editar o eliminar una persona no cambia `received_by_name` de ninguna entrega, ni su Word ni el Excel.
- [x] Eliminar una empresa borra sus personas y `deletion-impact` muestra `receivers_count`.
- [x] En `/companies`, solo `EDITOR` ve «Personas que reciben»; desde el diálogo se crea, edita, elimina y marca la predeterminada, y la lista se actualiza sin recargar.
- [x] En la entrega, «Recibe» es un selector con las personas de la empresa del registro, «Sin nombre» y «Agregar persona…».
- [x] «Agregar persona…» crea la persona, la selecciona y aparece después en el diálogo de `/companies`.
- [x] Una entrega nueva de una empresa con predeterminada abre con esa persona seleccionada; sin predeterminada, abre con «Sin nombre».
- [x] Una entrega guardada con un nombre que ya no está en la lista muestra ese nombre seleccionado con la marca «no está en la lista».
- [x] Con «Sin nombre», el Word sigue mostrando «Nombre y firma».
- [x] `make test` pasa, Pint pasa en los archivos modificados, y en `frontend/` pasan `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build`.
- [x] El checkpoint en navegador con `EDITOR` y `VIEWER` está en `docs/frontend/verification-log.md`.

## Decisions

- **Sí: la entrega guarda una copia del nombre.** Elegido por el usuario. Las entregas pasadas, su historial, su Word y el Excel no cambian al editar o eliminar a una persona.
- **No: `receiver_id` como llave foránea.** Renombrar cambiaría entregas pasadas y eliminar exigiría resolver qué pasa con ellas.
- **Sí: el selector solo ofrece la lista, con alta rápida desde la entrega.** Elegido por el usuario. Editar y eliminar solo en `/companies`.
- **Sí: la gestión vive en el menú de acciones de `/companies`.** Elegido por el usuario. Reutiliza el menú de SPEC 35.
- **Sí: Laravel valida que el nombre sea del catálogo o el ya guardado.** Laravel es la autoridad de reglas de negocio; la UI no basta. Aceptar el valor guardado permite reabrir entregas con nombres antiguos.
- **Sí: «Recibe» sigue opcional.** Elegido por el usuario. El Word conserva «Nombre y firma».
- **No: sembrar el catálogo con nombres de entregas existentes.** Elegido por el usuario. Cada empresa lo carga a mano.
- **Sí: persona predeterminada, marcada a mano, como máximo una por empresa.** Elegido por el usuario. Se garantiza con un índice único parcial además de la transacción.
- **No: la primera persona queda predeterminada automáticamente, ni la predeterminada pasa a otra al eliminarla.** Elegido por el usuario: puede no haber ninguna.
- **Sí: la predeterminada solo se preselecciona en entregas nuevas.** Elegido por el usuario. Una entrega guardada muestra lo guardado, aunque esté vacío.
- **Sí: nombres únicos por empresa, sin distinguir mayúsculas ni espacios externos.** Elegido por el usuario. Misma regla que el nombre de empresa.
- **Sí: solo `EDITOR` escribe; `VIEWER` no ve la opción en `/companies`.** Elegido por el usuario. La lectura de la API queda abierta a `VIEWER`, como el resto de las consultas.
- **Sí: sin bitácora del catálogo.** Elegido por el usuario. El cambio de «Recibe» de cada entrega ya queda en el historial de la entrega.
- **Sí: `cascadeOnDelete` en `company_receivers.company_id`.** Es un catálogo sin auditoría; la regla de SPEC 35 de no usar cascada protege registros e historial, no catálogos. El usuario aceptó que se borren con la empresa.
- **Sí: este SPEC toma el número 41.** Elegido por el usuario. Los respaldos de producción, antes reservados como SPEC 41, quedan sin número.

## Risks

| Riesgo | Mitigación |
| --- | --- |
| Pruebas o datos existentes guardan entregas con nombres libres que ya no pasan la validación. | La regla acepta el valor ya guardado. Las pruebas que crean entregas nuevas con nombre crean antes la persona. |
| Se elimina una persona mientras otro usuario tiene abierta una entrega con ella seleccionada. | Al guardar, si no es el valor ya guardado, Laravel responde `422` en el campo y la UI muestra el error para elegir otra. |
| La preselección pisa un valor que el usuario ya eligió en una entrega nueva. | Solo se asigna si el campo no se ha tocado. |
| Dos `EDITOR` marcan predeterminadas distintas a la vez. | Bloqueo de la empresa en la transacción e índice único parcial. |

## What is **not** in this spec

- Sembrar el catálogo con nombres de entregas existentes.
- `receiver_id` como llave foránea en `deliveries`.
- Datos extra de la persona.
- Editar o eliminar personas desde la entrega.
- Bitácora del catálogo.
- «Recibe» obligatorio.
- Catálogo para «Entrega».
- Cambios al formato del Word o del Excel.
- Pantalla `/companies/[id]`.
