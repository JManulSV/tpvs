import { apiClient } from "@/lib/api-client";
import {
  toCompaniesApiError,
  type CompanyReceiver,
  type CompanyReceiverInput,
  type CompanyReceiverResponse,
  type CompanyReceiversResponse,
} from "../types";

/** SPEC 41. Reads are open to EDITOR and VIEWER; writes are EDITOR only (the backend answers 403 to VIEWER). */
export async function listCompanyReceivers(companyId: number): Promise<CompanyReceiver[]> {
  try {
    const response = await apiClient.get<CompanyReceiversResponse>(
      `companies/${companyId}/receivers`,
    );

    return response.data.data;
  } catch (error) {
    throw toCompaniesApiError(error);
  }
}

export async function createCompanyReceiver(
  companyId: number,
  input: CompanyReceiverInput,
): Promise<CompanyReceiver> {
  try {
    const response = await apiClient.post<CompanyReceiverResponse>(
      `companies/${companyId}/receivers`,
      input,
    );

    return response.data.data;
  } catch (error) {
    throw toCompaniesApiError(error);
  }
}

export async function updateCompanyReceiver(
  companyId: number,
  receiverId: number,
  input: CompanyReceiverInput,
): Promise<CompanyReceiver> {
  try {
    const response = await apiClient.put<CompanyReceiverResponse>(
      `companies/${companyId}/receivers/${receiverId}`,
      input,
    );

    return response.data.data;
  } catch (error) {
    throw toCompaniesApiError(error);
  }
}

/** Deleting a receiver never changes deliveries already saved: they keep a copy of the name. */
export async function deleteCompanyReceiver(
  companyId: number,
  receiverId: number,
): Promise<void> {
  try {
    await apiClient.delete(`companies/${companyId}/receivers/${receiverId}`);
  } catch (error) {
    throw toCompaniesApiError(error);
  }
}
