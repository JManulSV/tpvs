# SPEC 39 — Pruebas de liberación

> **Status:** Implemented
> **Depends on:** SPEC 08, SPEC 09, SPEC 11, SPEC 12, SPEC 13, SPEC 27, SPEC 28, SPEC 37, SPEC 38
> **Date:** 2026-12-16
> **Objective:** Comprobar, con una lista de liberación que se pueda repetir, que los 6 flujos normales y los 12 de fallo de la fase 8.17 tienen prueba automática y resultado correcto, y corregir cada falla antes de liberar.

## Why this spec exists

Es la fase 8.17 del roadmap. El SPEC 38 probó el recorrido feliz de punta a punta y la autorización de `VIEWER`, y dejó fuera los casos de fallo.

Casi todos los casos de la 8.17 ya tienen una prueba en su módulo, pero repartida entre muchos archivos. Nadie ha comprobado que la lista esté completa ni la ha cruzado con el modelo real. Este SPEC hace ese inventario, cubre los huecos y deja una lista en `docs/release-checklist.md` para repetirla antes de cada despliegue. El roadmap dice que una falla sin resolver bloquea la liberación, así que todo hallazgo se corrige dentro de este SPEC.

## Scope

**In:**

- `docs/release-checklist.md`: los 18 casos, cada uno con su resultado esperado, la prueba automática que lo cubre y su resultado, más los requisitos para liberar (checks completos).
- Inventario de cobertura: cada caso apunta a una prueba que ya existe, o se marca como hueco.
- Una prueba de backend por hueco, en el archivo de prueba de su módulo, contra `tpvs_test`.
- `test-images/ilegible.jpeg`: una copia de `test-images/nuevo-formato.png` desenfocada y en baja resolución, generada una sola vez y guardada en el repositorio.
- Checkpoint de navegador con `make up-ai` y `qwen2.5vl:3b`, sobre la base de desarrollo con respaldo previo, para los casos que dependen de lo que lee el modelo: imagen legible, imagen ilegible, empresa desconocida y varios movimientos.
- Corrección dentro de este SPEC de **todos** los hallazgos, incluidos los que cambian reglas de negocio o el contrato de la API, cada uno con su prueba y su documentación.
- Documentación: `docs/release-checklist.md`, `docs/README.md`, `docs/backend/testing.md`, `docs/frontend/verification-log.md`, `docs/roadmap.md` y los documentos que cambie cada hallazgo (`docs/business-rules.md`, `docs/backend/api-contract.md`).

**Out of scope (for future specs):**

- Despliegue en la LAN, stack de producción (`compose.prod.yaml`) y Ollama en otra PC (fase 8.18).
- Respaldo y restauración de la base de datos como procedimiento de operación (fase 8.18).
- Una suite `@playwright/test` en el repositorio.
- Un archivo `ReleaseFailureFlowsTest` que reúna todos los casos de fallo.
- Repetir en el navegador los casos de fallo que no dependen del modelo (JSON inválido, efectivo que no cuadra, entrega con importe anterior, etc.).
- Integración con WhatsApp.

## Data model

Este SPEC no introduce tablas, migraciones ni cambios de API por sí mismo. Reusa el modelo de los SPEC 08 a 38. Un hallazgo puede cambiar el modelo o la API; si pasa, el cambio se documenta en el hallazgo (ver el plan, paso 6).

### Casos de liberación

Cada caso tiene un identificador fijo, que se usa igual en `docs/release-checklist.md` y en el log de verificación. La columna «Prueba candidata» es el punto de partida del inventario: el paso 1 confirma que la prueba comprueba lo esperado, o marca el caso como hueco.

| ID | Caso | Resultado esperado | Prueba candidata | Modelo real |
| --- | --- | --- | --- | --- |
| N1 | Imagen legible | `NEEDS_REVIEW` con periodo, porcentaje y movimientos; con empresa si existe en el catálogo (si no, queda sin resolver y no se confirma); la IA nunca confirma. | `ProcessImageJobTest::test_usable_extraction_is_persisted_for_human_review_without_confirmation`, `EndToEndJourneyTest` | Sí (`nuevo-formato.png`) |
| N2 | Varios movimientos | Un `record_details` por movimiento, en orden; comisión y retorno calculados una vez sobre el ingreso total. | `RecordExtractionServiceTest::test_it_resolves_company_exactly_and_persists_ordered_financial_proposals`, `test_a_record_with_three_movements_counts_its_return_once` | Sí (`prueba2.jpeg`) |
| N3 | Revisión y confirmación | `EDITOR` corrige y confirma; queda `CONFIRMED` con historial. | `Feature/Records/ConfirmRecordTest`, `UpdateRecordTest` | Sí |
| N4 | Entrega válida | La preparación se guarda con transferencia, efectivo y denominaciones que cuadran. | `Feature/Deliveries/PrepareDeliveryTest` | No |
| N5 | Word | `.docx` válido con imagen, importes y nombres. | `DeliveryDocumentApiTest`, `EndToEndJourneyTest` | No |
| N6 | Excel | `.xlsx` con solo registros `CONFIRMED` y totales iguales a los del registro. | `ReportExcelApiTest`, `EndToEndJourneyTest` | No |
| F1 | Imagen ilegible | Termina en `ERROR` con diagnóstico seguro, o en `NEEDS_REVIEW` con campos vacíos y avisos; nunca `CONFIRMED`; la confirmación queda bloqueada hasta completar los datos. | Hueco probable: no hay prueba de una extracción con todos los valores en `null` | Sí (`ilegible.jpeg`) |
| F2 | JSON de IA inválido | `ERROR`, sin aplicar detalles y sin exponer la respuesta cruda. | `ProcessImageJobTest::test_structural_failure_finishes_in_error_without_applying_details`, `OllamaAIServiceTest::test_it_preserves_non_json_model_content_for_contract_validation` | No |
| F3 | Empresa desconocida | `company_id` queda `null` con aviso; la confirmación se bloquea hasta que `EDITOR` asigna una empresa. | `RecordExtractionServiceTest::test_it_leaves_company_unresolved_*` (solo acentos y nombre vacío). Hueco probable: un nombre que no existe en el catálogo | Sí (`prueba2.jpeg`) |
| F4 | Campo faltante | El campo queda `null` con aviso; la confirmación responde `409 RECORD_CONFIRMATION_BLOCKED`. | `test_a_missing_field_equals_a_null_field`, `ConfirmRecordTest::test_confirmation_rejects_provisional_image_record_with_missing_business_fields` | No |
| F5 | Comisión incorrecta | La comisión impresa distinta de la calculada produce `SOURCE_TOTAL_MISMATCH`; se guarda la calculada. | `ProcessImageJobTest::test_a_printed_commission_different_from_the_calculated_one_is_a_discrepancy` | No |
| F6 | Retorno incorrecto | El retorno impreso distinto del calculado produce `SOURCE_TOTAL_MISMATCH`; se guarda el calculado. | `RecordExtractionServiceTest` (`SOURCE_TOTAL_MISMATCH`). Por confirmar que cubre `return_amount` | No |
| F7 | Efectivo que no cuadra | La preparación o el Word se bloquean con el efectivo esperado y la diferencia, sin escrituras parciales. | `test_a_cash_mismatch_is_blocked_with_expected_cash_and_difference`, `test_cash_mismatch_is_rejected_without_partial_writes` | No |
| F8 | `VIEWER` intenta modificar | `403` en las 12 rutas, sin cambios en base de datos ni disco. | `ViewerAuthorizationMatrixTest` | No |
| F9 | Registro eliminado sale de reportes | Tras eliminar un `CONFIRMED`, `GET /api/reports` y el Excel ya no lo incluyen. | `DeleteRecordTest::test_editor_deletes_confirmed_record_together_with_its_delivery`. Hueco probable: no consulta reportes ni Excel | No |
| F10 | Confirmado editado vuelve a revisión | `PUT` sobre un `CONFIRMED` lo deja `NEEDS_REVIEW` con `record_reopened` y sale de reportes. | `UpdateRecordTest::test_editing_a_confirmed_record_replaces_details_and_returns_it_to_review`, `EndToEndJourneyTest` (paso 9) | No |
| F11 | Entrega preparada con importe anterior | El Word se bloquea mostrando los dos importes. | `test_a_stale_delivery_is_blocked_with_both_amounts`, `test_a_delivery_prepared_with_an_older_amount_is_blocked` | No |
| F12 | Imagen faltante bloquea el Word | Sin imagen, o con el archivo ausente, el Word se bloquea sin exponer la ruta. | `test_a_record_without_an_image_is_blocked`, `test_a_missing_image_file_is_blocked_without_leaking_the_path` | No |

### Forma de `docs/release-checklist.md`

```markdown
# Lista de liberación

Última ejecución: AAAA-MM-DD · SPEC 39 · commit <sha>

## Requisitos
- [x] make test (N pruebas) · [ ] Pint · [ ] npm test · [ ] npm run lint · [ ] npx tsc --noEmit · [ ] npm run build

## Casos
| ID | Caso | Resultado esperado | Prueba automática | Checkpoint | Resultado |
| N1 | … | … | `Clase::método` | Sí / No | ✅ / ❌ + nota |

## Imágenes de prueba
## Cómo repetirla
```

Para liberar, todas las casillas de «Requisitos» deben estar marcadas y todas las filas de «Casos» deben estar en ✅.

## Implementation plan

1. **Inventario.** Leer cada prueba candidata de la tabla y confirmar que comprueba el resultado esperado del caso. Crear `docs/release-checklist.md` con las 18 filas: la prueba confirmada, o «hueco» si no hay ninguna o comprueba otra cosa. Enlazarlo desde `docs/README.md`.
2. **Huecos de backend.** Escribir una prueba por cada hueco en el archivo de su módulo. Los huecos probables son F1, F3 y F9 (y F6 si su prueba no cubre `return_amount`). Si una prueba nueva falla, es un hallazgo (paso 6). Actualizar la fila de la lista y `docs/backend/testing.md`.
3. **Imagen ilegible.** Generar `test-images/ilegible.jpeg` a partir de `nuevo-formato.png`: reducirla a 1/8 de su tamaño y volver a ampliarla, con desenfoque, hasta que los importes no se lean a simple vista. Anotar en la sección «Imágenes de prueba» de la lista el comando exacto que se usó.
4. **Checkpoint con el modelo real.** Respaldar la base de desarrollo con `pg_dump` en el scratchpad de la sesión. Comprobar que no existe una empresa cuyo nombre normalizado sea `EVENTOS`. Levantar `make up-ai`. Como `EDITOR`:
   1. Subir `nuevo-formato.png`, llegar a `NEEDS_REVIEW` y comparar con la imagen (N1).
   2. Subir `ilegible.jpeg` y anotar en qué estado termina, qué avisos muestra y que no se puede confirmar sin completar los datos (F1).
   3. Subir `prueba2.jpeg`: la empresa queda sin resolver y aparecen los dos movimientos (F3, N2). Crear la empresa `QA SPEC39 Eventos`, asignarla, corregir lo que haga falta y confirmar (N3).
   4. Anotar el tiempo de cada extracción.
   Al final, eliminar desde la UI los registros y la empresa QA.
5. **Requisitos.** Correr `make test`, Pint en los archivos modificados y los cuatro checks de frontend. Anotar el resultado y el número de pruebas en la lista.
6. **Hallazgos.** Corregir dentro de este SPEC cada falla de los pasos 2, 4 y 5, con una prueba que falle antes de la corrección. Si la corrección cambia una regla de negocio, preguntar al usuario cuál es la regla correcta antes de escribir código. Si cambia el contrato de la API, actualizar `docs/backend/api-contract.md`. Registrar cada hallazgo con su caso, su causa y su corrección en `docs/frontend/verification-log.md`. Después de cada corrección, repetir el caso afectado.
7. **Cierre.** Llenar la columna «Resultado» de la lista con la fecha y el commit. Registrar el checkpoint en `docs/frontend/verification-log.md`. Marcar la fila 8.17 de `docs/roadmap.md` con el SPEC 39 y estado `Complete`, solo si las 18 filas están en ✅ y los requisitos pasan.

## Acceptance criteria

- [x] `docs/release-checklist.md` existe, está enlazado desde `docs/README.md` y tiene las 18 filas N1–N6 y F1–F12.
- [x] Cada fila de la lista cita al menos una prueba automática, por clase y método, que existe en `backend/tests` y comprueba el resultado esperado del caso.
- [x] Ninguna fila de la lista dice «hueco».
- [x] Cada prueba nueva está en el archivo de prueba de su módulo y no existe un archivo `ReleaseFailureFlowsTest`.
- [x] `test-images/ilegible.jpeg` existe, está en el repositorio, y la lista anota el comando con el que se generó.
- [x] El checkpoint con `qwen2.5vl:3b` cubre N1, N2, N3, F1 y F3, y `docs/frontend/verification-log.md` registra el estado final, los avisos y el tiempo de cada extracción.
- [x] En el checkpoint, ningún registro llega a `CONFIRMED` sin la acción de un `EDITOR`.
- [x] Al subir `prueba2.jpeg` sin la empresa `EVENTOS` en el catálogo, el registro queda con la empresa sin resolver y la confirmación se bloquea hasta asignar una.
- [x] Después del checkpoint no quedan en la base de desarrollo ni la empresa `QA SPEC39 Eventos` ni los registros del checkpoint.
- [x] Cada hallazgo está corregido con una prueba que fallaba antes de la corrección y está registrado en `docs/frontend/verification-log.md`.
- [x] Si un hallazgo cambió una regla de negocio o la API, `docs/business-rules.md` o `docs/backend/api-contract.md` lo reflejan.
- [x] `make test` pasa, Pint pasa en los archivos modificados, y `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build` pasan.
- [x] Las 18 filas de la lista están en ✅ con fecha y commit.
- [x] La fila 8.17 de `docs/roadmap.md` cita el SPEC 39 y está `Complete`.

## Decisions

- **Sí: la lista vive en `docs/release-checklist.md`.** Elegido por el usuario. Se repite antes de cada despliegue; el SPEC solo la crea.
- **No: la lista solo dentro del SPEC.** Habría que copiarla en cada liberación.
- **No: la lista en `docs/backend/testing.md`.** Mezclaría la referencia de la suite con un procedimiento.
- **Sí: una prueba por hueco, en el archivo de su módulo.** Elegido por el usuario. Sigue la organización actual de `backend/tests` y no duplica pruebas.
- **No: un `ReleaseFailureFlowsTest` que reúna todos los casos.** Duplicaría pruebas de módulo que ya existen.
- **Sí: modelo real solo para N1, N2, N3, F1 y F3.** Elegido por el usuario. Son los casos que dependen de lo que lee el modelo. El JSON inválido no se puede forzar con el modelo real; lo cubre `Http::fake`.
- **No: los 18 casos en el navegador.** Repetiría lo que ya prueban las pruebas automáticas.
- **Sí: `test-images/ilegible.jpeg` derivada de `nuevo-formato.png` y guardada en el repositorio.** Elegido por el usuario. El caso se puede repetir con la misma imagen en cada liberación.
- **No: una foto que no es un documento.** Prueba otro fallo, no una imagen ilegible.
- **Sí: `prueba2.jpeg` sin la empresa `EVENTOS` cubre la empresa desconocida y los varios movimientos.** Elegido por el usuario. Un solo registro cubre dos casos.
- **Sí: corregir todos los hallazgos dentro de este SPEC, aunque cambien reglas de negocio o la API.** Elegido por el usuario. Una falla sin resolver bloquea la liberación. A diferencia del SPEC 38, nada se pasa al backlog.
- **Sí: preguntar al usuario la regla correcta antes de corregir un hallazgo que cambia una regla de negocio.** La regla la decide el negocio, no la implementación.
- **Sí: los checks completos son requisito para liberar.** Elegido por el usuario.
- **No: stack de producción ni respaldo y restauración en esta lista.** Son de la fase 8.18.
- **Sí: checkpoint sobre la base de desarrollo con respaldo, borrando después los datos QA.** Es el mismo procedimiento de los SPEC 37 y 38.

## Risks

| Risk | Mitigation |
| --- | --- |
| Un hallazgo que cambia reglas de negocio hace crecer mucho el SPEC. | Cada hallazgo tiene su propio commit y su prueba. La regla se confirma con el usuario antes de escribir código. |
| Con `ilegible.jpeg`, el modelo inventa valores en lugar de devolver `null`. | Es un hallazgo de F1. Lo importante es que nada llegue a `CONFIRMED` sin `EDITOR` y que la revisión muestre los avisos. Si el modelo inventa valores con alta confianza, se registra y se decide con el usuario. |
| `prueba2.jpeg` usa el formato anterior al v6 y el modelo lo lee mal. | La corrección manual es parte de N3. Se anota la diferencia entre lo leído y la imagen. |
| Ya existe una empresa `EVENTOS` en la base de desarrollo y F3 no se reproduce. | El paso 4 lo comprueba antes de subir la imagen. Si existe, se elimina antes o se cambia de nombre de forma temporal con respaldo. |
| Ollama tarda varios minutos sin GPU. | El tiempo de espera es de 300 s (`AI_OLLAMA_TIMEOUT`). Se anota el tiempo real de cada extracción. |
| La lista queda desactualizada cuando cambia una prueba. | Cita clase y método. El criterio de aceptación exige que cada prueba citada exista. |

## What is **not** in this spec

- Despliegue en la LAN, stack de producción y Ollama en otra PC (8.18).
- Respaldo y restauración como procedimiento de operación (8.18).
- Suite `@playwright/test` en el repositorio.
- Un archivo que reúna todos los casos de fallo.
- Casos de fallo que no dependen del modelo, repetidos en el navegador.
- Integración con WhatsApp.
