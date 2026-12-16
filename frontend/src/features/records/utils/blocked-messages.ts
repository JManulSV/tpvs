/**
 * Spanish text shown when Laravel blocks a record action with `409`.
 *
 * The backend message is technical (English, pinned by PHP tests) and is never
 * shown to the user. The text is chosen by the stable `code` and
 * `details.reason`; Laravel still decides whether the action is allowed.
 */
const BLOCKED_MESSAGES: Readonly<Record<string, string>> = {
  "RECORD_CONFIRMATION_BLOCKED:INVALID_STATE": "El registro no se puede confirmar en su estado actual.",
  "RECORD_CONFIRMATION_BLOCKED:BUSINESS_VALIDATION_FAILED":
    "El registro no se puede confirmar hasta que sus datos de negocio sean válidos.",
  "RECORD_UPDATE_BLOCKED:INVALID_STATE": "El registro no se puede modificar en su estado actual.",
  "RECORD_DELETION_BLOCKED:INVALID_STATE": "El registro no se puede eliminar en su estado actual.",
};

const GENERIC_BLOCKED_MESSAGE = "El registro ya no se encuentra en un estado que permita esta acción.";

export function getRecordBlockedMessage(code: string | null, reason: string | null): string {
  if (code === null || reason === null) {
    return GENERIC_BLOCKED_MESSAGE;
  }

  return BLOCKED_MESSAGES[`${code}:${reason}`] ?? GENERIC_BLOCKED_MESSAGE;
}
