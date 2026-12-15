"use client";

import { useId, useState } from "react";
import { Button } from "@/components/ui/button";
import { formatDateTime } from "@/lib/format";
import { useRecordHistory } from "../../hooks/use-records";
import type { RecordHistoryEntry } from "../../types";
import { getHistoryDotClass } from "../../utils/detail";
import {
  HISTORY_VISIBLE_CHANGES,
  historyActionLabel,
  historyEventNewStatus,
  historyFieldLabel,
  historyValue,
  splitHistoryChanges,
} from "../../utils/history";

const PAGE_SIZE = 20;

type HistoryEventViewProps = {
  entry: RecordHistoryEntry;
  isLast: boolean;
  expanded: boolean;
  onToggleExpanded: () => void;
};

/**
 * One event: its action, user, date and reason once, then its field changes.
 * Past HISTORY_VISIBLE_CHANGES changes, the rest sit behind «Ver N más».
 */
export function HistoryEventView({ entry, isLast, expanded, onToggleExpanded }: HistoryEventViewProps) {
  const changesId = useId();
  const { visible, hiddenCount } = splitHistoryChanges(entry.changes, expanded);
  const hasMore = entry.changes.length > HISTORY_VISIBLE_CHANGES;

  return (
    <li className="relative flex gap-3 pb-5 last:pb-0">
      {!isLast && <span aria-hidden="true" className="absolute top-4 bottom-0 left-[5px] w-px bg-border" />}
      <span
        aria-hidden="true"
        className={`relative mt-1 size-3 shrink-0 rounded-full ${getHistoryDotClass(entry.action, historyEventNewStatus(entry))}`}
      />
      <div className="min-w-0 flex-1 space-y-1">
        <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5">
          <p className="text-sm font-semibold">{historyActionLabel(entry.action)}</p>
          <p className="text-xs/4 text-muted-foreground">
            {entry.user.name} · {formatDateTime(entry.created_at)}
          </p>
        </div>
        {entry.reason !== "" && <p className="text-sm text-muted-foreground">Motivo: {entry.reason}</p>}

        {entry.changes.length > 0 && (
          <ul className="space-y-0.5 pt-1" id={changesId}>
            {visible.map((change, index) => (
              <li className="text-sm tabular-nums break-words" key={`${change.field_name}-${index}`}>
                <span className="font-medium">{historyFieldLabel(change.field_name)}:</span>{" "}
                {historyValue(change.field_name, change.previous_value)} →{" "}
                {historyValue(change.field_name, change.new_value)}
              </li>
            ))}
          </ul>
        )}

        {hasMore && (
          <Button
            aria-controls={changesId}
            aria-expanded={expanded}
            className="-ml-2.5 min-h-11 md:min-h-8"
            onClick={onToggleExpanded}
            size="sm"
            type="button"
            variant="ghost"
          >
            {expanded ? "Ver menos" : `Ver ${hiddenCount} más`}
          </Button>
        )}
      </div>
    </li>
  );
}

/** Starts collapsed on every load; the open state is not remembered (SPEC 31). */
function HistoryEvent({ entry, isLast }: { entry: RecordHistoryEntry; isLast: boolean }) {
  const [expanded, setExpanded] = useState(false);

  return (
    <HistoryEventView
      entry={entry}
      expanded={expanded}
      isLast={isLast}
      onToggleExpanded={() => setExpanded((current) => !current)}
    />
  );
}

/**
 * The history card. It starts collapsed: the list is mounted, and so its request is sent,
 * only when the user opens it. Closing it unmounts the list.
 */
export function RecordHistoryPanel({ recordId }: { recordId: number }) {
  const [open, setOpen] = useState(false);
  const panelId = useId();

  return (
    <section aria-labelledby="record-history-heading" className="space-y-4 rounded-lg border bg-card p-5 shadow-card">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="space-y-1">
          <h2 className="text-base/6 font-semibold" id="record-history-heading">Historial de cambios</h2>
          <p className="text-xs/4 text-muted-foreground">Quién cambió qué y por qué. No se puede editar.</p>
        </div>
        <Button
          aria-controls={panelId}
          aria-expanded={open}
          className="min-h-10 md:min-h-9 text-xs"
          onClick={() => setOpen((current) => !current)}
          type="button"
          variant="outline"
        >
          {open ? "Ocultar historial" : "Ver historial"}
        </Button>
      </div>
      <div hidden={!open} id={panelId}>
        {open && <RecordHistoryList recordId={recordId} />}
      </div>
    </section>
  );
}

/** The paginated events. Requests the history on mount. */
export function RecordHistoryList({ recordId }: { recordId: number }) {
  const [page, setPage] = useState(1);
  const historyQuery = useRecordHistory(recordId, { page, per_page: PAGE_SIZE });

  if (historyQuery.isPending) {
    return (
      <p aria-live="polite" className="text-sm text-muted-foreground" role="status">
        Cargando historial…
      </p>
    );
  }

  if (historyQuery.isError) {
    return (
      <div className="space-y-3" role="alert">
        <p className="text-sm text-status-error">{historyQuery.error.message}</p>
        <Button
          className="min-h-11 md:min-h-10"
          onClick={() => void historyQuery.refetch()}
          type="button"
          variant="outline"
        >
          Reintentar
        </Button>
      </div>
    );
  }

  const { data: entries, meta } = historyQuery.data;

  if (entries.length === 0) {
    return <p className="text-sm text-muted-foreground">Sin cambios registrados.</p>;
  }

  return (
    <>
      <ol>
        {entries.map((entry, index) => (
          <HistoryEvent entry={entry} isLast={index === entries.length - 1} key={entry.id} />
        ))}
      </ol>

      {meta.last_page > 1 && (
        <nav aria-label="Paginación del historial" className="flex flex-wrap items-center justify-end gap-3">
          <Button
            className="min-h-11 md:min-h-10"
            disabled={meta.current_page <= 1}
            onClick={() => setPage((current) => Math.max(1, current - 1))}
            type="button"
            variant="outline"
          >
            Anterior
          </Button>
          <span className="text-sm text-muted-foreground">
            Página {meta.current_page} de {meta.last_page}
          </span>
          <Button
            className="min-h-11 md:min-h-10"
            disabled={meta.current_page >= meta.last_page}
            onClick={() => setPage((current) => Math.min(meta.last_page, current + 1))}
            type="button"
            variant="outline"
          >
            Siguiente
          </Button>
        </nav>
      )}
    </>
  );
}
