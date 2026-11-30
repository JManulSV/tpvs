import { createElement } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it, vi } from "vitest";
import { DeliveryScreen } from "@/features/deliveries/components/delivery-screen";
import type { Delivery } from "@/features/deliveries/types";
import type { RecordListItem, RecordStatus } from "@/features/records/types";

const state: { status: RecordStatus; delivery: Delivery | null } = { status: "CONFIRMED", delivery: null };

vi.mock("@/features/records/hooks/use-records", () => ({
  useRecord: () => ({
    data: { id: 8, status: state.status, source: "IMAGE", company: null, image: null, return_total: "0.00", week: 38, year: 2026, week_start_date: "2026-09-09", week_end_date: "2026-09-15" } as unknown as RecordListItem,
    isPending: false,
    isError: false,
    error: null,
    refetch: () => undefined,
  }),
}));

vi.mock("@/features/deliveries/hooks/use-deliveries", () => ({
  useDelivery: () => ({
    data: state.delivery,
    isPending: false,
    isError: false,
    error: null,
    refetch: () => undefined,
  }),
}));

function delivery(overrides: Partial<Delivery> = {}): Delivery {
  return {
    id: 1,
    is_stale: false,
    denominations: [],
    prepared_return_amount: "200.00",
    current_return_amount: "200.00",
    requested_cash_amount: "0.00",
    transfer_amount: "200.00",
    cash_amount: "0.00",
    cash_commission: "0.00",
    cash_commission_percentage: "0.00",
    delivery_date: "2026-11-30",
    delivered_by_name: "Test Editor",
    received_by_name: null,
    ...overrides,
  } as unknown as Delivery;
}

function render(props: { canEdit: boolean; isEditor: boolean; isViewMode: boolean }): string {
  return renderToStaticMarkup(createElement(DeliveryScreen, { recordId: 8, userName: "Test", ...props }));
}

describe("DeliveryScreen read-only view", () => {
  it("gives an EDITOR in view mode a button back to editing, and no note", () => {
    state.status = "CONFIRMED";
    state.delivery = delivery();
    const html = render({ canEdit: false, isEditor: true, isViewMode: true });

    expect(html).toContain('href="/records/8/delivery"');
    expect(html).toContain(">Editar entrega<");
    expect(html).not.toContain("Estás viendo la entrega");
    expect(html).not.toContain('role="note"');
    expect(html).toContain("Ver entrega");
  });

  it("offers a new preparation to an EDITOR when the delivery is stale", () => {
    state.status = "CONFIRMED";
    state.delivery = delivery({ is_stale: true });
    const html = render({ canEdit: false, isEditor: true, isViewMode: true });

    expect(html).toContain(">Preparar nueva entrega<");
  });

  it("does not offer editing to a VIEWER", () => {
    state.status = "CONFIRMED";
    state.delivery = delivery();
    const html = render({ canEdit: false, isEditor: false, isViewMode: false });

    expect(html).not.toContain(">Editar entrega<");
    expect(html).toContain("Tienes acceso de solo lectura");
  });

  it("does not offer editing to an EDITOR in view mode when the record is not confirmed", () => {
    state.status = "NEEDS_REVIEW";
    state.delivery = delivery();
    const html = render({ canEdit: false, isEditor: true, isViewMode: true });

    expect(html).not.toContain('href="/records/8/delivery"');
    expect(html).toContain("El registro no está confirmado");
  });
});
