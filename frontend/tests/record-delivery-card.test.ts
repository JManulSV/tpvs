import { createElement } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it, vi } from "vitest";
import type { Delivery } from "@/features/deliveries/types";
import { RecordDeliveryCard } from "@/features/records/components/detail/record-delivery-card";
import type { RecordListItem } from "@/features/records/types";

const deliveryState: { value: Delivery | null } = { value: null };

vi.mock("@/features/deliveries/hooks/use-deliveries", () => ({
  useDelivery: () => ({
    data: deliveryState.value,
    error: null,
    isError: false,
    isPending: false,
    refetch: () => undefined,
  }),
}));

function record(overrides: Partial<RecordListItem> = {}): RecordListItem {
  return {
    id: 42,
    company: { id: 1, name: "Company ABC" },
    source: "MANUAL",
    status: "CONFIRMED",
    year: 2026,
    week: 38,
    week_start_date: "2026-09-09",
    week_end_date: "2026-09-15",
    commission_percentage: "6.50",
    image: null,
    ai_processing: null,
    details: [],
    ...overrides,
  } as RecordListItem;
}

function delivery(overrides: Partial<Delivery> = {}): Delivery {
  return { id: 1, is_stale: false, denominations: [], ...overrides } as Delivery;
}

function render(canEdit: boolean, r: RecordListItem = record()): string {
  return renderToStaticMarkup(createElement(RecordDeliveryCard, { canEdit, record: r }));
}

describe("RecordDeliveryCard view link", () => {
  it("shows Visualizar with mode=view next to the main action for an EDITOR with a delivery", () => {
    deliveryState.value = delivery();
    const html = render(true);

    expect(html).toContain('href="/records/42/delivery?mode=view"');
    expect(html).toContain(">Visualizar<");
    expect(html).toContain(">Editar entrega<");
  });

  it("does not duplicate the view link for a VIEWER, whose main action is Ver entrega", () => {
    deliveryState.value = delivery();
    const html = render(false);

    expect(html).not.toContain("Visualizar");
    expect(html).toContain(">Ver entrega<");
  });

  it("shows Visualizar for an EDITOR with a stale delivery", () => {
    deliveryState.value = delivery({ is_stale: true });
    const html = render(true);

    expect(html).toContain(">Visualizar<");
    expect(html).toContain(">Preparar nueva entrega<");
  });

  it("does not show Visualizar without a delivery", () => {
    deliveryState.value = null;
    const html = render(true);

    expect(html).not.toContain("Visualizar");
    expect(html).toContain(">Preparar entrega<");
  });

  it("does not show Visualizar when the record is not confirmed", () => {
    deliveryState.value = delivery();
    const html = render(true, record({ status: "NEEDS_REVIEW" }));

    expect(html).not.toContain("Visualizar");
  });
});
