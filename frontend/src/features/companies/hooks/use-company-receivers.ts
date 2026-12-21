import {
  useMutation,
  useQuery,
  useQueryClient,
} from "@tanstack/react-query";
import {
  createCompanyReceiver,
  deleteCompanyReceiver,
  listCompanyReceivers,
  updateCompanyReceiver,
} from "../services/company-receivers.service";
import type { CompanyReceiverInput } from "../types";

export const companyReceiverKeys = {
  list: (companyId: number) => ["companies", companyId, "receivers"] as const,
};

export function useCompanyReceivers(companyId: number, enabled = true) {
  return useQuery({
    queryKey: companyReceiverKeys.list(companyId),
    queryFn: () => listCompanyReceivers(companyId),
    enabled: enabled && Number.isInteger(companyId) && companyId > 0,
  });
}

export function useCreateCompanyReceiver(companyId: number) {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (input: CompanyReceiverInput) =>
      createCompanyReceiver(companyId, input),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: companyReceiverKeys.list(companyId) });
    },
  });
}

export function useUpdateCompanyReceiver(companyId: number) {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: ({ receiverId, input }: { receiverId: number; input: CompanyReceiverInput }) =>
      updateCompanyReceiver(companyId, receiverId, input),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: companyReceiverKeys.list(companyId) });
    },
  });
}

export function useDeleteCompanyReceiver(companyId: number) {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (receiverId: number) => deleteCompanyReceiver(companyId, receiverId),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: companyReceiverKeys.list(companyId) });
    },
  });
}
