import { createElement } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it, vi } from "vitest";
import { ImageReadingStatus } from "@/features/records/components/capture/image-reading-status";
import { getReadingRedirectHref } from "@/features/records/utils/capture";
import type { RecordListItem, RecordStatus } from "@/features/records/types";

const recordState: { status: RecordStatus } = { status: "NEEDS_REVIEW" };

vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: () => undefined, push: () => undefined }),
}));

vi.mock("@/features/records/hooks/use-records", () => ({
  useRecord: () => ({
    data: { id: 9, status: recordState.status, source: "IMAGE", ai_processing: null } as unknown as RecordListItem,
    isPending: false,
    error: null,
    refetch: () => undefined,
  }),
  useCancelRecord: () => ({ isPending: false, mutateAsync: async () => undefined, reset: () => undefined }),
  useRetryAiProcessing: () => ({ isPending: false, mutateAsync: async () => undefined, reset: () => undefined }),
}));

function render(status: RecordStatus): string {
  recordState.status = status;
  return renderToStaticMarkup(createElement(ImageReadingStatus, { recordId: 9 }));
}

describe("getReadingRedirectHref", () => {
  it("sends a record that finished reading to its edit screen", () => {
    expect(getReadingRedirectHref("NEEDS_REVIEW", 5)).toBe("/records/5");
  });

  it("does not redirect while reading, on error, or when canceled", () => {
    expect(getReadingRedirectHref("PENDING", 5)).toBeNull();
    expect(getReadingRedirectHref("PROCESSING", 5)).toBeNull();
    expect(getReadingRedirectHref("ERROR", 5)).toBeNull();
    expect(getReadingRedirectHref("CANCELED", 5)).toBeNull();
  });
});

describe("ImageReadingStatus", () => {
  it("no longer offers confirmation when reading is ready", () => {
    const html = render("NEEDS_REVIEW");

    expect(html).not.toContain("Confirmar registro");
    expect(html).not.toContain("Editar registro");
    expect(html).toContain("Abriendo el registro para revisarlo");
  });

  it("keeps retry and cancel on error without a redirect message", () => {
    const html = render("ERROR");

    expect(html).toContain("Reintentar lectura");
    expect(html).toContain("Cancelar registro");
    expect(html).not.toContain("Abriendo el registro");
  });

  it("keeps the canceled message", () => {
    expect(render("CANCELED")).toContain("El registro fue cancelado.");
  });
});
