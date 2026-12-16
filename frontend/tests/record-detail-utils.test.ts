import { describe, expect, it } from "vitest";
import type { Delivery } from "@/features/deliveries/types";
import {
  getDeliveryCardState,
  getHeroNote,
  getHistoryDotClass,
  getRecordBanner,
  getRecordPeriodLine,
  getRecordTitle,
  getReportMonthName,
} from "@/features/records/utils/detail";
import { historyFieldLabel, historyValue } from "@/features/records/utils/history";
import { recordStatuses, type RecordListItem } from "@/features/records/types";

function record(overrides: Partial<RecordListItem> = {}): RecordListItem {
  return {
    id: 1,
    company: { id: 1, name: "Company ABC" },
    source: "IMAGE",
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
  };
}

function delivery(overrides: Partial<Delivery> = {}): Delivery {
  return {
    id: 1,
    record_id: 1,
    delivery_date: "2026-09-16",
    delivered_by_name: "Ana",
    received_by_name: null,
    prepared_return_amount: "9800.00",
    current_return_amount: "9800.00",
    is_stale: false,
    requested_cash_amount: "9800.00",
    transfer_amount: "0.00",
    cash_commission_percentage: "0.00",
    cash_commission: "0.00",
    cash_amount: "9800.00",
    denominations: [],
    created_at: null,
    updated_at: null,
    ...overrides,
  };
}

describe("getRecordTitle", () => {
  it("uses the company name or a fallback", () => {
    expect(getRecordTitle(record())).toBe("Company ABC");
    expect(getRecordTitle(record({ company: null }))).toBe("Registro sin empresa");
  });
});

describe("getRecordPeriodLine", () => {
  it("formats the week range", () => {
    expect(getRecordPeriodLine(record())).toBe("Semana 38 · 9 sep 2026 – 15 sep 2026");
  });

  it("handles a record without week", () => {
    expect(getRecordPeriodLine(record({ week: null }))).toBe("Sin periodo todavía");
  });
});

describe("getReportMonthName", () => {
  it("uses the month of the end date when the week crosses months", () => {
    expect(getReportMonthName("2026-09-02")).toBe("septiembre");
  });

  it("returns null for null or invalid values", () => {
    expect(getReportMonthName(null)).toBeNull();
    expect(getReportMonthName("15/09/2026")).toBeNull();
    expect(getReportMonthName("2026-13-01")).toBeNull();
  });
});

describe("getHeroNote", () => {
  it("returns a note for each of the five statuses", () => {
    expect(recordStatuses).toHaveLength(5);

    for (const status of recordStatuses) {
      expect(getHeroNote(status).length).toBeGreaterThan(0);
    }

    expect(getHeroNote("NEEDS_REVIEW")).toBe("Pendiente de revisión. Todavía no cuenta en los totales.");
    expect(getHeroNote("PENDING")).toBe(getHeroNote("PROCESSING"));
    expect(getHeroNote("ERROR")).toBe("El procesamiento falló y no hay importes.");
  });
});

describe("getRecordBanner", () => {
  it("shows the extraction info banner to the editor on image records to review", () => {
    expect(getRecordBanner({ status: "NEEDS_REVIEW", source: "IMAGE" }, true)).toEqual({
      tone: "info",
      title: "Información extraída automáticamente. Revisa antes de confirmar.",
      text: null,
    });
  });

  it("shows the pending review banner for manual records and for viewers", () => {
    const expected = {
      tone: "review",
      title: "Pendiente de revisión.",
      text: "Este registro todavía no está confirmado y no cuenta en los totales.",
    };

    expect(getRecordBanner({ status: "NEEDS_REVIEW", source: "MANUAL" }, true)).toEqual(expected);
    expect(getRecordBanner({ status: "NEEDS_REVIEW", source: "IMAGE" }, false)).toEqual(expected);
    expect(getRecordBanner({ status: "NEEDS_REVIEW", source: "MANUAL" }, false)).toEqual(expected);
  });

  it("covers processing, error and confirmed", () => {
    expect(getRecordBanner({ status: "PENDING", source: "IMAGE" }, true)?.title).toBe("El registro se está procesando.");
    expect(getRecordBanner({ status: "PROCESSING", source: "IMAGE" }, false)?.tone).toBe("info");
    expect(getRecordBanner({ status: "ERROR", source: "IMAGE" }, true)?.tone).toBe("error");
    expect(getRecordBanner({ status: "CONFIRMED", source: "IMAGE" }, true)).toBeNull();
  });
});

describe("getDeliveryCardState", () => {
  it("blocks records that are not confirmed", () => {
    expect(getDeliveryCardState("NEEDS_REVIEW", undefined, true)).toEqual({
      chip: "Bloqueada",
      tone: "none",
      actionLabel: null,
      canView: false,
    });
    expect(getDeliveryCardState("NEEDS_REVIEW", delivery(), true).canView).toBe(false);
  });

  it("handles a confirmed record without delivery", () => {
    expect(getDeliveryCardState("CONFIRMED", null, true)).toEqual({
      chip: "Sin entrega",
      tone: "none",
      actionLabel: "Preparar entrega",
      canView: false,
    });
    expect(getDeliveryCardState("CONFIRMED", null, false)).toEqual({
      chip: "Sin entrega",
      tone: "none",
      actionLabel: null,
      canView: false,
    });
  });

  it("handles a stale delivery", () => {
    const stale = delivery({ is_stale: true });

    expect(getDeliveryCardState("CONFIRMED", stale, true)).toEqual({
      chip: "Desactualizada",
      tone: "stale",
      actionLabel: "Preparar nueva entrega",
      canView: true,
    });
    expect(getDeliveryCardState("CONFIRMED", stale, false)).toEqual({
      chip: "Desactualizada",
      tone: "stale",
      actionLabel: "Ver entrega",
      canView: true,
    });
  });

  it("handles a current delivery", () => {
    expect(getDeliveryCardState("CONFIRMED", delivery(), true)).toEqual({
      chip: "Preparada",
      tone: "ready",
      actionLabel: "Editar entrega",
      canView: true,
    });
    expect(getDeliveryCardState("CONFIRMED", delivery(), false)).toEqual({
      chip: "Preparada",
      tone: "ready",
      actionLabel: "Ver entrega",
      canView: true,
    });
  });
});

describe("getHistoryDotClass (SPEC 31)", () => {
  it("colors record creation and the event's new status", () => {
    expect(getHistoryDotClass("record_created", "PENDING")).toBe("bg-status-pending");
    expect(getHistoryDotClass("record_confirmed", "CONFIRMED")).toBe("bg-status-confirmed");
    expect(getHistoryDotClass("record_reopened", "NEEDS_REVIEW")).toBe("bg-status-needs-review");
  });

  it("colors delivery events", () => {
    for (const action of ["delivery_created", "delivery_updated", "document_generated"]) {
      expect(getHistoryDotClass(action, null)).toBe("bg-status-processing");
    }
  });

  it("falls back to the accent color", () => {
    expect(getHistoryDotClass("record_reviewed", null)).toBe("bg-accent-foreground");
    expect(getHistoryDotClass("record_corrected", null)).toBe("bg-accent-foreground");
    expect(getHistoryDotClass("record_reviewed", "ERROR")).toBe("bg-accent-foreground");
  });
});

describe("record history labels (SPEC 27)", () => {
  it("labels the global percentage and the movement bank", () => {
    expect(historyFieldLabel("commission_percentage")).toBe("Porcentaje de comisión");
    expect(historyFieldLabel("details[1].bank")).toBe("Movimiento 1 · Banco");
    expect(historyFieldLabel("details[2].affiliation")).toBe("Movimiento 2 · Afiliación");
    expect(historyFieldLabel("details[1].income")).toBe("Movimiento 1 · Ingreso");
  });

  it("formats the percentage, incomes as money and the bank as text", () => {
    expect(historyValue("commission_percentage", "6.50")).toBe("6.50%");
    expect(historyValue("details[1].income", "236741.30")).toBe("$236,741.30");
    expect(historyValue("details[1].bank", "LUUM")).toBe("LUUM");
    expect(historyValue("commission_percentage", null)).toBe("—");
  });

  it("translates status values only for the status field", () => {
    expect(historyValue("status", "CONFIRMED")).toBe("Confirmado");
    expect(historyValue("company", "CONFIRMED")).toBe("CONFIRMED");
  });
});

describe("delivery split history labels (SPEC 38)", () => {
  it("labels the requested cash and the cash commission", () => {
    expect(historyFieldLabel("requested_cash_amount")).toBe("Efectivo solicitado");
    expect(historyFieldLabel("cash_commission_percentage")).toBe("Comisión por efectivo");
  });

  it("formats the requested cash as money and the cash commission as a percentage", () => {
    expect(historyValue("requested_cash_amount", "20000.00")).toBe("$20,000.00");
    expect(historyValue("cash_commission_percentage", "2.00")).toBe("2.00%");
    expect(historyValue("requested_cash_amount", null)).toBe("—");
    expect(historyValue("cash_commission_percentage", null)).toBe("—");
  });
});
