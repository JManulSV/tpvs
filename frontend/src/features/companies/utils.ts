import type { AuthUser } from "@/features/auth/types";
import { recordListHref } from "@/features/records/utils/filters";
import { formatShortDate } from "@/lib/format";
import { recordStatuses, recordStatusMeta } from "@/lib/status";
import type { Company, CompanyDeletionImpact } from "./types";

type UserRole = AuthUser["role"];

/** Backend text for a duplicate name (pinned by `CompaniesApiTest`). */
const BACKEND_DUPLICATE_MESSAGE = "A company with this name already exists.";

export const COMPANY_DUPLICATE_MESSAGE = "Ya existe una empresa con ese nombre.";

const FALLBACK_NAME_ERROR_MESSAGE = "Revisa el nombre de la empresa.";

export function getCompaniesSubtitle(role: UserRole): string {
  return role === "EDITOR"
    ? "Catálogo de empresas para tus registros"
    : "Catálogo de empresas";
}

/** "1 empresa" · "6 empresas" */
export function getCompanyCountLabel(total: number): string {
  return `${total} ${total === 1 ? "empresa" : "empresas"}`;
}

/** "1 confirmado" · "24 confirmados" */
export function getConfirmedCountLabel(count: number): string {
  return `${count} ${count === 1 ? "confirmado" : "confirmados"}`;
}

/** "24 confirmados · creada 12/01/26" */
export function getCompanyMetaLine(
  company: Pick<Company, "records_count" | "created_at">,
): string {
  return `${getConfirmedCountLabel(company.records_count)} · creada ${formatShortDate(company.created_at)}`;
}

/** Accessible name of the row link. */
export function getCompanyRowLabel(company: Pick<Company, "name">): string {
  return `Ver registros de ${company.name}`;
}

/** "/records?company_id=1" — all statuses, so pending records stay visible. */
export function getCompanyRecordsHref(companyId: number): string {
  return recordListHref({ filters: { company_id: companyId }, search: "", page: 1 });
}

/** Spanish message for the `name` field from the backend's `422` messages. */
export function getCompanyNameErrorMessage(messages: string[]): string {
  if (messages.includes(BACKEND_DUPLICATE_MESSAGE)) return COMPANY_DUPLICATE_MESSAGE;

  return messages[0] ?? FALLBACK_NAME_ERROR_MESSAGE;
}

function pluralize(count: number, singular: string, plural: string): string {
  return `${count} ${count === 1 ? singular : plural}`;
}

/**
 * The lines of the delete summary: «Se eliminarán …». Only statuses with records appear
 * in the breakdown.
 */
export function getDeletionImpactLines(impact: CompanyDeletionImpact): string[] {
  const statusParts = recordStatuses
    .filter((status) => (impact.records_by_status[status] ?? 0) > 0)
    .map((status) => `${recordStatusMeta[status].label}: ${impact.records_by_status[status]}`);
  const breakdown = statusParts.length > 0 ? ` (${statusParts.join(", ")})` : "";

  return [
    `${pluralize(impact.records_total, "registro", "registros")}${breakdown}`,
    pluralize(impact.deliveries_count, "entrega", "entregas"),
    pluralize(impact.images_count, "imagen", "imágenes"),
    pluralize(impact.history_events_count, "evento de historial", "eventos de historial"),
    pluralize(impact.receivers_count, "persona que recibe", "personas que reciben"),
  ];
}

/**
 * The delete button unlocks when the typed text equals the company name. The backend trims
 * the received text too, so the same rule applies on both sides.
 */
export function isDeleteConfirmationMatch(typed: string, companyName: string): boolean {
  return typed.trim() === companyName;
}
