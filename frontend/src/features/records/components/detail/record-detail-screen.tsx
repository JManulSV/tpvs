"use client";

import { useRouter } from "next/navigation";
import { useState } from "react";
import { LoadError } from "@/components/load-error";
import { useResetOnHide } from "@/hooks/use-reset-on-hide";
import { useConfirmRecord, useDeleteRecord, useRecord, useRetryAiProcessing } from "../../hooks/use-records";
import { RecordsApiError, type RecordStatus } from "../../types";
import { deleteRecordCopy, getRecordActionPermissions } from "../../utils/actions";
import { getRecordBanner } from "../../utils/detail";
import { ManualRecordForm } from "../capture/manual-record-form";
import { RecordActionDialog } from "../record-action-dialog";
import { RecordEditor } from "../record-editor";
import { RecordDeliveryCard } from "./record-delivery-card";
import { RecordDetailBanner } from "./record-detail-banner";
import { RecordDetailHeader } from "./record-detail-header";
import { RecordDetailHero } from "./record-detail-hero";
import { RecordDetailSkeleton } from "./record-detail-skeleton";
import { RecordHistoryPanel } from "./record-history-panel";
import { RecordImageCard } from "./record-image-card";
import { RecordMovementsCard } from "./record-movements-card";
import { RecordPeriodCard } from "./record-period-card";
import { RecordProcessingCard } from "./record-processing-card";

export function RecordDetailScreen({ canEdit, recordId }: { canEdit: boolean; recordId: number }) {
  const confirmRecord = useConfirmRecord();
  const deleteRecord = useDeleteRecord();
  // Stop observing a deleted record before its cache is dropped, so it is not fetched again (404).
  const recordQuery = useRecord(recordId, { enabled: !deleteRecord.isSuccess });
  const retryAiProcessing = useRetryAiProcessing();
  const router = useRouter();
  const [isEditing, setIsEditing] = useState(false);
  const [isConfirmOpen, setIsConfirmOpen] = useState(false);
  const [isDeleteOpen, setIsDeleteOpen] = useState(false);
  // Set once the delete succeeds, until the navigation to /records leaves this screen.
  const [isDeleted, setIsDeleted] = useState(false);
  // Status when editing started (for the reopen notice) and unsaved changes (they block confirming).
  const [editStartStatus, setEditStartStatus] = useState<RecordStatus | null>(null);
  const [editDirtyCount, setEditDirtyCount] = useState(0);
  const [reopenNotice, setReopenNotice] = useState(false);
  const [confirmError, setConfirmError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);
  const [retryError, setRetryError] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);
  const record = recordQuery.data;

  // Dialogs and action messages belong to one visit. An edit in progress is a draft and stays.
  useResetOnHide(() => {
    setIsConfirmOpen(false);
    setIsDeleteOpen(false);
    setIsDeleted(false);
    deleteRecord.reset();
    setConfirmError(null);
    setDeleteError(null);
    setRetryError(null);
    setSuccessMessage(null);
    setReopenNotice(false);
  });

  // From the delete's success on: the history panel unmounts too and does not fetch the deleted record.
  if (recordQuery.isPending || isDeleted || deleteRecord.isSuccess) {
    return <RecordDetailSkeleton />;
  }

  if (!record) {
    return (
      <LoadError
        back={{ href: "/records", label: "Volver a registros" }}
        message={recordQuery.error?.message ?? "El registro no está disponible."}
        onRetry={() => void recordQuery.refetch()}
        title="No se pudo cargar el registro"
      />
    );
  }

  const permissions = getRecordActionPermissions(record, canEdit);
  const { canCorrect } = permissions;
  // IMAGE records awaiting review show the extracted data with field chips.
  const usesEditor = record.source === "IMAGE" && record.status === "NEEDS_REVIEW";
  const banner = usesEditor ? null : getRecordBanner(record, canEdit);
  // Side column order: image, delivery, AI processing. DOM order matches the single-column layout.
  const imageCard = record.image !== null ? <RecordImageCard key="image" record={record} /> : null;
  const processingCard = record.source === "IMAGE" ? <RecordProcessingCard key="processing" record={record} /> : null;
  const deliveryCard = <RecordDeliveryCard key="delivery" canEdit={canEdit} record={record} />;
  const sideCards = [imageCard, deliveryCard, processingCard];
  const companyHint = record.company === null
    ? record.ai_processing?.normalized_extraction?.record.company_name?.value ?? null
    : null;

  async function reportActionError(
    error: unknown,
    setError: (message: string | null) => void,
    fallback: string,
  ) {
    if (error instanceof RecordsApiError) {
      setError(error.message);
      if (error.status === 409) {
        await recordQuery.refetch();
      }

      return;
    }

    setError(fallback);
  }

  async function handleConfirm() {
    if (!record) return;
    setConfirmError(null);
    setSuccessMessage(null);
    confirmRecord.reset();

    try {
      await confirmRecord.mutateAsync(record.id);
      setIsConfirmOpen(false);
      setSuccessMessage("El registro se confirmó correctamente.");
    } catch (error) {
      await reportActionError(error, setConfirmError, "No se pudo confirmar el registro.");
    }
  }

  async function handleDelete() {
    if (!record) return;
    setDeleteError(null);
    setSuccessMessage(null);
    deleteRecord.reset();

    try {
      await deleteRecord.mutateAsync(record.id);
      setIsDeleted(true);
      router.replace("/records");
    } catch (error) {
      await reportActionError(error, setDeleteError, "No se pudo eliminar el registro.");
    }
  }

  async function handleRetry() {
    if (!record) return;
    setRetryError(null);
    setSuccessMessage(null);
    retryAiProcessing.reset();

    try {
      await retryAiProcessing.mutateAsync(record.id);
      setSuccessMessage("El procesamiento con IA se reinició. La pantalla se actualizará automáticamente.");
    } catch (error) {
      await reportActionError(error, setRetryError, "No se pudo reintentar el procesamiento con IA.");
    }
  }

  function openConfirmDialog() {
    setConfirmError(null);
    confirmRecord.reset();
    setIsConfirmOpen(true);
  }

  function startEditing() {
    setEditStartStatus(record?.status ?? null);
    setIsEditing(true);
  }

  function cancelEditing() {
    setEditDirtyCount(0);
    setIsEditing(false);
  }

  function finishEditing() {
    // Saving an edit moves a CONFIRMED record back to NEEDS_REVIEW; say so once.
    if (editStartStatus === "CONFIRMED") setReopenNotice(true);
    setEditStartStatus(null);
    setEditDirtyCount(0);
    setIsEditing(false);
  }

  function closeDeleteDialog() {
    setIsDeleteOpen(false);
    setDeleteError(null);
  }

  function openDeleteDialog() {
    setDeleteError(null);
    deleteRecord.reset();
    setIsDeleteOpen(true);
  }

  return (
    <section aria-labelledby="record-detail-heading" className="flex flex-col gap-4 md:gap-6">
      <RecordDetailHeader
        isRetrying={retryAiProcessing.isPending}
        confirmBlocked={isEditing && editDirtyCount > 0}
        onConfirm={openConfirmDialog}
        onDelete={openDeleteDialog}
        onEdit={startEditing}
        onRetry={() => void handleRetry()}
        permissions={permissions}
        record={record}
      />

      {banner !== null && <RecordDetailBanner banner={banner} />}
      {successMessage && <RecordDetailBanner banner={{ tone: "info", title: successMessage, text: null }} />}
      {retryError && <RecordDetailBanner banner={{ tone: "error", title: retryError, text: null }} />}
      {reopenNotice && record.status === "NEEDS_REVIEW" && (
        <RecordDetailBanner
          banner={{
            tone: "review",
            title: "Este registro se reabrió para corregirlo.",
            text: "Mientras esté Por revisar no cuenta en los reportes. Al confirmarlo vuelve a incluirse.",
          }}
        />
      )}

      <div className="@container">
        <div className="flex flex-col gap-4 @[60rem]:grid @[60rem]:grid-cols-[minmax(0,1fr)_340px] @[60rem]:items-start @[60rem]:gap-6">
          {isEditing && canCorrect ? (
            <div className="@[60rem]:col-start-1 @[60rem]:row-span-3 @[60rem]:row-start-1">
              <ManualRecordForm
                mode="edit"
                onCancelEdit={cancelEditing}
                onDirtyChange={setEditDirtyCount}
                onEditComplete={finishEditing}
                record={record}
              />
            </div>
          ) : usesEditor ? (
            <div className="@[60rem]:col-start-1 @[60rem]:row-span-3 @[60rem]:row-start-1">
              <RecordEditor canEdit={canEdit} record={record} />
            </div>
          ) : (
            <>
              <div className="@[60rem]:col-start-1 @[60rem]:row-start-1">
                <RecordDetailHero record={record} />
              </div>
              <div className="@[60rem]:col-start-1 @[60rem]:row-start-2">
                <RecordPeriodCard companyHint={companyHint} record={record} />
              </div>
              <div className="@[60rem]:col-start-1 @[60rem]:row-start-3">
                <RecordMovementsCard record={record} />
              </div>
            </>
          )}
          <div className="flex flex-col gap-4 @[60rem]:col-start-2 @[60rem]:row-span-4 @[60rem]:row-start-1 @[60rem]:gap-6">
            {sideCards}
          </div>
          <div className="@[60rem]:col-start-1 @[60rem]:row-start-4">
            <RecordHistoryPanel recordId={record.id} />
          </div>
        </div>
      </div>

      {isDeleteOpen && (
        <RecordActionDialog
          confirmLabel={deleteRecordCopy.confirmLabel}
          description={deleteRecordCopy.description}
          destructive
          error={deleteError}
          isPending={deleteRecord.isPending}
          onClose={closeDeleteDialog}
          onConfirm={() => void handleDelete()}
          title={deleteRecordCopy.title}
        />
      )}

      {isConfirmOpen && (
        <RecordActionDialog
          confirmLabel="Confirmar registro"
          description="¿Confirmas que revisaste este registro y que los datos son correctos? La confirmación no modifica empresa, periodo ni movimientos."
          error={confirmError}
          isPending={confirmRecord.isPending}
          onClose={() => setIsConfirmOpen(false)}
          onConfirm={() => void handleConfirm()}
          title="Confirmar registro"
        />
      )}
    </section>
  );
}
