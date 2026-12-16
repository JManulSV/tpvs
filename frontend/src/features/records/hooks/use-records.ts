import { queryOptions, useMutation, useQuery, useQueryClient, type QueryClient } from "@tanstack/react-query";
import { reportKeys } from "@/features/reports/hooks/use-reports";
import { recordsService } from "../services/records.service";
import type {
  ManualRecordInput,
  RecordHistoryParams,
  RecordListParams,
  UpdateManualRecordInput,
} from "../types";

const processingPollIntervalMs = 3000;

export const recordKeys = {
  all: ["records"] as const,
  lists: () => [...recordKeys.all, "list"] as const,
  list: (params: RecordListParams) => [...recordKeys.lists(), params] as const,
  details: () => [...recordKeys.all, "detail"] as const,
  detail: (id: number) => [...recordKeys.details(), id] as const,
  histories: (id: number) => [...recordKeys.detail(id), "history"] as const,
  history: (id: number, params: RecordHistoryParams = {}) =>
    [...recordKeys.histories(id), params] as const,
};

export function useRecords(params: RecordListParams = {}) {
  return useQuery({
    queryKey: recordKeys.list(params),
    queryFn: () => recordsService.list(params),
  });
}

/**
 * Options of the record detail query. `enabled: false` stops a screen from observing a
 * record it has just deleted, so dropping its cache does not fetch it again (SPEC 38).
 */
export function recordQueryOptions(id: number, { enabled = true }: { enabled?: boolean } = {}) {
  return queryOptions({
    queryKey: recordKeys.detail(id),
    queryFn: () => recordsService.get(id),
    enabled: enabled && Number.isInteger(id) && id > 0,
    refetchInterval: (query) => {
      const status = query.state.data?.status;
      return status === "PENDING" || status === "PROCESSING" ? processingPollIntervalMs : false;
    },
  });
}

export function useRecord(id: number, options: { enabled?: boolean } = {}) {
  return useQuery(recordQueryOptions(id, options));
}

export function useRecordHistory(id: number, params: RecordHistoryParams = {}) {
  return useQuery({
    queryKey: recordKeys.history(id, params),
    queryFn: () => recordsService.getHistory(id, params),
    enabled: Number.isInteger(id) && id > 0,
  });
}

export function useCreateRecord() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (input: ManualRecordInput) => recordsService.create(input),
    retry: false,
    onSuccess: async (record) => {
      queryClient.setQueryData(recordKeys.detail(record.id), record);
      await queryClient.invalidateQueries({ queryKey: recordKeys.lists() });
    },
  });
}

export function useCreateRecordFromImage() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: ({ file, onProgress, signal }: { file: File; onProgress?: (percent: number) => void; signal?: AbortSignal }) =>
      recordsService.createFromImage(file, { onProgress, signal }),
    retry: false,
    onSuccess: async (record) => {
      queryClient.setQueryData(recordKeys.detail(record.id), record);
      await queryClient.invalidateQueries({ queryKey: recordKeys.lists() });
    },
  });
}

export function useUpdateRecord() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: ({ id, input }: { id: number; input: UpdateManualRecordInput }) =>
      recordsService.update(id, input),
    retry: false,
    onSuccess: async (record) => {
      queryClient.setQueryData(recordKeys.detail(record.id), record);
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: recordKeys.lists() }),
        queryClient.invalidateQueries({ queryKey: recordKeys.histories(record.id) }),
      ]);
    },
  });
}

export function useConfirmRecord() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (id: number) => recordsService.confirm(id),
    retry: false,
    onSuccess: async (record) => {
      queryClient.setQueryData(recordKeys.detail(record.id), record);
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: recordKeys.lists() }),
        queryClient.invalidateQueries({ queryKey: recordKeys.histories(record.id) }),
      ]);
    },
  });
}

export function useDeleteRecord() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (id: number) => recordsService.delete(id),
    retry: false,
    onSuccess: (_result, id) => onRecordDeleted(queryClient, id),
  });
}

/**
 * The record is gone: drop its detail and history. Lists and the dashboard summary
 * (nested under lists) and the reports, which may include a deleted CONFIRMED record, are stale.
 * The screen that deleted it must stop observing it first (`useRecord(id, { enabled: false })`),
 * or the dropped query is fetched again and answers 404.
 */
export async function onRecordDeleted(queryClient: QueryClient, id: number): Promise<void> {
  queryClient.removeQueries({ queryKey: recordKeys.detail(id) });
  await Promise.all([
    queryClient.invalidateQueries({ queryKey: recordKeys.lists() }),
    queryClient.invalidateQueries({ queryKey: reportKeys.all }),
  ]);
}

export function useAttachRecordImage() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: ({ id, file }: { id: number; file: File }) => recordsService.attachImage(id, file),
    retry: false,
    onSuccess: async (_image, { id }) => {
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: recordKeys.detail(id), exact: true }),
        queryClient.invalidateQueries({ queryKey: recordKeys.histories(id) }),
      ]);
    },
  });
}

export function useRetryAiProcessing() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (id: number) => recordsService.retryAiProcessing(id),
    retry: false,
    onSuccess: async (record) => {
      queryClient.setQueryData(recordKeys.detail(record.id), record);
      await queryClient.invalidateQueries({ queryKey: recordKeys.lists() });
    },
  });
}
