import { apiClient } from "@/lib/api-client";
import {
  toCompaniesApiError,
  type CompanyDeletionImpact,
  type CompanyDeletionImpactResponse,
  type CompanyDetail,
  type CompanyListParams,
  type CompanyListResponse,
  type CompanyResponse,
} from "../types";

export const companiesService = {
  async list(params: CompanyListParams = {}): Promise<CompanyListResponse> {
    try {
      const response = await apiClient.get<CompanyListResponse>("companies", {
        params,
      });

      return response.data;
    } catch (error) {
      throw toCompaniesApiError(error);
    }
  },

  async get(id: number): Promise<CompanyDetail> {
    try {
      const response = await apiClient.get<CompanyResponse>(`companies/${id}`);

      return response.data.data;
    } catch (error) {
      throw toCompaniesApiError(error);
    }
  },

  async create(name: string): Promise<CompanyDetail> {
    try {
      const response = await apiClient.post<CompanyResponse>("companies", {
        name,
      });

      return response.data.data;
    } catch (error) {
      throw toCompaniesApiError(error);
    }
  },

  async update(id: number, name: string): Promise<CompanyDetail> {
    try {
      const response = await apiClient.put<CompanyResponse>(`companies/${id}`, {
        name,
      });

      return response.data.data;
    } catch (error) {
      throw toCompaniesApiError(error);
    }
  },

  async getDeletionImpact(id: number): Promise<CompanyDeletionImpact> {
    try {
      const response = await apiClient.get<CompanyDeletionImpactResponse>(
        `companies/${id}/deletion-impact`,
      );

      return response.data.data;
    } catch (error) {
      throw toCompaniesApiError(error);
    }
  },

  /** Irreversible. The backend requires `confirmName` to equal the stored company name. */
  async delete(id: number, confirmName: string): Promise<void> {
    try {
      await apiClient.delete(`companies/${id}`, {
        data: { confirm_name: confirmName },
      });
    } catch (error) {
      throw toCompaniesApiError(error);
    }
  },
};
