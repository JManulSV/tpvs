# Backlog

Pendientes que todavía no tienen SPEC. Cuando un pendiente se convierte en SPEC, muévelo a «Convertido a SPEC» con su número.

**Formato:** `- [ ] **Título** — una frase de contexto. Prioridad: alta | media | baja. (AAAA-MM-DD)`
Los detalles van en el SPEC, no aquí.

## Por hacer

- [ ] **Pantalla de empresa detallada** _(ejemplo de formato, no se va a implementar)_ — ver los registros, entregas y totales de una empresa desde `/companies/[id]`. Prioridad: baja. (2026-11-19)

- [ ] **Nombres estándar de servicios Docker** — renombrar `tpvs-backend`, `tpvs-postgres`, etc. a `backend`, `postgres`… para que los contenedores sean `tpvs-backend-1` y no `tpvs-tpvs-backend-1`, en dev y prod; cambia los hosts internos, el `.env`, el `Makefile`, `CLAUDE.md` y la documentación, y conserva las claves de volumen. Excluido del SPEC 26. Prioridad: baja. (2026-11-24)

- [ ] **Respaldos de producción** — respaldo programado y restauración probada de PostgreSQL junto con el volumen de imágenes privadas (`tpvs-backend-storage`); excluido del SPEC 40, previsto como SPEC 41. Prioridad: alta. (2026-12-16)

## Ideas / por evaluar

- [ ] **Decidir el idioma de la documentación** — `docs/` está en inglés; los SPEC recientes y `frontend/AGENTS.md`, en español. Elegir uno y aplicarlo al modificar cada documento. Prioridad: baja. (2026-11-20)

## Convertido a SPEC

- [x] **Etiquetas del historial para el reparto de la entrega** — en «Historial de cambios», `requested_cash_amount` y `cash_commission_percentage` (SPEC 28) salen con el nombre técnico y el valor sin formato; agregar «Efectivo solicitado» como importe y «Comisión por efectivo» con `%` en `utils/history.ts`. Visto en el checkpoint del SPEC 31, fuera de su alcance. Prioridad: baja. (2026-12-01) → SPEC 38
