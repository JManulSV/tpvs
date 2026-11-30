"use client";

import { ChevronDown } from "lucide-react";
import { useId, useState } from "react";
import { formatDateTime } from "@/lib/format";
import type { AiProcessingStatus, RecordListItem } from "../../types";

const statusLabels: Record<AiProcessingStatus, string> = {
  PENDING: "En cola",
  PROCESSING: "Procesando",
  NEEDS_REVIEW: "Lista para revisión",
  ERROR: "Con error",
  COMPLETED: "Completada",
};

function Field({ label, value }: { label: string; value: string }) {
  return (
    <div className="space-y-1">
      <dt className="text-xs/4 font-semibold text-muted-foreground">{label}</dt>
      <dd className="text-[13px]/5 font-medium break-words">{value}</dd>
    </div>
  );
}

/** IMAGE records only. Shows the latest extraction, not a list of attempts. Collapsed by default. */
export function RecordProcessingCard({ record }: { record: RecordListItem }) {
  const processing = record.ai_processing;
  const [isExpanded, setIsExpanded] = useState(false);
  const contentId = useId();
  const statusText = processing === null ? "Sin procesamiento" : statusLabels[processing.status];

  return (
    <section aria-labelledby="record-processing-heading" className="rounded-lg border bg-card shadow-card">
      <h2 className="text-base/6 font-semibold" id="record-processing-heading">
        <button
          aria-controls={contentId}
          aria-expanded={isExpanded}
          className="flex w-full items-center justify-between gap-3 rounded-lg p-5 text-left focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
          onClick={() => setIsExpanded((current) => !current)}
          type="button"
        >
          <span className="flex min-w-0 flex-col gap-1">
            <span>Procesamiento automático</span>
            <span className="text-sm/5 font-medium text-muted-foreground">{statusText}</span>
          </span>
          <ChevronDown
            aria-hidden="true"
            className={isExpanded ? "size-4 shrink-0 rotate-180 transition-transform motion-reduce:transition-none" : "size-4 shrink-0 transition-transform motion-reduce:transition-none"}
          />
        </button>
      </h2>

      {isExpanded && (
        <div className="space-y-4 px-5 pb-5" id={contentId}>
          {processing === null ? (
            <p className="text-sm text-muted-foreground">Todavía no hay procesamiento para esta imagen.</p>
          ) : (
            <>
              <dl className="grid grid-cols-2 gap-x-4 gap-y-3">
                <Field label="Estado" value={statusLabels[processing.status]} />
                <Field label="Proveedor" value={processing.provider || "—"} />
                <Field label="Modelo" value={processing.model || "—"} />
                <Field label="Inicio" value={processing.started_at ? formatDateTime(processing.started_at) : "—"} />
                <Field label="Fin" value={processing.completed_at ? formatDateTime(processing.completed_at) : "—"} />
              </dl>

              {processing.issues.length === 0 ? (
                <p className="text-sm text-muted-foreground">La última extracción no tiene observaciones.</p>
              ) : (
                <ul className="space-y-2">
                  {processing.issues.map((issue, index) => (
                    <li className="rounded-md border px-3 py-2 text-sm" key={`${issue.code}-${index}`}>
                      <span className="block font-mono text-xs text-muted-foreground">{issue.code}</span>
                      <span className="block">{issue.message}</span>
                    </li>
                  ))}
                </ul>
              )}
            </>
          )}
        </div>
      )}
    </section>
  );
}
