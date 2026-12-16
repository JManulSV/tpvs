# Lista de liberación

Última ejecución: pendiente · SPEC 39 · commit pendiente

Las rutas de las pruebas son relativas a `backend/tests/`. Cada caso se verifica con la prueba indicada; la columna «Resultado» se rellena al cerrar el SPEC.

## Requisitos

- [ ] `make test` (número de pruebas pendiente)
- [ ] Pint sobre los archivos modificados
- [ ] `npm test` (en `frontend/`)
- [ ] `npm run lint` (en `frontend/`)
- [ ] `npx tsc --noEmit` (en `frontend/`)
- [ ] `npm run build` (en `frontend/`)

## Casos

| ID | Caso | Resultado esperado | Prueba automática | Checkpoint | Resultado |
| --- | --- | --- | --- | --- | --- |
| N1 | Imagen legible | `NEEDS_REVIEW` con empresa, periodo, porcentaje y movimientos; la IA nunca confirma. | `Feature/ProcessImageJobTest.php` → `test_usable_extraction_is_persisted_for_human_review_without_confirmation` | Sí (`nuevo-formato.png`) | ⏳ pendiente |
| N2 | Varios movimientos | Un `record_details` por movimiento, en orden; comisión y retorno calculados una vez sobre el ingreso total. | `Feature/RecordExtractionServiceTest.php` → `test_it_resolves_company_exactly_and_persists_ordered_financial_proposals`; `Feature/DashboardApiTest.php` → `test_a_record_with_three_movements_counts_its_return_once` | Sí (`prueba2.jpeg`) | ⏳ pendiente |
| N3 | Revisión y confirmación | `EDITOR` corrige y confirma; queda `CONFIRMED` con historial. | `Feature/Records/ConfirmRecordTest.php` → `test_editor_can_confirm_image_record_with_unresolved_ai_issues`; `Feature/Records/UpdateRecordTest.php` → `test_editor_can_replace_image_needs_review_record_preserving_image_and_ai_evidence` | Sí | ⏳ pendiente |
| N4 | Entrega válida | La preparación se guarda con transferencia, efectivo y denominaciones que cuadran. | `Feature/Deliveries/PrepareDeliveryTest.php` → `test_editor_can_create_a_delivery_with_canonical_history`; `test_mixed_split_persists_the_extra_commission_and_cash_to_deliver` | No | ⏳ pendiente |
| N5 | Word | `.docx` válido con imagen, importes y nombres. | `Feature/DeliveryDocumentApiTest.php` → `test_an_editor_downloads_a_valid_word_document_with_private_headers`; `test_jpeg_png_and_webp_images_all_generate_a_document_with_one_embedded_picture`; `Feature/EndToEndJourneyTest.php` → `test_an_image_travels_from_upload_to_word_reports_and_excel` | No | ⏳ pendiente |
| N6 | Excel | `.xlsx` con solo registros `CONFIRMED` y totales iguales a los del registro. | `Feature/ReportExcelApiTest.php` → `test_the_detailed_export_matches_the_report_totals_and_only_includes_confirmed_records`; `Feature/EndToEndJourneyTest.php` → `test_an_image_travels_from_upload_to_word_reports_and_excel` | No | ⏳ pendiente |
| F1 | Imagen ilegible | Termina en `ERROR` con diagnóstico seguro, o en `NEEDS_REVIEW` con campos vacíos y avisos; nunca `CONFIRMED`; la confirmación queda bloqueada hasta completar los datos. | **Hueco.** No hay prueba de una extracción con todos los valores en `null`. Paso 2. | Sí (`ilegible.jpeg`) | ⏳ pendiente |
| F2 | JSON de IA inválido | `ERROR`, sin aplicar detalles y sin exponer la respuesta cruda. | `Feature/ProcessImageJobTest.php` → `test_structural_failure_finishes_in_error_without_applying_details`; `Feature/OllamaAIServiceTest.php` → `test_it_preserves_non_json_model_content_for_contract_validation`. **Parcial:** ninguna prueba comprueba que la API no devuelva `raw_response`. Paso 2. | No | ⏳ pendiente |
| F3 | Empresa desconocida | `company_id` queda `null` con aviso; la confirmación se bloquea hasta que `EDITOR` asigna una empresa. | `Feature/RecordExtractionServiceTest.php` → `test_it_leaves_company_unresolved_for_accent_or_punctuation_mismatches`. **Hueco:** no hay prueba con un nombre que no existe en el catálogo. Paso 2. | Sí (`prueba2.jpeg`) | ⏳ pendiente |
| F4 | Campo faltante | El campo queda `null` con aviso; la confirmación responde `409 RECORD_CONFIRMATION_BLOCKED`. | `Feature/ProcessImageJobTest.php` → `test_an_extraction_without_percentage_leaves_the_totals_null_without_using_the_printed_commission`; `Feature/Records/ConfirmRecordTest.php` → `test_confirmation_rejects_provisional_image_record_with_missing_business_fields` | No | ⏳ pendiente |
| F5 | Comisión incorrecta | La comisión impresa distinta de la calculada produce `SOURCE_TOTAL_MISMATCH`; se guarda la calculada. | `Feature/ProcessImageJobTest.php` → `test_a_printed_commission_different_from_the_calculated_one_is_a_discrepancy` | No | ⏳ pendiente |
| F6 | Retorno incorrecto | El retorno impreso distinto del calculado produce `SOURCE_TOTAL_MISMATCH`; se guarda el calculado. | `Feature/RecordExtractionServiceTest.php` → `test_it_resolves_company_exactly_and_persists_ordered_financial_proposals` (comprueba `return_amount` guardado y `SOURCE_TOTAL_MISMATCH` sobre `source_totals.return_amount`) | No | ⏳ pendiente |
| F7 | Efectivo que no cuadra | La preparación o el Word se bloquean con el efectivo esperado y la diferencia, sin escrituras parciales. | `Feature/Deliveries/PrepareDeliveryTest.php` → `test_cash_mismatch_is_rejected_without_partial_writes`; `Feature/DeliveryDocumentEligibilityTest.php` → `test_a_cash_mismatch_is_blocked_with_expected_cash_and_difference` | No | ⏳ pendiente |
| F8 | `VIEWER` intenta modificar | `403` en las 12 rutas, sin cambios en base de datos ni disco. | `Feature/ViewerAuthorizationMatrixTest.php` → `test_a_viewer_gets_403_and_nothing_changes`; `test_every_mutating_api_route_is_in_the_matrix` | No | ⏳ pendiente |
| F9 | Registro eliminado sale de reportes | Tras eliminar un `CONFIRMED`, `GET /api/reports` y el Excel ya no lo incluyen. | `Feature/Records/DeleteRecordTest.php` → `test_editor_deletes_confirmed_record_together_with_its_delivery` (no consulta reportes). **Hueco:** no comprueba `GET /api/reports` ni el Excel. Paso 2. | No | ⏳ pendiente |
| F10 | Confirmado editado vuelve a revisión | `PUT` sobre un `CONFIRMED` lo deja `NEEDS_REVIEW` con `record_reopened` y sale de reportes. | `Feature/Records/UpdateRecordTest.php` → `test_editor_can_reopen_confirmed_record_and_logs_status_and_field_changes`; `Unit/Records/UpdateRecordTest.php` → `test_editing_a_confirmed_record_replaces_details_and_returns_it_to_review`. Salir de reportes se verifica en `EndToEndJourneyTest` (paso 9). | No | ⏳ pendiente |
| F11 | Entrega preparada con importe anterior | El Word se bloquea mostrando los dos importes. | `Feature/DeliveryDocumentEligibilityTest.php` → `test_a_stale_delivery_is_blocked_with_both_amounts`; `Feature/DeliveryDocumentApiTest.php` → `test_a_delivery_prepared_with_an_older_amount_is_blocked` | No | ⏳ pendiente |
| F12 | Imagen faltante bloquea el Word | Sin imagen, o con el archivo ausente, el Word se bloquea sin exponer la ruta. | `Feature/DeliveryDocumentEligibilityTest.php` → `test_a_missing_image_file_is_blocked_without_leaking_the_path`; `Feature/DeliveryDocumentApiTest.php` → `test_a_record_without_an_image_is_blocked` | No | ⏳ pendiente |

## Huecos pendientes (paso 2)

| Caso | Hueco | Prueba a escribir |
| --- | --- | --- |
| F1 | Extracción con todos los valores en `null` | Pendiente de paso 2 |
| F2 | La API no expone `raw_response` | Pendiente de paso 2 (a confirmar con el usuario) |
| F3 | Nombre de empresa que no existe en el catálogo | Pendiente de paso 2 |
| F9 | Registro eliminado fuera de `GET /api/reports` y del Excel | Pendiente de paso 2 |

## Imágenes de prueba

Pendiente de paso 3 (`test-images/ilegible.jpeg`, con el comando exacto de generación).

## Cómo repetirla

1. Ejecutar los requisitos de la sección «Requisitos».
2. Ejecutar las pruebas de cada caso con el comando de la sección «Requisitos» (`make test`); las pruebas citadas deben estar en verde.
3. Para N1, N2, N3, F1 y F3, levantar `make up-ai` sobre una base con respaldo previo y seguir el checkpoint del SPEC 39 (paso 4).
4. Anotar la fecha y el commit en la cabecera y la columna «Resultado».
