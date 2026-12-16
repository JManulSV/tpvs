# SPEC 38 — Integración de punta a punta

> **Status:** Implemented
> **Depends on:** SPEC 08, SPEC 09, SPEC 11, SPEC 12, SPEC 13, SPEC 27, SPEC 28, SPEC 31, SPEC 37
> **Date:** 2026-12-16
> **Objective:** Comprobar con una prueba automática y un checkpoint real que el recorrido imagen → IA → revisión → confirmación → entrega → Word → reportes → Excel funciona completo y que `VIEWER` no puede modificar nada.

## Why this spec exists

Es la fase 8.16 del roadmap. Cada módulo tiene sus pruebas (`ConfirmRecordTest`, `PrepareDeliveryTest`, `DeliveryDocumentApiTest`, `ReportExcelApiTest`…), pero ninguna prueba encadena el flujo entero. Tampoco hay una prueba que garantice que toda ruta nueva que modifica datos quede cerrada para `VIEWER`.

Este SPEC no agrega funcionalidad de negocio. Agrega dos pruebas de backend, hace un checkpoint del flujo real con Ollama, corrige los hallazgos pequeños y cierra un pendiente visible del backlog: las etiquetas del historial para el reparto de la entrega.

## Scope

**In:**

- `backend/tests/Feature/EndToEndJourneyTest.php`: el recorrido completo por HTTP, con Ollama simulado mediante `Http::fake` y la cola en `sync`.
- `backend/tests/Feature/ViewerAuthorizationMatrixTest.php`: cada ruta que modifica datos responde `403` a `VIEWER` y no cambia la base de datos.
- Una prueba de cobertura de la matriz: falla si existe una ruta `api` que modifica datos y no está en la matriz.
- Etiquetas del historial: `requested_cash_amount` como «Efectivo solicitado» con formato de importe y `cash_commission_percentage` como «Comisión por efectivo» con `%`, en `frontend/src/features/records/utils/history.ts`.
- Checkpoint de navegador con `make up-ai`, el modelo real y `test-images/nuevo-formato.png`, como `EDITOR` y como `VIEWER`, sobre la base de desarrollo con respaldo previo.
- Corrección dentro de este SPEC de los hallazgos que no cambian reglas de negocio ni el contrato de la API.
- Registro de los hallazgos grandes en `docs/BACKLOG.md`.
- Documentación: `docs/backend/testing.md`, `docs/frontend/features/records.md`, `docs/roadmap.md` y `docs/frontend/verification-log.md`.

**Out of scope (for future specs):**

- Casos de fallo y la lista de pruebas de liberación: imagen ilegible, JSON inválido, empresa desconocida, efectivo que no cuadra, etc. (fase 8.17).
- Integración directa con WhatsApp. Sigue siendo una fuente manual.
- Una suite `@playwright/test` en el repositorio.
- Despliegue en la LAN y Ollama en otra PC (fase 8.18).
- Comprobar que `EDITOR` obtiene `2xx` en cada ruta. Ya lo cubren las pruebas de cada módulo.
- Hallazgos que cambien reglas de negocio o el contrato de la API.

## Data model

Este SPEC no introduce tablas, migraciones ni cambios de API. Reusa el modelo de los SPEC 08 a 37.

Matriz de rutas que modifican datos (todas bajo `auth:sanctum`). `POST /api/login` y `POST /api/logout` quedan fuera porque no son mutaciones de negocio.

| Método | Ruta |
| --- | --- |
| `POST` | `/api/companies` |
| `PUT` | `/api/companies/{company}` |
| `DELETE` | `/api/companies/{company}` |
| `POST` | `/api/records` |
| `POST` | `/api/records/from-image` |
| `POST` | `/api/records/{record}/ai-processing/retry` |
| `PUT` | `/api/records/{record}` |
| `POST` | `/api/records/{record}/confirm` |
| `DELETE` | `/api/records/{record}` |
| `POST` | `/api/records/{record}/image` |
| `PUT` | `/api/records/{record}/delivery` |
| `POST` | `/api/deliveries/{delivery}/document` |

«No cambia la base de datos» significa que, antes y después de la petición, son iguales:

- el número de filas de `companies`, `records`, `record_details`, `images`, `ai_processings`, `deliveries`, `delivery_cash_denominations`, `history_events` y `history_changes`;
- los atributos de la fila objetivo (empresa, registro o entrega), incluido `updated_at`;
- los archivos del disco `record_images`.

Etiquetas nuevas del historial:

| `field_name` | Etiqueta | Valor mostrado |
| --- | --- | --- |
| `requested_cash_amount` | «Efectivo solicitado» | `formatMoney(value)` |
| `cash_commission_percentage` | «Comisión por efectivo» | `${value}%` |

## Implementation plan

1. **Matriz de autorización.** Crear `ViewerAuthorizationMatrixTest` con un `#[DataProvider]` que tenga una fila por ruta de la tabla. Cada fila prepara sus datos con los concerns de `tests/Support/Concerns` (`CreatesUsers`, `CreatesConfirmedRecords`, `CreatesDeliveries`, `UploadsImages`), envía un cuerpo válido como `VIEWER`, espera `403` y compara la instantánea de la base de datos y del disco. Añadir la prueba `test_every_mutating_api_route_is_in_the_matrix`: recorre `Route::getRoutes()`, toma las rutas `api/*` con `POST`, `PUT`, `PATCH` o `DELETE`, excluye `login` y `logout`, y exige que el conjunto coincida con el del proveedor.
2. **Recorrido completo.** Crear `EndToEndJourneyTest` con `Storage::fake('record_images')` y `Http::fake` sobre `config('ai.ollama.url')`. La respuesta simulada es un JSON del formato v6 con los datos de `test-images/nuevo-formato.png` (ingreso 236741.30, comisión 6.5%). Como `EDITOR`, la prueba hace en orden:
   1. `POST /api/companies` crea la empresa.
   2. `POST /api/records/from-image` sube una imagen; la cola `sync` ejecuta `ProcessImageJob`; `GET /api/records/{id}` devuelve `NEEDS_REVIEW` con los movimientos extraídos y un `ai_processings` exitoso.
   3. `GET /api/reports` del mes no incluye el registro.
   4. `PUT /api/records/{id}` corrige el ingreso de un movimiento; el historial tiene `record_reviewed`, porque el registro todavía no se ha confirmado nunca (`UpdateRecord`).
   5. `POST /api/records/{id}/confirm` deja el registro `CONFIRMED`.
   6. `PUT /api/records/{id}/delivery` prepara la entrega con efectivo solicitado y denominaciones que cuadran.
   7. `POST /api/deliveries/{id}/document` devuelve un `.docx`; abierto con `ZipArchive`, `word/document.xml` contiene el nombre de quien entrega y los importes en efectivo y por transferencia que devolvió la API. El recibo no imprime la empresa (SPEC 32 y 34).
   8. `GET /api/reports` incluye el registro con los mismos totales que `GET /api/records/{id}`; `GET /api/documents/excel` devuelve un `.xlsx` con la empresa y esos importes.
   9. `PUT /api/records/{id}` sobre el confirmado lo reabre a `NEEDS_REVIEW` con `record_reopened`; `GET /api/reports` y el Excel ya no lo incluyen.
   10. `GET /api/records/{id}/history` devuelve los eventos en el orden del recorrido.
3. **Etiquetas del historial.** En `history.ts`, añadir las dos claves a `deliveryFieldLabels` y los dos formatos a `historyValue`. Añadir casos a `frontend/tests/record-detail-utils.test.ts`, donde ya se prueban `historyFieldLabel` y `historyValue`.
4. **Checkpoint de navegador.** Respaldar la base de desarrollo con `pg_dump` en el scratchpad de la sesión. Levantar `make up-ai` con `qwen2.5vl:3b`. Como `EDITOR`: crear la empresa `QA SPEC38 Integración`, subir `test-images/nuevo-formato.png`, esperar `NEEDS_REVIEW`, comparar lo extraído con la imagen, corregir si hace falta, confirmar, preparar la entrega, generar y abrir el Word, ver el registro en Reportes, descargar y abrir el Excel, editar el confirmado y comprobar que sale de Reportes, y ver en el historial las etiquetas nuevas. Como `VIEWER`: ver el registro, la imagen y el historial sin ninguna acción de modificación. Al final, eliminar el registro y la empresa QA desde la UI.
5. **Hallazgos.** Corregir en este SPEC los hallazgos que no cambian reglas de negocio ni el contrato de la API, cada uno con su prueba. Anotar los demás en `docs/BACKLOG.md` con la fecha y la nota «visto en el checkpoint del SPEC 38». Si un hallazgo anotado bloquea el recorrido, la fase 8.16 queda `Pending`.
6. **Documentación.** Describir las dos pruebas nuevas en `docs/backend/testing.md`. Añadir las etiquetas nuevas en `docs/frontend/features/records.md`. Registrar el checkpoint en `docs/frontend/verification-log.md`. Marcar la fila 8.16 de `docs/roadmap.md` con el SPEC 38 y su estado.

## Acceptance criteria

- [x] `EndToEndJourneyTest` pasa y cubre los diez pasos del plan, del alta de la empresa al historial final.
- [x] En `EndToEndJourneyTest`, la única llamada HTTP saliente es la de Ollama, y la simula `Http::fake`.
- [x] Antes de confirmar y después de reabrir, el registro no aparece en `GET /api/reports` ni en el Excel.
- [x] El Word generado contiene el nombre de quien entrega y los importes en efectivo y por transferencia que devolvió la API.
- [x] Los totales del registro en `GET /api/reports` y en el Excel son iguales a los de `GET /api/records/{id}`.
- [x] `ViewerAuthorizationMatrixTest` tiene una fila por cada una de las 12 rutas de la tabla, y cada una responde `403` sin cambiar filas, atributos ni archivos.
- [x] Una ruta `api` que modifica datos y no está en la matriz hace fallar `test_every_mutating_api_route_is_in_the_matrix`.
- [x] En «Historial de cambios», `requested_cash_amount` se muestra como «Efectivo solicitado» con formato de importe y `cash_commission_percentage` como «Comisión por efectivo» con `%`.
- [x] El checkpoint con el modelo real y `nuevo-formato.png` llega de la subida al Excel como `EDITOR`, y está documentado en `docs/frontend/verification-log.md`.
- [x] Como `VIEWER`, el checkpoint no muestra ninguna acción de modificación en el detalle, la entrega, empresas ni captura.
- [x] Después del checkpoint no quedan en la base de desarrollo ni la empresa `QA SPEC38 Integración` ni su registro.
- [x] Cada hallazgo del checkpoint está corregido con su prueba o anotado en `docs/BACKLOG.md`.
- [x] `make test` pasa, Pint pasa en los archivos modificados, y `npm test`, `npm run lint`, `npx tsc --noEmit` y `npm run build` pasan.
- [x] La fila 8.16 de `docs/roadmap.md` cita el SPEC 38 y su estado refleja los hallazgos que siguen abiertos.

## Decisions

- **Sí: simular Ollama con `Http::fake`.** Elegido por el usuario. Prueba el `OllamaAIService` real, la normalización y la validación; solo se finge la red.
- **No: inyectar un `AIService` falso.** No probaría el parseo de la respuesta de Ollama.
- **Sí: la matriz comprueba `403` y que la base de datos no cambie.** Elegido por el usuario. Un `403` devuelto después de escribir sería un fallo que el código de estado no muestra.
- **No: comprobar `2xx` de `EDITOR` en la matriz.** Duplicaría las pruebas de cada módulo.
- **Sí: una prueba que compare la matriz con las rutas registradas.** Una ruta nueva no puede quedar sin prueba de autorización.
- **No: `login` y `logout` en la matriz.** No modifican datos de negocio y `VIEWER` debe poder usarlas.
- **Sí: checkpoint sobre la base de desarrollo con respaldo, con `nuevo-formato.png`, borrando después los datos QA.** Elegido por el usuario. Es el mismo procedimiento del SPEC 37 y la imagen ya sirve de referencia en las pruebas.
- **Sí: corregir aquí lo pequeño y anotar lo grande en el backlog.** Elegido por el usuario. «Pequeño» significa que no cambia reglas de negocio ni el contrato de la API.
- **Sí: incluir las etiquetas del historial.** Se ven durante el recorrido y es mejor cerrarlas antes de la 8.17.
- **No: suite `@playwright/test` en el repositorio.** Elegido por el usuario. Pediría datos semilla, una IA simulada en el frontend y mantenimiento en CI. El checkpoint sigue siendo manual, como en los SPEC anteriores.
- **No: casos de fallo.** Son la fase 8.17.

## Risks

| Risk | Mitigation |
| --- | --- |
| El modelo real lee mal la imagen y el checkpoint no llega a confirmar. | La corrección manual es parte del flujo. Se anota la diferencia entre lo leído y la imagen; no es un fallo de integración. |
| Ollama tarda varios minutos sin GPU. | El tiempo de espera es de 300 s (`AI_OLLAMA_TIMEOUT`). Se anota el tiempo real en el log de verificación. |
| El checkpoint deja datos QA en la base de desarrollo. | Respaldo previo con `pg_dump` y eliminación desde la UI al final. |
| La instantánea de la matriz no detecta un cambio en una tabla no listada. | La lista cubre todas las tablas que escriben las 12 rutas. Si una ruta nueva escribe en otra tabla, se añade a la lista. |
| Un hallazgo grande deja abierta la 8.16. | Es el comportamiento buscado: el roadmap refleja el estado real. |
| Las peticiones de `VIEWER` desde el navegador las bloquea el modo automático, como en el SPEC 37. | El `403` lo prueba la matriz. El checkpoint solo comprueba que la UI no ofrece las acciones. |

## What is **not** in this spec

- Casos de fallo y pruebas de liberación (8.17).
- Integración con WhatsApp.
- Suite `@playwright/test` en el repositorio.
- Despliegue en la LAN (8.18).
- `2xx` de `EDITOR` en la matriz.
- Hallazgos que cambien reglas de negocio o el contrato de la API.
