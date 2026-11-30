"use client";

import { useRouter } from "next/navigation";
import Link from "next/link";
import { useEffect, useState } from "react";
import { Button, buttonVariants } from "@/components/ui/button";
import { useCancelRecord, useRecord, useRetryAiProcessing } from "../../hooks/use-records";
import { getAiReadingView, getReadingRedirectHref } from "../../utils/capture";
import { RecordsApiError } from "../../types";

export function ImageReadingStatus({ recordId }: { recordId: number }) {
  const router = useRouter();
  const recordQuery = useRecord(recordId);
  const cancelRecord = useCancelRecord();
  const retryAiProcessing = useRetryAiProcessing();

  // Client clock for the elapsed time only; nothing is stored in the browser.
  const [startedAt] = useState(() => Date.now());
  const [now, setNow] = useState(() => Date.now());
  const [isCancelOpen, setIsCancelOpen] = useState(false);
  const [cancelReason, setCancelReason] = useState("");
  const [actionError, setActionError] = useState<string | null>(null);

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

  async function handleCancel() {
    const reason = cancelReason.trim();
    if (reason === "") {
      setActionError("El motivo de la cancelación es obligatorio.");
      return;
    }

    setActionError(null);
    cancelRecord.reset();
    try {
      await cancelRecord.mutateAsync({ id: recordId, input: { reason } });
      setIsCancelOpen(false);
      setCancelReason("");
    } catch (error) {
      setActionError(error instanceof RecordsApiError ? error.message : "No se pudo cancelar el registro.");
      if (error instanceof RecordsApiError && error.status === 409) await recordQuery.refetch();
    }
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
            <p>El intento quedó registrado. Puedes reintentar la lectura o cancelar el registro.</p>
          </div>
          <div className="flex flex-wrap justify-end gap-3">
            <Button disabled={retryAiProcessing.isPending} onClick={() => void handleRetry()} type="button" variant="outline">
              Reintentar lectura
            </Button>
            <Button onClick={() => setIsCancelOpen(true)} type="button" variant="outline">Cancelar registro</Button>
          </div>

          {isCancelOpen && (
            <div aria-labelledby="cancel-panel-title" className="space-y-3 rounded-md border p-4" role="region">
              <h3 className="font-semibold" id="cancel-panel-title">Cancelar este registro</h3>
              <p className="text-sm text-muted-foreground">
                Un registro cancelado no cuenta en reportes ni totales. Esta acción queda en el historial.
              </p>
              <label className="block text-sm font-medium" htmlFor="cancel-reason">Motivo</label>
              <input
                className="block w-full rounded-md border bg-background px-3 py-2 text-sm"
                id="cancel-reason"
                onChange={(event) => setCancelReason(event.target.value)}
                required
                type="text"
                value={cancelReason}
              />
              <div className="flex flex-wrap justify-end gap-3">
                <Button onClick={() => setIsCancelOpen(false)} type="button" variant="outline">Volver</Button>
                <Button disabled={cancelRecord.isPending} onClick={() => void handleCancel()} type="button" variant="destructive">
                  Confirmar cancelación
                </Button>
              </div>
            </div>
          )}
        </>
      )}

      {view.step === "canceled" && (
        <div className="space-y-3" role="alert">
          <p className="rounded-md bg-status-canceled-bg px-4 py-3 text-sm text-status-canceled">El registro fue cancelado.</p>
          <Link className={buttonVariants({ variant: "outline" })} href="/records">Ver en registros</Link>
        </div>
      )}

      {actionError && <p className="text-sm text-destructive" role="alert">{actionError}</p>}
    </section>
  );
}
