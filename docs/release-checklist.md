# Lista de liberación

Última ejecución: 2026-12-16 · SPEC 39 · commit pendiente

Las rutas de las pruebas son relativas a `backend/tests/`. Cada caso se verifica con la prueba indicada; la columna «Resultado» se rellena al cerrar el SPEC.

## Requisitos

Ejecución del paso 5 (2026-12-16, commit pendiente):

- [x] `make test`: 602 pruebas, 3 246 aserciones, en verde (contra `tpvs_test`)
- [x] Pint sobre los 7 archivos PHP modificados: PASS
- [x] `npm test` (en `frontend/`): 25 archivos, 375 pruebas, en verde
- [x] `npm run lint` (en `frontend/`): sin errores
- [x] `npx tsc --noEmit` (en `frontend/`): sin errores
- [x] `npm run build` (en `frontend/`): compilación correcta

## Casos

| ID | Caso | Resultado esperado | Prueba automática | Checkpoint | Resultado |
| --- | --- | --- | --- | --- | --- |
| N1 | Imagen legible | `NEEDS_REVIEW` con periodo, porcentaje y movimientos; con empresa si existe en el catálogo (si no, queda sin resolver y no se confirma); la IA nunca confirma. | `Feature/ProcessImageJobTest.php` → `test_usable_extraction_is_persisted_for_human_review_without_confirmation` | Sí (`nuevo-formato.png`) | ✅ 2026-12-16 · commit pendiente |
| N2 | Varios movimientos | Un `record_details` por movimiento, en orden; comisión y retorno calculados una vez sobre el ingreso total. | `Feature/RecordExtractionServiceTest.php` → `test_it_resolves_company_exactly_and_persists_ordered_financial_proposals`; `Feature/DashboardApiTest.php` → `test_a_record_with_three_movements_counts_its_return_once` | Sí (`prueba2.jpeg`) | ✅ 2026-12-16 · commit pendiente |
| N3 | Revisión y confirmación | `EDITOR` corrige y confirma; queda `CONFIRMED` con historial. | `Feature/Records/ConfirmRecordTest.php` → `test_editor_can_confirm_image_record_with_unresolved_ai_issues`; `Feature/Records/UpdateRecordTest.php` → `test_editor_can_replace_image_needs_review_record_preserving_image_and_ai_evidence` | Sí | ✅ 2026-12-16 · commit pendiente |
| N4 | Entrega válida | La preparación se guarda con transferencia, efectivo y denominaciones que cuadran. | `Feature/Deliveries/PrepareDeliveryTest.php` → `test_editor_can_create_a_delivery_with_canonical_history`; `test_mixed_split_persists_the_extra_commission_and_cash_to_deliver` | No | ✅ 2026-12-16 · commit pendiente |
| N5 | Word | `.docx` válido con imagen, importes y nombres. | `Feature/DeliveryDocumentApiTest.php` → `test_an_editor_downloads_a_valid_word_document_with_private_headers`; `test_jpeg_png_and_webp_images_all_generate_a_document_with_one_embedded_picture`; `Feature/EndToEndJourneyTest.php` → `test_an_image_travels_from_upload_to_word_reports_and_excel` | No | ✅ 2026-12-16 · commit pendiente |
| N6 | Excel | `.xlsx` con solo registros `CONFIRMED` y totales iguales a los del registro. | `Feature/ReportExcelApiTest.php` → `test_the_detailed_export_matches_the_report_totals_and_only_includes_confirmed_records`; `Feature/EndToEndJourneyTest.php` → `test_an_image_travels_from_upload_to_word_reports_and_excel` | No | ✅ 2026-12-16 · commit pendiente |
| F1 | Imagen ilegible | Termina en `ERROR` con diagnóstico seguro, o en `NEEDS_REVIEW` con campos vacíos y avisos; nunca `CONFIRMED`; la confirmación queda bloqueada hasta completar los datos. | `Feature/ProcessImageJobTest.php` → `test_an_unreadable_extraction_with_null_values_stays_in_review_and_cannot_be_confirmed`; `test_an_unreadable_extraction_without_movements_ends_in_error_with_a_safe_code` | Sí (`ilegible.jpeg`) | ✅ 2026-12-16 · commit pendiente |
| F2 | JSON de IA inválido | `ERROR`, sin aplicar detalles y sin exponer la respuesta cruda. | `Feature/ProcessImageJobTest.php` → `test_structural_failure_finishes_in_error_without_applying_details`; `Feature/OllamaAIServiceTest.php` → `test_it_preserves_non_json_model_content_for_contract_validation`. `Feature/Records/ShowRecordTest.php` → `test_a_failed_extraction_does_not_expose_the_raw_model_response` | No | ✅ 2026-12-16 · commit pendiente |
| F3 | Empresa desconocida | `company_id` queda `null` con aviso; la confirmación se bloquea hasta que `EDITOR` asigna una empresa. | `Feature/RecordExtractionServiceTest.php` → `test_it_leaves_company_unresolved_when_the_extracted_name_is_not_in_the_catalog`; `Feature/Records/ConfirmRecordTest.php` → `test_image_record_without_a_company_cannot_be_confirmed_until_one_is_assigned` | Sí (`prueba2.jpeg`) | ✅ 2026-12-16 · commit pendiente |
| F4 | Campo faltante | El campo queda `null` con aviso; la confirmación responde `409 RECORD_CONFIRMATION_BLOCKED`. | `Feature/ProcessImageJobTest.php` → `test_an_extraction_without_percentage_leaves_the_totals_null_without_using_the_printed_commission`; `Feature/Records/ConfirmRecordTest.php` → `test_confirmation_rejects_provisional_image_record_with_missing_business_fields` | No | ✅ 2026-12-16 · commit pendiente |
| F5 | Comisión incorrecta | La comisión impresa distinta de la calculada produce `SOURCE_TOTAL_MISMATCH`; se guarda la calculada. | `Feature/ProcessImageJobTest.php` → `test_a_printed_commission_different_from_the_calculated_one_is_a_discrepancy` | No | ✅ 2026-12-16 · commit pendiente |
| F6 | Retorno incorrecto | El retorno impreso distinto del calculado produce `SOURCE_TOTAL_MISMATCH`; se guarda el calculado. | `Feature/RecordExtractionServiceTest.php` → `test_it_resolves_company_exactly_and_persists_ordered_financial_proposals` (comprueba `return_amount` guardado y `SOURCE_TOTAL_MISMATCH` sobre `source_totals.return_amount`) | No | ✅ 2026-12-16 · commit pendiente |
| F7 | Efectivo que no cuadra | La preparación o el Word se bloquean con el efectivo esperado y la diferencia, sin escrituras parciales. | `Feature/Deliveries/PrepareDeliveryTest.php` → `test_cash_mismatch_is_rejected_without_partial_writes`; `Feature/DeliveryDocumentEligibilityTest.php` → `test_a_cash_mismatch_is_blocked_with_expected_cash_and_difference` | No | ✅ 2026-12-16 · commit pendiente |
| F8 | `VIEWER` intenta modificar | `403` en las 12 rutas, sin cambios en base de datos ni disco. | `Feature/ViewerAuthorizationMatrixTest.php` → `test_a_viewer_gets_403_and_nothing_changes`; `test_every_mutating_api_route_is_in_the_matrix` | No | ✅ 2026-12-16 · commit pendiente |
| F9 | Registro eliminado sale de reportes | Tras eliminar un `CONFIRMED`, `GET /api/reports` y el Excel ya no lo incluyen. | `Feature/Records/DeleteRecordTest.php` → `test_a_deleted_confirmed_record_leaves_the_report_and_the_excel_export` | No | ✅ 2026-12-16 · commit pendiente |
| F10 | Confirmado editado vuelve a revisión | `PUT` sobre un `CONFIRMED` lo deja `NEEDS_REVIEW` con `record_reopened` y sale de reportes. | `Feature/Records/UpdateRecordTest.php` → `test_editor_can_reopen_confirmed_record_and_logs_status_and_field_changes`; `Unit/Records/UpdateRecordTest.php` → `test_editing_a_confirmed_record_replaces_details_and_returns_it_to_review`. Salir de reportes se verifica en `EndToEndJourneyTest` (paso 9). | No | ✅ 2026-12-16 · commit pendiente |
| F11 | Entrega preparada con importe anterior | El Word se bloquea mostrando los dos importes. | `Feature/DeliveryDocumentEligibilityTest.php` → `test_a_stale_delivery_is_blocked_with_both_amounts`; `Feature/DeliveryDocumentApiTest.php` → `test_a_delivery_prepared_with_an_older_amount_is_blocked` | No | ✅ 2026-12-16 · commit pendiente |
| F12 | Imagen faltante bloquea el Word | Sin imagen, o con el archivo ausente, el Word se bloquea sin exponer la ruta. | `Feature/DeliveryDocumentEligibilityTest.php` → `test_a_missing_image_file_is_blocked_without_leaking_the_path`; `Feature/DeliveryDocumentApiTest.php` → `test_a_record_without_an_image_is_blocked` | No | ✅ 2026-12-16 · commit pendiente |

## Imágenes de prueba

`test-images/ilegible.jpeg` se genera a partir de `test-images/nuevo-formato.png`: se reduce a 1/8 de su tamaño (64×27), se vuelve a ampliar a 516×216 y se aplica un desenfoque gaussiano de 2 pasadas. El resultado se guarda en JPEG con calidad 70. Se ejecuta con el contenedor de backend (GD), desde la raíz del repositorio:

```bash
docker compose exec -T tpvs-backend php -r '$in=imagecreatefromstring(stream_get_contents(STDIN)); $w=imagesx($in); $h=imagesy($in); $f=(int)$argv[1]; $b=(int)$argv[2]; $flat=imagecreatetruecolor($w,$h); imagefill($flat,0,0,imagecolorallocate($flat,255,255,255)); imagealphablending($flat,true); imagecopy($flat,$in,0,0,0,0,$w,$h); $sw=intdiv($w,$f); $sh=intdiv($h,$f); $small=imagecreatetruecolor($sw,$sh); imagecopyresampled($small,$flat,0,0,0,0,$sw,$sh,$w,$h); $big=imagecreatetruecolor($w,$h); imagecopyresampled($big,$small,0,0,0,0,$w,$h,$sw,$sh); for($i=0;$i<$b;$i++){ imagefilter($big,IMG_FILTER_GAUSSIAN_BLUR); } imagejpeg($big,null,70);' 8 2 < test-images/nuevo-formato.png > test-images/ilegible.jpeg
```

`.gitignore` excluye `test-images/` salvo `test-images/ilegible.jpeg` (`!/test-images/ilegible.jpeg`), para que esta imagen sí se pueda versionar. El resto de `test-images/` sigue ignorado.

SHA-256 de referencia: `0b6e07230890b9b2a3e0633db9fcfeeb225001fbe45a370c94696fde428b65e2`. Se probó con 8 y 2 pasadas: los importes y los nombres no se leen a simple vista, así que no hizo falta otra pasada.

## Cómo repetirla

1. Ejecutar los requisitos de la sección «Requisitos».
2. Ejecutar las pruebas de cada caso con el comando de la sección «Requisitos» (`make test`); las pruebas citadas deben estar en verde.
3. Para N1, N2, N3, F1 y F3, levantar `make up-ai` sobre una base con respaldo previo y seguir el checkpoint del SPEC 39 (paso 4).
4. Anotar la fecha y el commit en la cabecera y la columna «Resultado».

## Publicar una versión

Versionado [SemVer](https://semver.org/lang/es/); el criterio está en [`CHANGELOG.md`](../CHANGELOG.md). En la PC de desarrollo, con `main` al día y las comprobaciones de `CLAUDE.md` en verde:

1. Elegir el número (`X.Y.Z`) y escribirlo en `VERSION` y en `frontend/package.json` (`cd frontend && npm version X.Y.Z --no-git-tag-version`, que también actualiza `package-lock.json`).
2. En `CHANGELOG.md`, pasar lo de «Unreleased» a una sección `[X.Y.Z] — AAAA-MM-DD` y actualizar los enlaces del final.
3. Hacer commit en `main`: `chore: release vX.Y.Z`.
4. Crear el tag anotado y subirlo:

   ```bash
   git tag -a vX.Y.Z -m "TPVS vX.Y.Z"
   git push origin main vX.Y.Z
   ```

5. Desplegar en producción ese tag: [`deployment.md`, paso 9](deployment.md#9-actualizar-la-aplicación).

Un tag publicado no se mueve ni se borra. Si una versión sale mal, se corrige en una versión nueva (`X.Y.Z+1`).
