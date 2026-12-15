# SPEC 35 — Editar y eliminar empresas

> **Status:** Implemented
> **Depends on:** SPEC 03, SPEC 10, SPEC 23, SPEC 31
> **Date:** 2026-12-15
> **Objective:** Permitir que un `EDITOR` renombre una empresa y la elimine junto con todo lo derivado (registros, imágenes, procesamientos de IA, entregas e historial), con una confirmación que exige escribir el nombre de la empresa.

## Why this spec exists

SPEC 03 dejó el catálogo como inmutable: sin renombrar ni eliminar. Una empresa con el nombre mal escrito o creada por error hoy no se puede corregir ni quitar.

Este SPEC **revierte la regla 9 de `docs/business-rules.md`** («Company Name Rule»: el nombre es fijo y los registros históricos siempre muestran el mismo nombre). Ahora el nombre es una corrección: al renombrar, reportes, Excel, Word y listados muestran el nombre nuevo. El historial de cambios de un registro ya guardado conserva el nombre antiguo, porque `history_changes` guarda el texto del nombre y no el id (SPEC 10).

Eliminar es un borrado en cascada **irreversible** de registros confirmados y de su bitácora de auditoría. Hoy las FK lo impiden a propósito: `records.company_id`, `history_events.record_id` e `histories.record_id` son `restrictOnDelete`. Por eso el cascade no se logra cambiando las FK, sino con una acción de dominio explícita que borra en orden dentro de una transacción. Nadie más puede borrar en cascada por accidente.

## Scope

**In:**

- `PUT /api/companies/{id}`: renombra la empresa. Solo `EDITOR`; `VIEWER` recibe `403`.
- `GET /api/companies/{id}/deletion-impact`: devuelve cuánto se borraría. Solo `EDITOR`.
- `DELETE /api/companies/{id}` con `confirm_name`: elimina la empresa y todo lo derivado. Solo `EDITOR`.
- `CompanyPolicy::update()` y `CompanyPolicy::delete()`, ambas solo para `EDITOR`.
- Form Requests `UpdateCompanyRequest` y `DeleteCompanyRequest`. El primero comparte con `StoreCompanyRequest` la regla de nombre (trim, máximo 255, duplicado sin distinguir mayúsculas) y la excluye a sí misma.
- Acción de dominio `App\Domain\Companies\Actions\DeleteCompany`, que borra en una transacción y después borra los archivos del disco `record_images`.
- Una línea de log de Laravel con la eliminación (usuario, empresa y conteos).
- Frontend en `/companies`: menú de acciones por fila y tarjeta (solo `EDITOR`) con «Editar» y «Eliminar». «Editar» reutiliza el formulario y el contenedor Dialog/Sheet de crear. «Eliminar» abre un diálogo que muestra el impacto y exige escribir el nombre exacto.
- Tests backend y frontend, y checkpoint en navegador con `EDITOR` y `VIEWER`.
- Actualizar `docs/business-rules.md` (regla 9), `docs/data-model.md` (línea «Company names are fixed…»), `docs/backend/api-contract.md`, `docs/backend/validation-authorization.md`, `docs/frontend/features/companies.md`, `docs/roadmap.md` y `docs/frontend/verification-log.md`.

**Out of scope (for future specs):**

- Borrado lógico (`deleted_at`) o papelera con restauración.
- Tabla de auditoría de empresas (`company_audits`) o una pantalla para consultarla. El único rastro es el log de Laravel.
- Bitácora del renombrado. El rename no deja evento propio.
- Fusionar dos empresas.
- Eliminar o editar en lote.
- Eliminar un registro suelto. Solo se borran registros como consecuencia de eliminar su empresa.
- Pantalla de detalle `/companies/[id]` (sigue en `docs/BACKLOG.md`).
- Cambios en `MoneyToWordsService`, reportes, entregas o el formato de los documentos.
- Cambiar las FK `restrictOnDelete` existentes ni agregar migraciones.

## Data model

No hay tablas ni columnas nuevas. No hay migración. Las FK `restrictOnDelete` se conservan.

**Orden de borrado** de `DeleteCompany`, dentro de `DB::transaction` y con la empresa bloqueada con `lockForUpdate()`:

| Paso | Tabla | Cómo |
| --- | --- | --- |
| 1 | `histories` (legado) | `whereIn('record_id', $recordIds)` |
| 2 | `history_events` | `whereIn('record_id', $recordIds)`. Sus `history_changes` caen por `cascadeOnDelete`. |
| 3 | `records` | `whereIn('id', $recordIds)`. Caen por FK: `record_details`, `images`, `ai_processings`, `deliveries` y `delivery_cash_denominations`. |
| 4 | `companies` | `delete()` |

Antes del paso 1 se leen `$recordIds` y `images.file_path` de esos registros. Los archivos se borran **después del commit** con `RecordImageStorage::deleteQuietly()`, que ya reporta y traga el error. Si un archivo no se puede borrar, la empresa ya se eliminó y el archivo queda huérfano con su error registrado.

El paso 1 depende de que `histories` siga existiendo tras SPEC 31 (la migración `group_history_into_events` la deja con FK a `records`). Si el paso 1 de implementación muestra que la tabla ya no existe, se omite esa fila.

### Contrato de API

`PUT /api/companies/{id}` acepta `{ "name": "Acme S.A." }` y devuelve `200`:

```json
{ "data": { "id": 1, "name": "Acme S.A.", "created_at": "2026-01-12T17:04:11.000000Z" } }
```

- `name` requerido, de hasta 255 caracteres, con trim.
- Un nombre equivalente al de **otra** empresa (trim y sin distinguir mayúsculas) devuelve `422` con `errors.name = ["A company with this name already exists."]`, el mismo texto de SPEC 03.
- Cambiar solo mayúsculas o espacios de la **misma** empresa es válido.
- Si el nombre no cambia, devuelve `200` sin escribir.
- `404` si no existe; `403` para `VIEWER`.
- La carrera de dos renombres equivalentes la resuelve el índice `companies_normalized_name_unique`, igual que en `store`: `422`.

`GET /api/companies/{id}/deletion-impact` devuelve `200`:

```json
{
  "data": {
    "company": { "id": 1, "name": "Acme" },
    "records_total": 5,
    "records_by_status": { "CONFIRMED": 3, "NEEDS_REVIEW": 1, "CANCELED": 1 },
    "deliveries_count": 2,
    "images_count": 4,
    "history_events_count": 17
  }
}
```

- `records_by_status` incluye solo estados con registros.
- `404` si no existe; `403` para `VIEWER`.
- Es una consulta de lectura. El conteo puede cambiar antes del `DELETE`; la acción no depende de él.

`DELETE /api/companies/{id}` acepta `{ "confirm_name": "Acme" }` y devuelve `204` sin cuerpo.

- `confirm_name` es requerido y debe ser **idéntico** al nombre guardado de la empresa (comparación exacta, con mayúsculas y espacios; solo se aplica `trim` al texto recibido). Si no coincide, `422` con `errors.confirm_name = ["The confirmation name does not match the company name."]` y no se borra nada.
- `404` si no existe; `403` para `VIEWER`.
- Si algo falla dentro de la transacción, se revierte todo y responde `500`.

Log de Laravel al eliminar, nivel `info`, canal por defecto:

```text
company.deleted user_id=3 company_id=1 company_name="Acme" records=5 deliveries=2 images=4 history_events=17
```

### Estructuras frontend

```ts
type CompanyDeletionImpact = {
  company: { id: number; name: string };
  records_total: number;
  records_by_status: Partial<Record<RecordStatus, number>>;
  deliveries_count: number;
  images_count: number;
  history_events_count: number;
};
```

Se agregan a `frontend/src/features/companies/`: `updateCompany`, `getCompanyDeletionImpact` y `deleteCompany` en `services/companies.service.ts`, sus hooks en `hooks/`, y los componentes `company-actions-menu.tsx`, `edit-company-container.tsx` y `delete-company-dialog.tsx`. El esquema de `schemas/company.schema.ts` se reutiliza para el nombre.

## Implementation plan

1. **Backend, renombrar.** Agregar `update` y `delete` a `CompanyPolicy`. Crear `UpdateCompanyRequest` (regla de nombre compartida con `StoreCompanyRequest`, excluyendo el propio id) y la ruta `PUT /api/companies/{company}` en `backend/routes/api.php` con `CompanyController::update`, que también traduce la violación de `companies_normalized_name_unique` a `422`. Tests en `CompaniesApiTest`: `EDITOR` renombra, `VIEWER` recibe `403`, duplicado de otra empresa `422`, mismo nombre con otras mayúsculas `200`, sin cambio `200`, `404`, anónimo `401`.
2. **Backend, impacto.** Crear `GET /api/companies/{company}/deletion-impact` con una consulta de conteos. Tests: conteos por estado, entregas, imágenes y eventos; empresa sin registros devuelve ceros; `VIEWER` `403`; `404`.
3. **Backend, eliminar.** Crear `App\Domain\Companies\Actions\DeleteCompany`, `DeleteCompanyRequest` y `CompanyController::destroy` con la ruta `DELETE`. Tests: empresa sin registros; empresa con registros confirmados, cancelados y en revisión; con entrega y denominaciones; con imagen (el archivo del disco `record_images` desaparece, usando `Storage::fake`); `confirm_name` incorrecto o ausente `422` sin borrar nada; `VIEWER` `403`; `404`; una falla simulada en un paso revierte todo; otra empresa y sus registros quedan intactos; se emite la línea de log.
4. **Backend, calidad.** `make test` y `make pint ARGS="<archivos tocados>"` pasan. Comprobar que `ProcessImageJob` no falla de forma ruidosa si el registro ya no existe (una imagen en `PENDING` o `PROCESSING` al borrar la empresa). Si falla, ajustar el job para terminar sin error y agregar un test.
5. **Frontend, servicio y hooks.** Antes de tocar código Next.js, leer `frontend/AGENTS.md`. Agregar `updateCompany`, `getCompanyDeletionImpact`, `deleteCompany` y sus hooks (TanStack Query). Las tres mutaciones invalidan el listado de empresas. `deleteCompany` también invalida las consultas de registros, dashboard y reportes. Las llamadas van por el BFF same-origin; verificar que `src/app/api/[...path]/route.ts` exporta `PUT` además de `DELETE`. Tests unitarios del servicio.
6. **Frontend, editar.** Crear `company-actions-menu.tsx` (usa `ui/dropdown-menu.tsx`) y `edit-company-container.tsx`, que reutiliza `create-company-form.tsx` con el nombre precargado y el título «Editar empresa». Mostrar el menú en `companies-table.tsx` y `companies-card-list.tsx` solo si `role === "EDITOR"`. El botón del menú no activa el enlace de la fila. Reutilizar `getCompanyNameErrorMessage` para el duplicado. Mensaje de éxito «Empresa actualizada».
7. **Frontend, eliminar.** Crear `delete-company-dialog.tsx`. Al abrirlo carga `deletion-impact` con estados de carga y error con reintento. Muestra el resumen («Se eliminarán N registros (X confirmados…), N entregas, N imágenes y su historial») y un aviso de que no se puede deshacer. El botón «Eliminar empresa» queda deshabilitado hasta que el campo coincida exactamente con el nombre. Mientras la petición está pendiente no se puede cerrar. Al terminar, cierra, actualiza el listado y muestra «Empresa eliminada». Si la página actual queda vacía, vuelve a la anterior. El estado del diálogo se reinicia con `useResetOnHide` (`frontend/AGENTS.md`).
8. **Frontend, calidad.** Tests de componentes: menú oculto para `VIEWER`, edición precargada, error de duplicado, botón de eliminar deshabilitado hasta escribir el nombre, resumen de impacto. En `frontend/`: `npm test`, `npm run lint`, `npx tsc --noEmit`, `npm run build` pasan.
9. **Documentación y checkpoint.** Actualizar los documentos listados en el alcance, incluida la regla 9. Hacer el checkpoint en navegador (ver criterios) y registrarlo en `docs/frontend/verification-log.md`. Marcar este SPEC como `Implemented` y actualizar la fila 8.5 de `docs/roadmap.md`.

## Acceptance criteria

- [x] `PUT /api/companies/{id}` como `EDITOR` renombra la empresa y devuelve `200` con `{data:{id,name,created_at}}`.
- [x] Renombrar a un nombre que ya usa **otra** empresa, sin importar mayúsculas ni espacios externos, devuelve `422` con el mensaje de SPEC 03.
- [x] Cambiar «acme» a «Acme» en la misma empresa devuelve `200`.
- [x] Tras renombrar, un registro de esa empresa aparece con el nombre nuevo en `GET /api/records`, en `GET /api/reports` y en el Excel; su historial de cambios anterior conserva el nombre antiguo.
- [x] `GET /api/companies/{id}/deletion-impact` devuelve los conteos correctos de registros por estado, entregas, imágenes y eventos de historial.
- [x] `DELETE` con `confirm_name` correcto devuelve `204` y deja a cero las filas de `companies`, `records`, `record_details`, `images`, `ai_processings`, `deliveries`, `delivery_cash_denominations`, `history_events` e `history_changes` de esa empresa.
- [x] El archivo de imagen de cada registro eliminado deja de existir en el disco `record_images`.
- [x] `DELETE` con `confirm_name` ausente o distinto devuelve `422` y no borra nada.
- [x] Una falla en un paso del borrado revierte la transacción: la empresa y sus registros siguen completos.
- [x] Otras empresas, sus registros y su historial no cambian tras eliminar una.
- [x] `VIEWER` recibe `403` en `PUT`, `DELETE` y `deletion-impact`; sin sesión, `401`; id inexistente, `404`.
- [x] Eliminar escribe en el log una línea `company.deleted` con usuario, empresa y conteos.
- [x] Una imagen en `PENDING` o `PROCESSING` de una empresa eliminada no deja un job fallido ruidoso.
- [x] Las FK `restrictOnDelete` existentes no cambian y no hay migraciones nuevas.
- [x] En `/companies`, solo `EDITOR` ve el menú «Editar / Eliminar» en cada fila y tarjeta; `VIEWER` no lo ve. Hacer clic en el menú no navega a `/records`.
- [x] «Editar» abre el formulario con el nombre precargado, muestra el error de duplicado en el campo y, al guardar, cierra el diálogo, actualiza el listado y muestra «Empresa actualizada».
- [x] «Eliminar» muestra el resumen de impacto y mantiene deshabilitado el botón hasta que el texto sea idéntico al nombre.
- [x] Tras eliminar, el listado se actualiza, aparece «Empresa eliminada» y las pantallas de registros, dashboard y reportes ya no muestran datos de esa empresa.
- [x] La suite backend pasa con `make test`, `pint` no reporta cambios, y en `frontend/` pasan `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build`.
- [x] `docs/business-rules.md` ya no dice que el nombre es fijo, y el checkpoint en navegador con `EDITOR` y `VIEWER` está en `docs/frontend/verification-log.md`.

## Decisions

- **Sí:** el cascade vive en una acción de dominio explícita (`DeleteCompany`) que borra en orden dentro de una transacción. Mantiene los datos protegidos contra cualquier otro `DELETE`.
- **No:** cambiar las FK a `cascadeOnDelete`. Un `DELETE` futuro de un registro o una empresa arrastraría datos y bitácora sin aviso.
- **Sí:** la salvaguarda es escribir el nombre exacto, validada en el backend con `confirm_name`. La protección no depende de la UI.
- **No:** bloquear la eliminación cuando hay registros confirmados. El usuario quiere borrar también lo derivado.
- **Sí:** el rename aplica en todas partes. Es una corrección y no se conservan nombres anteriores en reportes ni documentos. Se reemplaza la regla 9.
- **No:** limitar el rename a empresas sin confirmados. Impediría corregir errores de captura.
- **Sí:** el único rastro es una línea de log de Laravel. La tabla de auditoría es otro SPEC si hace falta.
- **No:** bitácora del renombrado.
- **Sí:** un endpoint `deletion-impact` aparte para mostrar el resumen. El listado ya trae `records_count`, pero solo de `CONFIRMED`, y no sirve para el aviso de borrado.
- **Sí:** los archivos se borran después del commit y con `deleteQuietly`. Un archivo huérfano es preferible a una base de datos revertida con archivos ya perdidos.
- **Sí:** solo `EDITOR`, igual que crear. `VIEWER` recibe `403`.
- **Sí:** menú de acciones por fila, con el clic de la fila hacia `/records` intacto.
- **Sí:** `DELETE` responde `204` sin cuerpo, y el nombre de confirmación va en el cuerpo de la petición.
- **No:** pantalla `/companies/[id]`. Sigue en el backlog.

## Risks

| Riesgo | Mitigación |
| --- | --- |
| Pérdida irreversible de registros confirmados y de su bitácora por un clic equivocado. | Nombre exacto obligatorio, validado en el backend, más resumen del impacto y línea de log. |
| Un archivo queda huérfano en `record_images` si falla su borrado. | `deleteQuietly` reporta el error. Es un residuo en disco, no un dato de negocio. |
| Un `ProcessImageJob` pendiente corre después de borrar la empresa. | El paso 4 verifica que el job termine sin error ruidoso si ya no existe el registro. |
| Otro usuario edita un registro de la empresa mientras se elimina. | La empresa se bloquea con `lockForUpdate()` y los registros se leen dentro de la transacción. |
| Los reportes y el Excel emitidos antes cambian de totales al borrar datos confirmados. | Es la consecuencia aceptada del cascade. El diálogo lo muestra con el conteo de confirmados. |
| Una entrega o un Word ya entregado deja de poder regenerarse. | Es consecuencia del cascade. El Word se genera al descargarlo y no se guarda (SPEC 12). |

## What is **not** in this spec

- Borrado lógico, papelera o restauración.
- Tabla o pantalla de auditoría de empresas.
- Fusión de empresas.
- Edición o eliminación en lote.
- Eliminar registros sueltos.
- Pantalla de detalle `/companies/[id]`.
- Cambios a las FK existentes o migraciones nuevas.
- Cambios al formato de reportes, Excel o Word.
