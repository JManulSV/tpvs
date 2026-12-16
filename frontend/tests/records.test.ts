import { afterEach, describe, expect, it, vi } from "vitest";

vi.mock("@/lib/api-client", () => ({
  apiClient: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    delete: vi.fn(),
  },
}));

import { apiClient } from "@/lib/api-client";
import { getRecordActionPermissions } from "@/features/records/utils/actions";
import { parseRecordListQuery, recordListHref } from "@/features/records/utils/filters";
import { manualRecordFormSchema, updateManualRecordFormSchema } from "@/features/records/schemas/record.schema";
import { recordsService } from "@/features/records/services/records.service";
import { RecordsApiError, type RecordSource, type RecordStatus } from "@/features/records/types";

const apiClientMock = vi.mocked(apiClient);

afterEach(() => {
  vi.resetAllMocks();
});

const validRecord = {
  company_id: 1,
  year: 2026,
  week: 38,
  week_start_date: "2026-09-14",
  week_end_date: "2026-09-20",
  commission_percentage: "6.50",
  details: [
    {
      affiliation: "8889067",
      bank: "LUUM",
      income: "236741.30",
    },
  ],
};

describe("manual record schemas", () => {
  it("accepts business periods with one global percentage", () => {
    expect(manualRecordFormSchema.safeParse(validRecord).success).toBe(true);
    expect(updateManualRecordFormSchema.safeParse(validRecord).success).toBe(false);
    expect(updateManualRecordFormSchema.safeParse({ ...validRecord, reason: "Correction" }).success).toBe(true);
    expect(updateManualRecordFormSchema.safeParse({ ...validRecord, reason: "  " }).success).toBe(true);
    expect(updateManualRecordFormSchema.safeParse({ ...validRecord, reason: "x".repeat(2000) }).success).toBe(true);
    expect(updateManualRecordFormSchema.safeParse({ ...validRecord, reason: "x".repeat(2001) }).success).toBe(false);
  });

  it("rejects inverted date ranges and invalid financial inputs", () => {
    expect(manualRecordFormSchema.safeParse({
      ...validRecord,
      week_start_date: "2026-09-21",
      week_end_date: "2026-09-20",
    }).success).toBe(false);
    for (const income of ["", "10.001", "-1.00", "abc"]) {
      expect(manualRecordFormSchema.safeParse({
        ...validRecord,
        details: [{ ...validRecord.details[0], income }],
      }).success, income).toBe(false);
    }
  });

  it("requires the global percentage between 0 and 100 with up to two decimals", () => {
    expect(manualRecordFormSchema.safeParse({ ...validRecord, commission_percentage: undefined }).success).toBe(false);

    for (const percentage of ["0", "6.5", "6.50", "100", "100.00"]) {
      expect(manualRecordFormSchema.safeParse({ ...validRecord, commission_percentage: percentage }).success, percentage).toBe(true);
    }
    for (const percentage of ["", "100.01", "101", "-1", "6.505", "abc"]) {
      expect(manualRecordFormSchema.safeParse({ ...validRecord, commission_percentage: percentage }).success, percentage).toBe(false);
    }
  });

  it("does not keep per-movement commission fields", () => {
    const parsed = manualRecordFormSchema.parse({
      ...validRecord,
      details: [{ ...validRecord.details[0], branch: "Centro", commission: "10.00", commission_percentage: "5.00" }],
    });

    expect(parsed.details[0]).toEqual({ affiliation: "8889067", bank: "LUUM", income: "236741.30" });
  });

  it("accepts week 53 with custom dates without ISO interpretation", () => {
    expect(manualRecordFormSchema.safeParse({
      ...validRecord,
      year: 2025,
      week: 53,
      week_start_date: "2025-09-17",
      week_end_date: "2025-09-25",
    }).success).toBe(true);
  });

  it("requires affiliation and bank on every manual movement", () => {
    const result = manualRecordFormSchema.safeParse({
      ...validRecord,
      details: [{ ...validRecord.details[0], affiliation: "", bank: " " }],
    });

    expect(result.success).toBe(false);
    expect(result.error?.issues.map((issue) => issue.path.join("."))).toEqual(["details.0.affiliation", "details.0.bank"]);
  });
});

describe("records service", () => {
  it("requests filtered list and record detail through the same-origin client", async () => {
    const listResponse = { data: [], links: {}, meta: {} };
    const record = { id: 9, status: "NEEDS_REVIEW" };
    apiClientMock.get
      .mockResolvedValueOnce({ data: listResponse })
      .mockResolvedValueOnce({ data: { data: record } });

    await expect(recordsService.list({ search: "OP-1", year: 2026, page: 2 })).resolves.toEqual(listResponse);
    expect(apiClientMock.get).toHaveBeenNthCalledWith(1, "records", {
      params: { search: "OP-1", year: 2026, page: 2 },
    });

    await expect(recordsService.get(9)).resolves.toEqual(record);
    expect(apiClientMock.get).toHaveBeenNthCalledWith(2, "records/9");
  });

  it("sends manual creation, full replacement and explicit confirmation contracts", async () => {
    const record = { id: 9, status: "NEEDS_REVIEW" };
    apiClientMock.post.mockResolvedValueOnce({ data: { data: record } });
    apiClientMock.put.mockResolvedValueOnce({ data: { data: record } });
    apiClientMock.post.mockResolvedValueOnce({ data: { data: { ...record, status: "CONFIRMED" } } });

    await expect(recordsService.create(validRecord)).resolves.toEqual(record);
    expect(apiClientMock.post).toHaveBeenNthCalledWith(1, "records", validRecord);

    const updateInput = { ...validRecord, reason: "Correction" };
    await expect(recordsService.update(9, updateInput)).resolves.toEqual(record);
    expect(apiClientMock.put).toHaveBeenCalledWith("records/9", updateInput);

    await expect(recordsService.confirm(9)).resolves.toEqual({ ...record, status: "CONFIRMED" });
    expect(apiClientMock.post).toHaveBeenNthCalledWith(2, "records/9/confirm", {});
  });

  it("preserves Laravel validation and domain transition details", async () => {
    apiClientMock.post.mockRejectedValueOnce({
      isAxiosError: true,
      response: {
        status: 422,
        data: { message: "Invalid record", errors: { "details.0.income": ["Required"] } },
      },
    });

    await expect(recordsService.create(validRecord)).rejects.toMatchObject({
      status: 422,
      validationErrors: { "details.0.income": ["Required"] },
    });

    apiClientMock.post.mockRejectedValueOnce({
      isAxiosError: true,
      response: {
        status: 409,
        data: {
          message: "Cannot confirm",
          code: "RECORD_CONFIRMATION_BLOCKED",
          details: { reason: "INVALID_STATE" },
        },
      },
    });

    const confirmation = recordsService.confirm(9);
    await expect(confirmation).rejects.toBeInstanceOf(RecordsApiError);
    await expect(confirmation).rejects.toMatchObject({ status: 409 });
  });

  it("uploads the image with multipart form data", async () => {
    const file = new File(["image-bytes"], "capture.png", { type: "image/png" });
    const record = { id: 11, status: "PENDING" };
    apiClientMock.post.mockResolvedValueOnce({ data: { data: record } });

    await expect(recordsService.createFromImage(file)).resolves.toEqual(record);

    const [url, body] = apiClientMock.post.mock.calls[0];
    expect(url).toBe("records/from-image");
    expect(body).toBeInstanceOf(FormData);
    expect((body as FormData).get("image")).toBe(file);
  });

  it("attaches an image to an existing record as multipart form data", async () => {
    const file = new File(["image-bytes"], "ticket.jpg", { type: "image/jpeg" });
    const image = { id: 5, original_file_name: "ticket.jpg", mime_type: "image/jpeg", file_size: 11, created_at: null };
    apiClientMock.post.mockResolvedValueOnce({ data: { data: image } });

    await expect(recordsService.attachImage(12, file)).resolves.toEqual(image);

    const [url, body] = apiClientMock.post.mock.calls[0];
    expect(url).toBe("records/12/image");
    expect(body).toBeInstanceOf(FormData);
    expect((body as FormData).get("image")).toBe(file);
  });

  it("turns a 422 on image attach into a RecordsApiError", async () => {
    const file = new File(["gif"], "ticket.gif", { type: "image/gif" });
    apiClientMock.post.mockRejectedValueOnce({
      isAxiosError: true,
      response: {
        status: 422,
        data: { message: "The image must be a JPEG, PNG or WebP file.", errors: { image: ["Invalid type"] } },
      },
    });

    const error = await recordsService.attachImage(12, file).catch((caught: unknown) => caught);

    expect(error).toBeInstanceOf(RecordsApiError);
    expect(error).toMatchObject({ status: 422, validationErrors: { image: ["Invalid type"] } });
  });

  it("reports upload progress from 0 to 100 percent", async () => {
    const file = new File(["image-bytes"], "capture.png", { type: "image/png" });
    const onProgress = vi.fn();
    apiClientMock.post.mockImplementationOnce(async (_url, _body, config) => {
      config?.onUploadProgress?.({ loaded: 0, total: 200 } as never);
      config?.onUploadProgress?.({ loaded: 100, total: 200 } as never);
      config?.onUploadProgress?.({ loaded: 200, total: 200 } as never);
      return { data: { data: { id: 11, status: "PENDING" } } };
    });

    await recordsService.createFromImage(file, { onProgress });

    expect(onProgress.mock.calls.map(([percent]) => percent)).toEqual([0, 50, 100]);
  });

  it("uses the file size when the upload event has no total", async () => {
    const file = new File([new Uint8Array(400)], "capture.png", { type: "image/png" });
    const onProgress = vi.fn();
    apiClientMock.post.mockImplementationOnce(async (_url, _body, config) => {
      config?.onUploadProgress?.({ loaded: 100 } as never);
      return { data: { data: { id: 11, status: "PENDING" } } };
    });

    await recordsService.createFromImage(file, { onProgress });

    expect(onProgress).toHaveBeenCalledWith(25);
  });

  it("passes the abort signal to the request so it can be cancelled", async () => {
    const file = new File(["image-bytes"], "capture.png", { type: "image/png" });
    const controller = new AbortController();
    apiClientMock.post.mockImplementationOnce(
      (_url, _body, config) =>
        new Promise((_resolve, reject) => {
          const signal = config?.signal as AbortSignal | undefined;
          signal?.addEventListener("abort", () => reject(new Error("canceled")));
        }),
    );

    const upload = recordsService.createFromImage(file, { signal: controller.signal });
    controller.abort();

    await expect(upload).rejects.toBeInstanceOf(RecordsApiError);
    const [, , config] = apiClientMock.post.mock.calls[0];
    expect(config?.signal).toBe(controller.signal);
  });

  it("sends the physical delete of a record without a body", async () => {
    apiClientMock.delete.mockResolvedValueOnce({ data: null });

    await expect(recordsService.delete(9)).resolves.toBeUndefined();
    expect(apiClientMock.delete).toHaveBeenCalledWith("records/9");
  });

  it("retries AI processing for a record", async () => {
    const record = { id: 9, status: "PROCESSING" };
    apiClientMock.post.mockResolvedValueOnce({ data: { data: record } });

    await expect(recordsService.retryAiProcessing(9)).resolves.toEqual(record);
    expect(apiClientMock.post).toHaveBeenCalledWith("records/9/ai-processing/retry", {});
  });

  it("uses the authorized BFF path for the record image", () => {
    expect(recordsService.imageUrl(9)).toBe("/api/records/9/image");
  });

  it("maps forbidden actions to a permission error", async () => {
    apiClientMock.delete.mockRejectedValueOnce({
      isAxiosError: true,
      response: { status: 403, data: { message: "Forbidden" } },
    });

    await expect(recordsService.delete(9)).rejects.toMatchObject({
      status: 403,
      message: "No tienes permiso para realizar esta acción.",
    });
  });

  it("requests paginated record history through the api client", async () => {
    const historyResponse = {
      data: [
        {
          id: 12,
          field_name: "details[1].income",
          previous_value: "100.00",
          new_value: "120.00",
          reason: "Se corrigió el ingreso",
          created_at: "2026-10-23T18:00:00.000000Z",
          user: { id: 1, name: "Editor", email: "editor@example.com" },
        },
      ],
      links: { first: null, last: null, prev: null, next: null },
      meta: {
        current_page: 1,
        from: 1,
        last_page: 1,
        links: [],
        path: "/api/records/9/history",
        per_page: 20,
        to: 1,
        total: 1,
      },
    };
    apiClientMock.get.mockResolvedValueOnce({ data: historyResponse });

    await expect(recordsService.getHistory(9, { page: 1, per_page: 20 })).resolves.toEqual(historyResponse);
    expect(apiClientMock.get).toHaveBeenCalledWith("records/9/history", {
      params: { page: 1, per_page: 20 },
    });
  });

  it("preserves code and domain details on 422 update without changes", async () => {
    apiClientMock.put.mockRejectedValueOnce({
      isAxiosError: true,
      response: {
        status: 422,
        data: {
          message: "The record cannot be updated without changes.",
          code: "RECORD_UPDATE_NO_CHANGES",
          details: { reason: "NO_CHANGES" },
        },
      },
    });

    const updateInput = { ...validRecord, reason: "Correction" };
    await expect(recordsService.update(9, updateInput)).rejects.toMatchObject({
      status: 422,
      code: "RECORD_UPDATE_NO_CHANGES",
      reason: "NO_CHANGES",
      message: "The record cannot be updated without changes.",
    });
  });
});

describe("record action permissions", () => {
  function record(status: RecordStatus, source: RecordSource = "MANUAL") {
    return { status, source };
  }

  it("lets an editor correct, confirm and delete a record in review", () => {
    expect(getRecordActionPermissions(record("NEEDS_REVIEW"), true)).toEqual({
      canCorrect: true,
      canConfirm: true,
      canDelete: true,
      canRetryAiProcessing: false,
    });
  });

  it("lets an editor retry or delete an IMAGE record in error", () => {
    expect(getRecordActionPermissions(record("ERROR", "IMAGE"), true)).toEqual({
      canCorrect: false,
      canConfirm: false,
      canDelete: true,
      canRetryAiProcessing: true,
    });
  });

  it("does not retry AI for a MANUAL record in error", () => {
    expect(getRecordActionPermissions(record("ERROR", "MANUAL"), true)).toEqual({
      canCorrect: false,
      canConfirm: false,
      canDelete: true,
      canRetryAiProcessing: false,
    });
  });

  it("lets an editor edit a confirmed record to reopen it for review", () => {
    expect(getRecordActionPermissions(record("CONFIRMED"), true)).toEqual({
      canCorrect: true,
      canConfirm: false,
      canDelete: true,
      canRetryAiProcessing: false,
    });
  });

  it.each<RecordStatus>(["PENDING", "PROCESSING", "CANCELED"])(
    "offers no mutations for an editor when the record is %s",
    (status) => {
      expect(getRecordActionPermissions(record(status), true)).toEqual({
        canCorrect: false,
        canConfirm: false,
        canDelete: false,
        canRetryAiProcessing: false,
      });
    },
  );

  it.each<RecordStatus>(["NEEDS_REVIEW", "ERROR", "CONFIRMED"])(
    "offers delete to an editor when the record is %s",
    (status) => {
      expect(getRecordActionPermissions(record(status), true).canDelete).toBe(true);
    },
  );

  it.each<RecordStatus>(["PENDING", "PROCESSING"])(
    "does not offer delete while the record is %s, even to an editor",
    (status) => {
      expect(getRecordActionPermissions(record(status), true).canDelete).toBe(false);
    },
  );

  it("never offers delete to a viewer", () => {
    for (const status of ["PENDING", "PROCESSING", "NEEDS_REVIEW", "ERROR", "CONFIRMED"] as const) {
      expect(getRecordActionPermissions(record(status), false).canDelete).toBe(false);
    }
  });

  it("offers no mutations to a viewer in any state", () => {
    for (const status of ["PENDING", "PROCESSING", "NEEDS_REVIEW", "ERROR", "CONFIRMED", "CANCELED"] as const) {
      expect(getRecordActionPermissions(record(status), false)).toEqual({
        canCorrect: false,
        canConfirm: false,
        canDelete: false,
        canRetryAiProcessing: false,
      });
    }

    expect(getRecordActionPermissions(null, true)).toEqual({
      canCorrect: false,
      canConfirm: false,
      canDelete: false,
      canRetryAiProcessing: false,
    });
  });
});

describe("parseRecordListQuery", () => {
  const parse = (query: string) => parseRecordListQuery(new URLSearchParams(query));
  const filtersOf = (query: string) => parse(query).filters;

  it("reads every filter, the search and the page from the URL", () => {
    expect(parse("status=CONFIRMED&year=2026&month=11")).toEqual({
      filters: { status: "CONFIRMED", year: 2026, month: 11 },
      search: "",
      page: 1,
    });
    expect(parse("company_id=3&week=38&source=MANUAL&search=%20abc%20&page=2")).toEqual({
      filters: { company_id: 3, week: 38, source: "MANUAL" },
      search: "abc",
      page: 2,
    });
  });

  it("drops invalid values without failing", () => {
    expect(filtersOf("status=FOO&month=13")).toEqual({});
    expect(filtersOf("status=confirmed&year=-1&month=0")).toEqual({});
    expect(filtersOf("year=2026.5&month=1e1")).toEqual({});
    expect(filtersOf("year=10000&month=&week=54&source=OTHER&company_id=x")).toEqual({});
    expect(parse("page=0").page).toBe(1);
  });

  it("returns an empty state without search params", () => {
    expect(parseRecordListQuery(null)).toEqual({ filters: {}, search: "", page: 1 });
  });
});

describe("recordListHref", () => {
  it("omits empty values and the first page", () => {
    expect(recordListHref({ filters: {}, search: " ", page: 1 })).toBe("/records");
    expect(recordListHref({ filters: { status: "CANCELED", year: undefined }, search: "", page: 1 })).toBe(
      "/records?status=CANCELED",
    );
  });

  it("round-trips with parseRecordListQuery", () => {
    const state = { filters: { company_id: 3, status: "CONFIRMED" as const, month: 11 }, search: "abc", page: 2 };
    const href = recordListHref(state);

    expect(parseRecordListQuery(new URLSearchParams(href.split("?")[1]))).toEqual(state);
  });
});
