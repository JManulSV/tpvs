import { createElement } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it } from "vitest";
import { RecordProcessingCard } from "@/features/records/components/detail/record-processing-card";
import type { RecordListItem } from "@/features/records/types";

function imageRecord(overrides: Partial<RecordListItem> = {}): RecordListItem {
  return {
    id: 7,
    company: { id: 1, name: "Company ABC" },
    source: "IMAGE",
    status: "NEEDS_REVIEW",
    year: 2026,
    week: 38,
    week_start_date: "2026-09-09",
    week_end_date: "2026-09-15",
    commission_percentage: "6.50",
    image: null,
    ai_processing: {
      id: 3,
      status: "NEEDS_REVIEW",
      provider: "ollama",
      model: "llava",
      started_at: "2026-09-16T10:00:00Z",
      completed_at: "2026-09-16T10:01:00Z",
      issues: [{ code: "LOW_CONFIDENCE", message: "Revisar el importe total." }],
    },
    details: [],
    ...overrides,
  } as RecordListItem;
}

function render(record: RecordListItem): string {
  return renderToStaticMarkup(createElement(RecordProcessingCard, { record }));
}

describe("RecordProcessingCard disclosure", () => {
  it("renders collapsed by default with the status in the header and no details", () => {
    const html = render(imageRecord());

    expect(html).toContain('aria-expanded="false"');
    expect(html).toContain("Procesamiento automático");
    expect(html).toContain("Lista para revisión");
    expect(html).not.toContain("ollama");
    expect(html).not.toContain("Revisar el importe total.");
    expect(html).not.toContain("<dl");
  });

  it("shows «Sin procesamiento» in the header when the record has no processing", () => {
    const html = render(imageRecord({ ai_processing: null }));

    expect(html).toContain("Sin procesamiento");
    expect(html).toContain('aria-expanded="false"');
    expect(html).not.toContain("Todavía no hay procesamiento para esta imagen.");
  });
});
