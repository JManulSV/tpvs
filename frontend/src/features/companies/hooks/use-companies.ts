import {
  keepPreviousData,
  useMutation,
  useQuery,
  useQueryClient,
} from "@tanstack/react-query";
import { dashboardKeys } from "@/features/dashboard/hooks/use-dashboard";
import { recordKeys } from "@/features/records/hooks/use-records";
import { reportKeys } from "@/features/reports/hooks/use-reports";
import { companiesService } from "../services/companies.service";
import type { CompanyListParams } from "../types";

export const companyKeys = {
  all: ["companies"] as const,
  lists: () => [...companyKeys.all, "list"] as const,
  list: (params: CompanyListParams) => [...companyKeys.lists(), params] as const,
  details: () => [...companyKeys.all, "detail"] as const,
  detail: (id: number) => [...companyKeys.details(), id] as const,
};

export function useCompanies(params: CompanyListParams = {}) {
  return useQuery({
    queryKey: companyKeys.list(params),
    queryFn: () => companiesService.list(params),
    // Changing page or search keeps the previous list on screen until the new one arrives.
    placeholderData: keepPreviousData,
  });
}

export function useCompany(id: number) {
  return useQuery({
    queryKey: companyKeys.detail(id),
    queryFn: () => companiesService.get(id),
    enabled: Number.isInteger(id) && id > 0,
  });
}

export function useCreateCompany() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (name: string) => companiesService.create(name),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: companyKeys.lists() });
    },
  });
}

export function useUpdateCompany() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: ({ id, name }: { id: number; name: string }) =>
      companiesService.update(id, name),
    onSuccess: async (company) => {
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: companyKeys.lists() }),
        queryClient.invalidateQueries({ queryKey: companyKeys.detail(company.id), exact: true }),
      ]);
    },
  });
}

export function useCompanyDeletionImpact(id: number, enabled: boolean) {
  return useQuery({
    queryKey: [...companyKeys.detail(id), "deletion-impact"] as const,
    queryFn: () => companiesService.getDeletionImpact(id),
    enabled: enabled && Number.isInteger(id) && id > 0,
    // The impact is only a summary: always read the current counts when the dialog opens.
    staleTime: 0,
    gcTime: 0,
  });
}

export function useDeleteCompany() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: ({ id, confirmName }: { id: number; confirmName: string }) =>
      companiesService.delete(id, confirmName),
    onSuccess: async (_result, { id }) => {
      // Deleting a company removes its records, deliveries and reports, so every derived view is stale.
      queryClient.removeQueries({ queryKey: companyKeys.detail(id) });
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: companyKeys.all }),
        queryClient.invalidateQueries({ queryKey: recordKeys.all }),
        queryClient.invalidateQueries({ queryKey: dashboardKeys.summary }),
        queryClient.invalidateQueries({ queryKey: reportKeys.all }),
      ]);
    },
  });
}
