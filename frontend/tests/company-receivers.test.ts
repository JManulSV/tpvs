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
import { companyReceiverFormSchema } from "@/features/companies/schemas/company-receiver.schema";
import {
  createCompanyReceiver,
  deleteCompanyReceiver,
  listCompanyReceivers,
  updateCompanyReceiver,
} from "@/features/companies/services/company-receivers.service";
import { companyReceiverKeys } from "@/features/companies/hooks/use-company-receivers";
import { CompaniesApiError } from "@/features/companies/types";

const apiClientMock = vi.mocked(apiClient);

const receiver = {
  id: 3,
  company_id: 7,
  name: "Ana López",
  is_default: true,
  created_at: "2026-12-18T17:04:11.000000Z",
};

afterEach(() => {
  vi.resetAllMocks();
});

describe("company receiver form schema", () => {
  it("trims a valid name and rejects empty or overlong names", () => {
    expect(companyReceiverFormSchema.parse({ name: "  Ana López  " })).toEqual({
      name: "Ana López",
    });
    expect(companyReceiverFormSchema.safeParse({ name: "   " }).success).toBe(false);
    expect(companyReceiverFormSchema.safeParse({ name: "a".repeat(256) }).success).toBe(false);
  });

  it("uses the Spanish messages", () => {
    const empty = companyReceiverFormSchema.safeParse({ name: " " });
    const overlong = companyReceiverFormSchema.safeParse({ name: "a".repeat(256) });

    expect(empty.error?.issues[0]?.message).toBe("Escribe el nombre de la persona.");
    expect(overlong.error?.issues[0]?.message).toBe(
      "El nombre no puede superar los 255 caracteres.",
    );
  });
});

describe("company receivers service", () => {
  it("lists the receivers of a company", async () => {
    apiClientMock.get.mockResolvedValueOnce({ data: { data: [receiver] } });

    await expect(listCompanyReceivers(7)).resolves.toEqual([receiver]);
    expect(apiClientMock.get).toHaveBeenCalledWith("companies/7/receivers");
  });

  it("creates a receiver and returns the created row", async () => {
    apiClientMock.post.mockResolvedValueOnce({ status: 201, data: { data: receiver } });

    await expect(
      createCompanyReceiver(7, { name: "Ana López", is_default: false }),
    ).resolves.toEqual(receiver);
    expect(apiClientMock.post).toHaveBeenCalledWith("companies/7/receivers", {
      name: "Ana López",
      is_default: false,
    });
  });

  it("updates a receiver with its name and default flag", async () => {
    apiClientMock.put.mockResolvedValueOnce({ data: { data: { ...receiver, is_default: true } } });

    await expect(
      updateCompanyReceiver(7, 3, { name: "Ana López", is_default: true }),
    ).resolves.toEqual({ ...receiver, is_default: true });
    expect(apiClientMock.put).toHaveBeenCalledWith("companies/7/receivers/3", {
      name: "Ana López",
      is_default: true,
    });
  });

  it("deletes a receiver without a body", async () => {
    apiClientMock.delete.mockResolvedValueOnce({ status: 204, data: "" });

    await expect(deleteCompanyReceiver(7, 3)).resolves.toBeUndefined();
    expect(apiClientMock.delete).toHaveBeenCalledWith("companies/7/receivers/3");
  });

  it("maps a duplicate name (422) to the field error", async () => {
    apiClientMock.post.mockRejectedValueOnce({
      isAxiosError: true,
      response: {
        status: 422,
        data: {
          message: "The given data was invalid.",
          errors: { name: ["A receiver with this name already exists for this company."] },
        },
      },
    });

    const error = await createCompanyReceiver(7, { name: "ana" }).catch((caught: unknown) => caught);

    expect(error).toBeInstanceOf(CompaniesApiError);
    expect((error as CompaniesApiError).status).toBe(422);
    expect((error as CompaniesApiError).validationErrors).toEqual({
      name: ["A receiver with this name already exists for this company."],
    });
  });

  it("maps a forbidden write (403) to a permission message", async () => {
    apiClientMock.delete.mockRejectedValueOnce({
      isAxiosError: true,
      response: { status: 403, data: {} },
    });

    await expect(deleteCompanyReceiver(7, 3)).rejects.toMatchObject({
      status: 403,
      message: "No tienes permiso para realizar esta acción.",
    });
  });
});

describe("company receiver query keys", () => {
  it("nests the receivers under the company key so company invalidations reach them", () => {
    expect(companyReceiverKeys.list(7)).toEqual(["companies", 7, "receivers"]);
  });
});
