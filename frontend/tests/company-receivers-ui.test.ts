import { createElement } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it, vi } from "vitest";
import { Dialog } from "@/components/ui/dialog";
import { CompanyReceiversContent } from "@/features/companies/components/company-receivers-dialog";
import type { CompanyReceiver } from "@/features/companies/types";

const listState: {
  isPending: boolean;
  isError: boolean;
  isSuccess: boolean;
  data: CompanyReceiver[] | undefined;
} = { isPending: false, isError: false, isSuccess: true, data: [] };

vi.mock("@/features/companies/hooks/use-company-receivers", () => ({
  useCompanyReceivers: () => ({
    isPending: listState.isPending,
    isError: listState.isError,
    isSuccess: listState.isSuccess,
    data: listState.data,
    refetch: () => undefined,
  }),
  useCreateCompanyReceiver: () => ({ isPending: false, mutateAsync: async () => undefined }),
  useUpdateCompanyReceiver: () => ({ isPending: false, mutateAsync: async () => undefined }),
  useDeleteCompanyReceiver: () => ({ isPending: false, mutateAsync: async () => undefined }),
}));

const company = { id: 7, name: "Acme", records_count: 3, created_at: "2026-01-12T17:04:11.000000Z" };

const ana: CompanyReceiver = {
  id: 3,
  company_id: 7,
  name: "Ana López",
  is_default: true,
  created_at: "2026-12-18T17:04:11.000000Z",
};

const luis: CompanyReceiver = { ...ana, id: 4, name: "Luis Pérez", is_default: false };

/** Dialog parts need a Dialog root; `open` renders its children without a portal. */
function content(): string {
  return renderToStaticMarkup(
    createElement(
      Dialog,
      { open: true },
      createElement(CompanyReceiversContent, {
        company,
        inputRef: { current: null },
        onClose: () => undefined,
      }),
    ),
  );
}

function setList(state: Partial<typeof listState>): void {
  Object.assign(listState, { isPending: false, isError: false, isSuccess: true, data: [] }, state);
}

describe("company receivers dialog content", () => {
  it("shows the loading message while the list is pending", () => {
    setList({ isPending: true, isSuccess: false, data: undefined });

    expect(content()).toContain("Cargando personas…");
  });

  it("shows the error with a retry button when the list fails", () => {
    setList({ isError: true, isSuccess: false, data: undefined });
    const html = content();

    expect(html).toContain("No se pudo cargar la lista.");
    expect(html).toContain("Reintentar");
  });

  it("shows the empty message for a company without receivers", () => {
    setList({ data: [] });

    expect(content()).toContain("Esta empresa aún no tiene personas que reciben.");
  });

  it("lists the receivers with the default badge and the matching default toggle", () => {
    setList({ data: [ana, luis] });
    const html = content();

    expect(html).toContain("Ana López");
    expect(html).toContain("Luis Pérez");
    expect(html).toContain("Predeterminada");
    expect(html).toContain('aria-label="Quitar predeterminada a Ana López"');
    expect(html).toContain('aria-label="Marcar como predeterminada a Luis Pérez"');
    expect(html).toContain('aria-label="Editar Luis Pérez"');
    expect(html).toContain('aria-label="Eliminar Luis Pérez"');
  });

  it("explains that changing or deleting a receiver keeps the saved deliveries", () => {
    setList({ data: [ana] });

    expect(content()).toContain("Cambiar o eliminar una persona no modifica las entregas ya guardadas.");
  });
});
