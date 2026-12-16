"use client";

import { useRouter } from "next/navigation";
import Link from "next/link";
import { useEffect, useState } from "react";
import { Button, buttonVariants } from "@/components/ui/button";
import { useDeleteRecord, useRecord, useRetryAiProcessing } from "../../hooks/use-records";
import { getAiReadingView, getReadingRedirectHref } from "../../utils/capture";
import { deleteRecordCopy } from "../../utils/actions";
import { RecordsApiError } from "../../types";
import { RecordActionDialog } from "../record-action-dialog";

export function ImageReadingStatus({ recordId }: { recordId: number }) {
  const router = useRouter();
  const recordQuery = useRecord(recordId);
  const deleteRecord = useDeleteRecord();
  const retryAiProcessing = useRetryAiProcessing();

  // Client clock for the elapsed time only; nothing is stored in the browser.
  const [startedAt] = useState(() => Date.now());
  const [now, setNow] = useState(() => Date.now());
  const [isDeleteOpen, setIsDeleteOpen] = useState(false);
  const [actionError, setActionError] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(timer);
  }, []);

  const record = recordQuery.data;
  const redirectHref = record ? getReadingRedirectHref(record.status, recordId) : null;

  // replace (not push) so «Atrás» from the record does not return to this stale screen.
  useEffect(() => {
    if (redirectHref !== null) router.replace(redirectHref);
  }, [redirectHref, router]);

  if (!record) {
    return <p className="text-sm text-muted-foreground" role="status">Cargando el estado de la lectura…</p>;
  }

  const view = getAiReadingView(record.status, now - startedAt);

  async function handleRetry() {
    setActionError(null);
    retryAiProcessing.reset();
    try {
      await retryAiProcessing.mutateAsync(recordId);
    } catch (error) {
      setActionError(error instanceof RecordsApiError ? error.message : "No se pudo reintentar la lectura.");
      if (error instanceof RecordsApiError && error.status === 409) await recordQuery.refetch();
    }
  }

  async function handleDelete() {
    setDeleteError(null);
    deleteRecord.reset();
    try {
      await deleteRecord.mutateAsync(recordId);
      // The record is gone; the list is where the Editor goes next.
      router.replace("/records");
    } catch (error) {
      setDeleteError(error instanceof RecordsApiError ? error.message : "No se pudo eliminar el registro.");
      if (error instanceof RecordsApiError && error.status === 409) await recordQuery.refetch();
    }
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
    <section aria-labelledby="image-reading-heading" className="space-y-4 rounded-lg border bg-card p-5 shadow-card">
      <h2 className="text-base/6 font-semibold" id="image-reading-heading">Imagen del proveedor</h2>

      {view.step === "queued" && (
        <div aria-live="polite" className="flex items-center gap-3 text-sm" role="status">
          <span aria-hidden className="inline-block size-2.5 rounded-full bg-status-pending" />
          Imagen subida: el registro está en cola.
        </div>
      )}

      {view.step === "reading" && (
        <div aria-live="polite" className="flex items-center gap-3 text-sm" role="status">
          <span aria-hidden className="inline-block size-3 animate-spin rounded-full border-2 border-primary border-t-transparent" />
          La IA está leyendo la imagen. <span className="tabular-nums text-muted-foreground">{view.elapsedLabel}</span>
        </div>
      )}

      {view.slow && (
        <p className="rounded-lg bg-accent px-4 py-3 text-[13px]/5 text-accent-foreground" role="note">
          Tarda más de lo normal. Puedes salir: el registro sigue procesándose y aparece en Registros.
        </p>
      )}

      {(view.step === "queued" || view.step === "reading") && (
        <Link className={buttonVariants({ variant: "outline" })} href="/records">Seguir en segundo plano</Link>
      )}

      {view.step === "ready" && (
        <p aria-live="polite" className="text-sm text-muted-foreground" role="status">
          Lectura terminada. Abriendo el registro para revisarlo…
        </p>
      )}

      {view.step === "error" && (
        <>
          <div className="space-y-1 rounded-md bg-status-error-bg px-4 py-3 text-sm text-status-error" role="alert">
            <p className="font-semibold">No se pudo leer la imagen.</p>
            <p>El intento quedó registrado. Puedes reintentar la lectura o eliminar el registro.</p>
          </div>
          <div className="flex flex-wrap justify-end gap-3">
            <Button disabled={retryAiProcessing.isPending} onClick={() => void handleRetry()} type="button" variant="outline">
              Reintentar lectura
            </Button>
            <Button onClick={openDeleteDialog} type="button" variant="outline">Eliminar registro</Button>
          </div>
        </>
      )}

      {view.step === "canceled" && (
        <div className="space-y-3" role="alert">
          <p className="rounded-md bg-status-canceled-bg px-4 py-3 text-sm text-status-canceled">El registro fue cancelado.</p>
          <Link className={buttonVariants({ variant: "outline" })} href="/records">Ver en registros</Link>
        </div>
      )}

      {actionError && <p className="text-sm text-destructive" role="alert">{actionError}</p>}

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
    </section>
  );
}
