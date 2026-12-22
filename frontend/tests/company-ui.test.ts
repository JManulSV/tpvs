import { createElement } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it, vi } from "vitest";
import { CompaniesCardList } from "@/features/companies/components/companies-card-list";
import { CompaniesTable } from "@/features/companies/components/companies-table";
import { CreateCompanyForm } from "@/features/companies/components/create-company-form";
import { Dialog } from "@/components/ui/dialog";
import { DeleteCompanyContent } from "@/features/companies/components/delete-company-dialog";
import type { CompanyDeletionImpact } from "@/features/companies/types";
import {
  getDeletionImpactLines,
  isDeleteConfirmationMatch,
} from "@/features/companies/utils";

const impactState: {
  isPending: boolean;
  isError: boolean;
  data: CompanyDeletionImpact | undefined;
} = { isPending: false, isError: false, data: undefined };

vi.mock("@/features/companies/hooks/use-companies", () => ({
  useCompanyDeletionImpact: () => ({
    isPending: impactState.isPending,
    isError: impactState.isError,
    data: impactState.data,
    refetch: () => undefined,
  }),
  useCreateCompany: () => ({ mutateAsync: async () => undefined }),
  useUpdateCompany: () => ({ mutateAsync: async () => undefined }),
  useDeleteCompany: () => ({ mutateAsync: async () => undefined, isPending: false }),
}));

const company = { id: 7, name: "Acme", records_count: 3, created_at: "2026-01-12T17:04:11.000000Z" };

const impact: CompanyDeletionImpact = {
  company: { id: 7, name: "Acme" },
  records_total: 5,
  records_by_status: { CONFIRMED: 3, NEEDS_REVIEW: 1, ERROR: 1 },
  deliveries_count: 2,
  images_count: 4,
  history_events_count: 17,
  receivers_count: 2,
};

const actions = { onEdit: () => undefined, onReceivers: () => undefined, onDelete: () => undefined };

/** Dialog parts need a Dialog root; `open` renders its children without a portal. */
function inDialog(child: ReturnType<typeof createElement>): string {
  return renderToStaticMarkup(createElement(Dialog, { open: true }, child));
}

function deleteContent(): string {
  return inDialog(
    createElement(DeleteCompanyContent, {
      company,
      inputRef: { current: null },
      isSubmitting: false,
      onCancel: () => undefined,
      onConfirm: async () => undefined,
    }),
  );
}

function setImpact(state: Partial<typeof impactState>): void {
  Object.assign(impactState, { isPending: false, isError: false, data: undefined }, state);
}

describe("company row actions visibility", () => {
  it("shows no actions menu to a VIEWER (no actions prop) in the table and the cards", () => {
    const table = renderToStaticMarkup(
      createElement(CompaniesTable, { companies: [company], createdCompanyId: null }),
    );
    const cards = renderToStaticMarkup(
      createElement(CompaniesCardList, { companies: [company], createdCompanyId: null }),
    );

    expect(table).not.toContain("Acciones de Acme");
    expect(cards).not.toContain("Acciones de Acme");
    expect(table).toContain("Ver registros");
  });

  it("shows the per-company actions menu trigger to an EDITOR in the table and the cards", () => {
    const table = renderToStaticMarkup(
      createElement(CompaniesTable, { companies: [company], createdCompanyId: null, actions }),
    );
    const cards = renderToStaticMarkup(
      createElement(CompaniesCardList, { companies: [company], createdCompanyId: null, actions }),
    );

    expect(table).toContain('aria-label="Acciones de Acme"');
    expect(cards).toContain('aria-label="Acciones de Acme"');
  });
});

describe("company form copy by mode", () => {
  function form(mode: "create" | "edit"): string {
    return inDialog(
      createElement(CreateCompanyForm, {
        mode,
        initialName: mode === "edit" ? "Acme" : "",
        layout: "dialog",
        onCancel: () => undefined,
        onSave: async () => company,
        onSaved: () => undefined,
      }),
    );
  }

  it("creates with the create title, button and correction hint", () => {
    const html = form("create");

    expect(html).toContain("Nueva empresa");
    expect(html).toContain("Crear empresa");
    expect(html).toContain("Puedes corregir el nombre después desde el menú de la empresa.");
  });

  it("edits with the edit title and save button, without the create hint", () => {
    const html = form("edit");

    expect(html).toContain("Editar empresa");
    expect(html).toContain("Guardar cambios");
    expect(html).not.toContain("Puedes corregir el nombre");
  });
});

describe("delete company content", () => {
  it("shows the loading state and keeps the delete button disabled while the impact loads", () => {
    setImpact({ isPending: true });
    const html = deleteContent();

    expect(html).toContain("Calculando lo que se eliminará…");
    expect(html).toContain("Esta acción no se puede deshacer.");
    expect(html).toMatch(/<button[^>]*disabled[^>]*>[^<]*Eliminar empresa/);
  });

  it("shows the impact summary once loaded, but keeps the button disabled until the name is typed", () => {
    setImpact({ data: impact });
    const html = deleteContent();

    expect(html).toContain("5 registros (Por revisar: 1, Error: 1, Confirmado: 3)");
    expect(html).toContain("2 entregas");
    expect(html).toContain("4 imágenes");
    expect(html).toContain("17 eventos de historial");
    expect(html).toMatch(/<button[^>]*disabled[^>]*>[^<]*Eliminar empresa/);
  });

  it("offers a retry when the impact fails to load", () => {
    setImpact({ isError: true });
    const html = deleteContent();

    expect(html).toContain("No se pudo calcular el impacto.");
    expect(html).toContain("Reintentar");
    expect(html).not.toContain("Se eliminarán:");
  });
});

describe("deletion summary lines", () => {
  it("uses singular forms and omits the status breakdown when there are no records", () => {
    expect(
      getDeletionImpactLines({
        ...impact,
        records_total: 0,
        records_by_status: {},
        deliveries_count: 1,
        images_count: 0,
        history_events_count: 1,
        receivers_count: 0,
      }),
    ).toEqual([
      "0 registros",
      "1 entrega",
      "0 imágenes",
      "1 evento de historial",
      "0 personas que reciben",
    ]);
  });

  it("lists only the statuses that have records, in workflow order", () => {
    // Statuses follow the workflow order of RecordStatus, not the order of the input object.
    expect(getDeletionImpactLines(impact)[0]).toBe(
      "5 registros (Por revisar: 1, Error: 1, Confirmado: 3)",
    );
  });
});

describe("delete confirmation match", () => {
  it("requires the exact name, ignoring only surrounding spaces the backend also trims", () => {
    expect(isDeleteConfirmationMatch("Acme", "Acme")).toBe(true);
    expect(isDeleteConfirmationMatch("  Acme ", "Acme")).toBe(true);
    expect(isDeleteConfirmationMatch("acme", "Acme")).toBe(false);
    expect(isDeleteConfirmationMatch("Acme S.A.", "Acme")).toBe(false);
    expect(isDeleteConfirmationMatch("", "Acme")).toBe(false);
  });
});
