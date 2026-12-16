import type { RecordSource, RecordStatus } from "../types";

export type RecordActionPermissions = {
  canCorrect: boolean;
  canConfirm: boolean;
  canDelete: boolean;
  canRetryAiProcessing: boolean;
};

type RecordActionState = {
  source: RecordSource;
  status: RecordStatus;
};

const noActions: RecordActionPermissions = {
  canCorrect: false,
  canConfirm: false,
  canDelete: false,
  canRetryAiProcessing: false,
};

/** Copy for the irreversible delete dialog, shared by the detail screen and the capture status. */
export const deleteRecordCopy = {
  title: "Eliminar registro",
  confirmLabel: "Eliminar registro",
  description:
    "Se borran el registro, su imagen, sus procesamientos, su entrega y su historial. No se puede deshacer.",
} as const;

export function getRecordActionPermissions(
  record: RecordActionState | null,
  canEdit: boolean,
): RecordActionPermissions {
  if (!canEdit || record === null) {
    return noActions;
  }

  const inReview = record.status === "NEEDS_REVIEW";
  const isConfirmed = record.status === "CONFIRMED";
  const inError = record.status === "ERROR";

  return {
    canCorrect: inReview || isConfirmed,
    canConfirm: inReview,
    canDelete: inReview || inError || isConfirmed,
    canRetryAiProcessing: inError && record.source === "IMAGE",
  };
}
