import { createElement } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it, vi } from "vitest";
import {
  HistoryEventView,
  RecordHistoryList,
  RecordHistoryPanel,
} from "@/features/records/components/detail/record-history-panel";
import type { RecordHistoryChange, RecordHistoryEntry } from "@/features/records/types";
import {
  HISTORY_VISIBLE_CHANGES,
  historyActionLabel,
  historyEventNewStatus,
  splitHistoryChanges,
} from "@/features/records/utils/history";

// `requests` counts the calls to the history query: the panel must not make one while collapsed.
const historyState: { entries: RecordHistoryEntry[]; requests: number } = { entries: [], requests: 0 };

vi.mock("@/features/records/hooks/use-records", () => ({
  useRecordHistory: () => {
    historyState.requests += 1;
    return {
      data: {
        data: historyState.entries,
        meta: { current_page: 1, last_page: 1, per_page: 20, total: historyState.entries.length },
      },
      error: null,
      isError: false,
      isPending: false,
      refetch: () => undefined,
    };
  },
}));

function change(field_name: string, previous_value: string | null, new_value: string | null): RecordHistoryChange {
  return { field_name, previous_value, new_value };
}

function incomeChanges(count: number): RecordHistoryChange[] {
  return Array.from({ length: count }, (_, index) => change(`details[${index + 1}].income`, null, `${index + 1}.00`));
}

function entry(overrides: Partial<RecordHistoryEntry> = {}): RecordHistoryEntry {
  return {
    id: 1,
    action: "record_reviewed",
    reason: "Revisión de la imagen",
    created_at: "2026-09-16T15:30:00.000000Z",
    delivery_id: null,
    user: { id: 7, name: "Ana Editora", email: "ana@example.com" },
    changes: [],
    ...overrides,
  };
}

function renderEvent(e: RecordHistoryEntry, expanded = false): string {
  return renderToStaticMarkup(
    createElement("ol", null, createElement(HistoryEventView, { entry: e, expanded, isLast: true, onToggleExpanded: () => undefined })),
  );
}

function count(html: string, text: string): number {
  return html.split(text).length - 1;
}

describe("historyActionLabel (SPEC 31)", () => {
  it("labels the nine actions", () => {
    expect({
      record_created: historyActionLabel("record_created"),
      record_reviewed: historyActionLabel("record_reviewed"),
      record_corrected: historyActionLabel("record_corrected"),
      record_reopened: historyActionLabel("record_reopened"),
      record_confirmed: historyActionLabel("record_confirmed"),
      record_canceled: historyActionLabel("record_canceled"),
      delivery_created: historyActionLabel("delivery_created"),
      delivery_updated: historyActionLabel("delivery_updated"),
      document_generated: historyActionLabel("document_generated"),
    }).toEqual({
      record_created: "Registro creado",
      record_reviewed: "Revisión antes de confirmar",
      record_corrected: "Registro corregido",
      record_reopened: "Registro reabierto",
      record_confirmed: "Registro confirmado",
      record_canceled: "Registro cancelado",
      delivery_created: "Entrega preparada",
      delivery_updated: "Entrega actualizada",
      document_generated: "Documento Word generado",
    });
  });

  it("shows an unknown action as is", () => {
    expect(historyActionLabel("something_new")).toBe("something_new");
    expect(historyActionLabel("toString")).toBe("toString");
  });
});

describe("historyEventNewStatus", () => {
  it("returns the new status of the event's status change, or null", () => {
    expect(historyEventNewStatus({ changes: [change("week", "1", "2"), change("status", "CONFIRMED", "NEEDS_REVIEW")] }))
      .toBe("NEEDS_REVIEW");
    expect(historyEventNewStatus({ changes: [change("week", "1", "2")] })).toBeNull();
    expect(historyEventNewStatus({ changes: [] })).toBeNull();
  });
});

describe("splitHistoryChanges", () => {
  it("shows everything up to the limit", () => {
    const changes = incomeChanges(HISTORY_VISIBLE_CHANGES);

    expect(splitHistoryChanges(changes, false)).toEqual({ visible: changes, hiddenCount: 0 });
  });

  it("hides what goes past the limit until expanded", () => {
    const changes = incomeChanges(8);

    expect(splitHistoryChanges(changes, false)).toEqual({ visible: changes.slice(0, 5), hiddenCount: 3 });
    expect(splitHistoryChanges(changes, true)).toEqual({ visible: changes, hiddenCount: 0 });
  });
});

describe("HistoryEventView", () => {
  it("shows no reason line for an event saved without a reason (SPEC 36)", () => {
    const html = renderEvent(entry({
      action: "record_reviewed",
      reason: "",
      changes: [change("details[1].income", "100.00", "120.00")],
    }));

    expect(html).toContain("Revisión antes de confirmar");
    expect(html).not.toContain("Motivo:");
  });

  it("shows the action, user and reason once, then every change", () => {
    const html = renderEvent(entry({
      action: "record_reopened",
      reason: "Se corrigió el ingreso",
      changes: [
        change("status", "CONFIRMED", "NEEDS_REVIEW"),
        change("details[1].income", "100.00", "120.00"),
        change("company", "Acme", "Beta"),
      ],
    }));

    expect(count(html, "Registro reabierto")).toBe(1);
    expect(count(html, "Ana Editora")).toBe(1);
    expect(count(html, "Motivo: Se corrigió el ingreso")).toBe(1);
    expect(html).toContain("Estado:</span> Confirmado → Por revisar");
    expect(html).toContain("Movimiento 1 · Ingreso:</span> $100.00 → $120.00");
    expect(html).toContain("Empresa:</span> Acme → Beta");
    expect(html.indexOf("Estado:")).toBeLessThan(html.indexOf("Movimiento 1 · Ingreso:"));
    expect(html).not.toContain("Ver ");
  });

  it("shows only the header and reason for an event without changes", () => {
    const html = renderEvent(entry({ action: "document_generated", reason: "Documento Word generado", changes: [] }));

    expect(html).toContain("Documento Word generado");
    expect(html).toContain("Motivo: Documento Word generado");
    expect(html).not.toContain("<ul");
    expect(html).not.toContain("<button");
  });

  it("colors the dot by action and new status", () => {
    expect(renderEvent(entry({ action: "record_confirmed", changes: [change("status", "NEEDS_REVIEW", "CONFIRMED")] })))
      .toContain("bg-status-confirmed");
    expect(renderEvent(entry({ action: "document_generated" }))).toContain("bg-status-processing");
    expect(renderEvent(entry({ action: "record_created", changes: [change("status", null, "PENDING")] })))
      .toContain("bg-status-pending");
  });

  it("hides changes past five behind «Ver N más»", () => {
    const html = renderEvent(entry({ changes: incomeChanges(8) }));

    expect(count(html, "<li class=\"text-sm")).toBe(5);
    expect(html).toContain("Movimiento 5 · Ingreso");
    expect(html).not.toContain("Movimiento 6 · Ingreso");
    expect(html).toContain("Ver 3 más");
    expect(html).toContain("aria-expanded=\"false\"");

    const listId = /<ul[^>]* id="([^"]+)"/.exec(html)?.[1];
    expect(listId).toBeDefined();
    expect(html).toContain(`aria-controls="${listId}"`);
  });

  it("shows every change once expanded", () => {
    const html = renderEvent(entry({ changes: incomeChanges(8) }), true);

    expect(count(html, "<li class=\"text-sm")).toBe(8);
    expect(html).toContain("Movimiento 8 · Ingreso");
    expect(html).toContain("Ver menos");
    expect(html).toContain("aria-expanded=\"true\"");
  });

  it("shows no button with exactly five changes", () => {
    const html = renderEvent(entry({ changes: incomeChanges(5) }));

    expect(count(html, "<li class=\"text-sm")).toBe(5);
    expect(html).not.toContain("<button");
  });
});

describe("RecordHistoryPanel", () => {
  it("starts collapsed: no events, no request, and a closed toggle", () => {
    historyState.entries = [
      entry({ id: 2, action: "record_confirmed", changes: [change("status", "NEEDS_REVIEW", "CONFIRMED")] }),
    ];
    historyState.requests = 0;

    const html = renderToStaticMarkup(createElement(RecordHistoryPanel, { recordId: 42 }));

    expect(html).toContain("Historial de cambios");
    expect(html).toContain("Ver historial");
    expect(html).toContain('aria-expanded="false"');
    expect(html).not.toContain("Registro confirmado");
    expect(historyState.requests).toBe(0);
  });
});

describe("RecordHistoryList", () => {
  it("renders one item per event, newest first", () => {
    historyState.entries = [
      entry({ id: 2, action: "record_confirmed", changes: [change("status", "NEEDS_REVIEW", "CONFIRMED")] }),
      entry({ id: 1, action: "record_reviewed", changes: incomeChanges(7) }),
    ];

    const html = renderToStaticMarkup(createElement(RecordHistoryList, { recordId: 42 }));

    expect(html.indexOf("Registro confirmado")).toBeLessThan(html.indexOf("Revisión antes de confirmar"));
    expect(count(html, "Ana Editora")).toBe(2);
    expect(html).toContain("Ver 2 más");
    expect(html).not.toContain("Movimiento 6 · Ingreso");
  });

  it("shows the empty state", () => {
    historyState.entries = [];

    expect(renderToStaticMarkup(createElement(RecordHistoryList, { recordId: 42 }))).toContain("Sin cambios registrados.");
  });
});
