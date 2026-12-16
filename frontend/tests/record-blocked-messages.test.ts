import { describe, expect, it } from "vitest";
import { getRecordBlockedMessage } from "@/features/records/utils/blocked-messages";
import { RecordsApiError, toRecordsApiError } from "@/features/records/types";

function blockedError(code: string, reason: string, message = "The record cannot be changed.") {
  return {
    isAxiosError: true,
    response: {
      status: 409,
      data: { message, code, details: { reason } },
    },
  };
}

describe("getRecordBlockedMessage", () => {
  it("shows Spanish text for each known confirmation, update and deletion block", () => {
    expect(getRecordBlockedMessage("RECORD_CONFIRMATION_BLOCKED", "BUSINESS_VALIDATION_FAILED")).toBe(
      "El registro no se puede confirmar hasta que sus datos de negocio sean válidos.",
    );
    expect(getRecordBlockedMessage("RECORD_CONFIRMATION_BLOCKED", "INVALID_STATE")).toBe(
      "El registro no se puede confirmar en su estado actual.",
    );
    expect(getRecordBlockedMessage("RECORD_UPDATE_BLOCKED", "INVALID_STATE")).toBe(
      "El registro no se puede modificar en su estado actual.",
    );
    expect(getRecordBlockedMessage("RECORD_DELETION_BLOCKED", "INVALID_STATE")).toBe(
      "El registro no se puede eliminar en su estado actual.",
    );
  });

  it("falls back to a generic Spanish message for unknown codes or missing reasons", () => {
    const generic = "El registro ya no se encuentra en un estado que permita esta acción.";

    expect(getRecordBlockedMessage("RECORD_CONFIRMATION_BLOCKED", "SOMETHING_NEW")).toBe(generic);
    expect(getRecordBlockedMessage("UNKNOWN_CODE", "INVALID_STATE")).toBe(generic);
    expect(getRecordBlockedMessage(null, null)).toBe(generic);
  });
});

describe("toRecordsApiError on 409", () => {
  it("never shows the English backend message to the user", () => {
    const error = toRecordsApiError(
      blockedError("RECORD_CONFIRMATION_BLOCKED", "BUSINESS_VALIDATION_FAILED", "The image record cannot be confirmed until its business data is valid."),
    );

    expect(error).toBeInstanceOf(RecordsApiError);
    expect(error.status).toBe(409);
    expect(error.code).toBe("RECORD_CONFIRMATION_BLOCKED");
    expect(error.reason).toBe("BUSINESS_VALIDATION_FAILED");
    expect(error.message).toBe("El registro no se puede confirmar hasta que sus datos de negocio sean válidos.");
    expect(error.message).not.toContain("cannot");
  });

  it("uses the generic Spanish text when the backend sends a code the UI does not know", () => {
    const error = toRecordsApiError(blockedError("RECORD_FUTURE_BLOCKED", "INVALID_STATE", "Something in English."));

    expect(error.message).toBe("El registro ya no se encuentra en un estado que permita esta acción.");
  });
});
