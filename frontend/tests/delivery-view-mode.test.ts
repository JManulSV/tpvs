import { describe, expect, it } from "vitest";
import { canEditDeliveryScreen } from "@/features/deliveries/utils";

describe("canEditDeliveryScreen", () => {
  it("lets an EDITOR edit without a mode", () => {
    expect(canEditDeliveryScreen("EDITOR", undefined)).toBe(true);
  });

  it("opens the read-only view for an EDITOR with mode=view", () => {
    expect(canEditDeliveryScreen("EDITOR", "view")).toBe(false);
  });

  it("keeps a VIEWER read-only in every mode", () => {
    expect(canEditDeliveryScreen("VIEWER", undefined)).toBe(false);
    expect(canEditDeliveryScreen("VIEWER", "view")).toBe(false);
  });

  it("ignores any mode other than view", () => {
    expect(canEditDeliveryScreen("EDITOR", "otro")).toBe(true);
    expect(canEditDeliveryScreen("EDITOR", ["view"])).toBe(true);
    expect(canEditDeliveryScreen("EDITOR", "")).toBe(true);
  });
});
