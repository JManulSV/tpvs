import { createElement } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it, vi } from "vitest";
import { Dialog } from "@/components/ui/dialog";
import type { CompanyReceiver } from "@/features/companies/types";

const listState: { isSuccess: boolean; isError: boolean; data: CompanyReceiver[] | undefined } = {
  isSuccess: true,
  isError: false,
  data: [],
};

vi.mock("@/features/companies/hooks/use-company-receivers", () => ({
  useCompanyReceivers: () => ({
    isSuccess: listState.isSuccess,
    isError: listState.isError,
    isPending: false,
    data: listState.data,
    refetch: () => undefined,
  }),
  useCreateCompanyReceiver: () => ({ isPending: false, mutateAsync: async () => undefined }),
}));

import { ReceivedBySelect } from "@/features/deliveries/components/received-by-select";
import { AddReceiverContent } from "@/features/deliveries/components/add-receiver-dialog";
import {
  ADD_RECEIVER_VALUE,
  NO_RECEIVER_VALUE,
  buildReceiverOptions,
  defaultReceiverName,
  receiverSelectValue,
} from "@/features/deliveries/utils";

const ana: CompanyReceiver = {
  id: 1,
  company_id: 7,
  name: "Ana López",
  is_default: true,
  created_at: "2026-12-18T17:04:11.000000Z",
};
const luis: CompanyReceiver = { ...ana, id: 2, name: "Luis Pérez", is_default: false };

describe("default receiver", () => {
  it("is the catalog's default, or null when the company has none", () => {
    expect(defaultReceiverName([luis, ana])).toBe("Ana López");
    expect(defaultReceiverName([luis])).toBeNull();
    expect(defaultReceiverName([])).toBeNull();
  });
});

describe("receiver select options", () => {
  it("lists no-name first, the catalog in order, and adding last", () => {
    const options = buildReceiverOptions([ana, luis], "", true);

    expect(options.map((option) => option.label)).toEqual([
      "Sin nombre",
      "Ana López",
      "Luis Pérez",
      "Agregar persona…",
    ]);
    expect(options[0]?.value).toBe(NO_RECEIVER_VALUE);
    expect(options[options.length - 1]?.value).toBe(ADD_RECEIVER_VALUE);
  });

  it("keeps a saved name that left the catalog and marks it", () => {
    const options = buildReceiverOptions([ana], "Juan Perez", true);

    expect(options).toContainEqual({ value: "Juan Perez", label: "Juan Perez · no está en la lista" });
  });

  it("does not duplicate a saved name that is still in the catalog", () => {
    const options = buildReceiverOptions([ana], "Ana López", true);

    expect(options.filter((option) => option.value === "Ana López")).toHaveLength(1);
    expect(options.some((option) => option.label.includes("no está en la lista"))).toBe(false);
  });

  it("shows the saved name without the marker while the list is unavailable", () => {
    expect(buildReceiverOptions([], "Juan Perez", false)).toContainEqual({ value: "Juan Perez", label: "Juan Perez" });
  });

  it("maps the empty name to «Sin nombre» and any name to itself", () => {
    expect(receiverSelectValue("")).toBe(NO_RECEIVER_VALUE);
    expect(receiverSelectValue("Ana López")).toBe("Ana López");
  });
});

function select(props: Partial<Parameters<typeof ReceivedBySelect>[0]> = {}): string {
  return renderToStaticMarkup(
    createElement(ReceivedBySelect, {
      id: "received-by-name",
      value: "",
      companyId: 7,
      onChange: () => undefined,
      ...props,
    }),
  );
}

describe("received-by select", () => {
  it("renders the trigger with the field id and the error wiring", () => {
    listState.isSuccess = true;
    listState.isError = false;
    listState.data = [ana];

    const html = select({ error: "The receiver must be one of the company's receivers." });

    expect(html).toContain('id="received-by-name"');
    expect(html).toContain('aria-invalid="true"');
    expect(html).toContain('aria-describedby="received-by-name-error"');
  });

  it("shows the list error with a retry while keeping the saved value", () => {
    listState.isSuccess = false;
    listState.isError = true;
    listState.data = undefined;

    const html = select({ value: "Juan Perez" });

    expect(html).toContain("No se pudo cargar la lista de personas.");
    expect(html).toContain("Reintentar");
  });
});

describe("quick add content", () => {
  it("opens with the title, the field and the create button", () => {
    const html = renderToStaticMarkup(
      createElement(
        Dialog,
        { open: true },
        createElement(AddReceiverContent, { companyId: 7, onCancel: () => undefined, onCreated: () => undefined }),
      ),
    );

    expect(html).toContain("Agregar persona");
    expect(html).toContain("Agregar y seleccionar");
    expect(html).toContain('id="add-receiver-name"');
  });
});
