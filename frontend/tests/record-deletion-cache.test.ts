import { QueryClient, QueryObserver } from "@tanstack/react-query";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { onRecordDeleted, recordKeys, recordQueryOptions } from "@/features/records/hooks/use-records";

const get = vi.fn();

vi.mock("@/features/records/services/records.service", () => ({
  recordsService: { get: (id: number) => get(id) },
}));

const RECORD_ID = 41;

// SPEC 38 checkpoint: deleting a record dropped its cache while the detail screen still
// observed it, so the screen fetched the deleted record again and the browser logged a 404.
describe("record detail cache after deletion", () => {
  let queryClient: QueryClient;
  let unsubscribe: () => void;

  beforeEach(() => {
    get.mockReset();
    get.mockResolvedValue({ id: RECORD_ID, status: "CONFIRMED" });
    queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  });

  afterEach(() => {
    unsubscribe?.();
    queryClient.clear();
  });

  /** A mounted detail screen: the observer fetches the record once. */
  async function mountDetail() {
    const observer = new QueryObserver(queryClient, recordQueryOptions(RECORD_ID));
    unsubscribe = observer.subscribe(() => undefined);
    await vi.waitFor(() => expect(observer.getCurrentResult().isSuccess).toBe(true));
    expect(get).toHaveBeenCalledTimes(1);

    return observer;
  }

  it("does not fetch the deleted record again once the screen stops observing it", async () => {
    const observer = await mountDetail();

    await onRecordDeleted(queryClient, RECORD_ID);
    // The re-render after the delete succeeds: the screen passes enabled: false.
    observer.setOptions(recordQueryOptions(RECORD_ID, { enabled: false }));
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(get).toHaveBeenCalledTimes(1);
    expect(queryClient.getQueryData(recordKeys.detail(RECORD_ID))).toBeUndefined();
  });

  it("fetches the deleted record again if the screen keeps observing it (the 404 in the checkpoint)", async () => {
    const observer = await mountDetail();

    await onRecordDeleted(queryClient, RECORD_ID);
    observer.setOptions(recordQueryOptions(RECORD_ID));
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(get).toHaveBeenCalledTimes(2);
  });

  it("drops the record history together with its detail", async () => {
    queryClient.setQueryData(recordKeys.history(RECORD_ID, { page: 1 }), { data: [] });

    await onRecordDeleted(queryClient, RECORD_ID);

    expect(queryClient.getQueryData(recordKeys.history(RECORD_ID, { page: 1 }))).toBeUndefined();
  });

  it("keeps the query disabled for an invalid id even when enabled", () => {
    expect(recordQueryOptions(0).enabled).toBe(false);
    expect(recordQueryOptions(RECORD_ID).enabled).toBe(true);
    expect(recordQueryOptions(RECORD_ID, { enabled: false }).enabled).toBe(false);
  });
});
