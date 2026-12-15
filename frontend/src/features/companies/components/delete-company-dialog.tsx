"use client";

import { CircleAlert, TriangleAlert } from "lucide-react";
import { useId, useRef, useState, type RefObject } from "react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Sheet, SheetContent } from "@/components/ui/sheet";
import { useIsMobile } from "@/hooks/use-mobile";
import { cn } from "@/lib/utils";
import { useCompanyDeletionImpact, useDeleteCompany } from "../hooks/use-companies";
import { getDeletionImpactLines, isDeleteConfirmationMatch } from "../utils";
import { CompaniesApiError, type Company } from "../types";

type DeleteCompanyDialogProps = {
  company: Company | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Called after the company is gone. The screen closes the dialog and refreshes its list. */
  onDeleted: (company: Company) => void;
  /** Button that opened the dialog; focus returns to it on close. */
  openerRef: RefObject<HTMLElement | null>;
};

/**
 * Irreversible deletion. It shows what will be removed and requires typing the exact company
 * name. The backend enforces the same rule with `confirm_name`.
 */
export function DeleteCompanyDialog({ company, open, onOpenChange, onDeleted, openerRef }: DeleteCompanyDialogProps) {
  const isMobile = useIsMobile();
  const inputRef = useRef<HTMLInputElement | null>(null);
  const deleteCompany = useDeleteCompany();
  const isSubmitting = deleteCompany.isPending;

  // The mutation lives here so closing is blocked while the request is pending.
  function handleOpenChange(next: boolean) {
    if (!next && isSubmitting) return;
    onOpenChange(next);
  }

  if (!company) return null;

  const currentCompany = company;

  async function confirmDelete(confirmName: string) {
    await deleteCompany.mutateAsync({ id: currentCompany.id, confirmName });
    onDeleted(currentCompany);
  }

  const content = (
    <DeleteCompanyContent
      company={currentCompany}
      inputRef={inputRef}
      isSubmitting={isSubmitting}
      onCancel={() => handleOpenChange(false)}
      onConfirm={confirmDelete}
    />
  );

  if (isMobile) {
    return (
      <Sheet disablePointerDismissal={isSubmitting} onOpenChange={handleOpenChange} open={open}>
        <SheetContent
          className="gap-5 rounded-t-xl px-5 pt-3 pb-[calc(1.5rem+env(safe-area-inset-bottom))]"
          finalFocus={openerRef}
          initialFocus={inputRef}
          showCloseButton={false}
          side="bottom"
        >
          <span aria-hidden="true" className="h-1 w-10 self-center rounded-full bg-border" />
          {content}
        </SheetContent>
      </Sheet>
    );
  }

  return (
    <Dialog disablePointerDismissal={isSubmitting} onOpenChange={handleOpenChange} open={open}>
      <DialogContent
        className="max-w-[calc(100%-2rem)] gap-5 rounded-xl p-6 sm:max-w-[480px]"
        finalFocus={openerRef}
        initialFocus={inputRef}
        showCloseButton={false}
      >
        {content}
      </DialogContent>
    </Dialog>
  );
}

/**
 * Dialog body. It mounts only while the dialog is open, so the impact query and the typed
 * confirmation restart on every opening.
 */
export function DeleteCompanyContent({
  company,
  inputRef,
  isSubmitting,
  onCancel,
  onConfirm,
}: {
  company: Company;
  inputRef: RefObject<HTMLInputElement | null>;
  isSubmitting: boolean;
  onCancel: () => void;
  onConfirm: (confirmName: string) => Promise<void>;
}) {
  const inputId = useId();
  const errorId = useId();
  const [typed, setTyped] = useState("");
  const [formError, setFormError] = useState<string | null>(null);
  // Once the deletion starts, the impact query is disabled: refetching it would ask for a
  // company that is already gone (404). It stays disabled until a failed attempt re-enables it.
  const [deleteStarted, setDeleteStarted] = useState(false);
  const impactQuery = useCompanyDeletionImpact(company.id, !deleteStarted);
  const impact = impactQuery.data;
  const matches = isDeleteConfirmationMatch(typed, company.name);
  const canDelete = matches && impact !== undefined && !isSubmitting;

  async function handleDelete() {
    if (!canDelete) return;
    setFormError(null);
    setDeleteStarted(true);

    try {
      await onConfirm(typed.trim());
    } catch (error) {
      setDeleteStarted(false);
      setFormError(
        error instanceof CompaniesApiError
          ? error.message
          : "No se pudo eliminar la empresa. Inténtalo nuevamente.",
      );
    }
  }

  return (
    <form
      className="flex flex-col gap-5"
      onSubmit={(event) => {
        event.preventDefault();
        void handleDelete();
      }}
    >
      <div className="flex flex-col gap-1">
        <DialogTitle className="text-xl leading-7 font-bold tracking-[-0.01em]">Eliminar empresa</DialogTitle>
        <DialogDescription className="text-sm text-muted-foreground">
          Se eliminará <strong className="font-semibold text-foreground">{company.name}</strong> y todo lo que depende de
          ella.
        </DialogDescription>
      </div>

      <section aria-label="Qué se eliminará" className="flex flex-col gap-2 rounded-md bg-muted px-4 py-3">
        {impactQuery.isPending && (
          <p className="text-sm text-muted-foreground" role="status">
            Calculando lo que se eliminará…
          </p>
        )}
        {impactQuery.isError && (
          <div className="flex items-center justify-between gap-3 text-sm text-status-error" role="alert">
            <span className="flex items-center gap-1.5">
              <CircleAlert aria-hidden="true" className="size-4 shrink-0" />
              No se pudo calcular el impacto.
            </span>
            <Button onClick={() => void impactQuery.refetch()} size="sm" type="button" variant="outline">
              Reintentar
            </Button>
          </div>
        )}
        {impact && (
          <>
            <p className="text-sm font-semibold text-foreground">Se eliminarán:</p>
            <ul className="flex list-disc flex-col gap-1 pl-5 text-sm text-foreground">
              {getDeletionImpactLines(impact).map((line) => (
                <li key={line}>{line}</li>
              ))}
            </ul>
          </>
        )}
      </section>

      <p className="flex items-start gap-2 text-sm font-medium text-status-error">
        <TriangleAlert aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
        Esta acción no se puede deshacer.
      </p>

      <div className="flex flex-col gap-1.5">
        <label className="text-xs leading-4 font-semibold text-muted-foreground" htmlFor={inputId}>
          Escribe <span className="text-foreground">{company.name}</span> para confirmar
        </label>
        <Input
          aria-describedby={formError ? errorId : undefined}
          autoCapitalize="off"
          autoComplete="off"
          className={cn("h-11 rounded-md border-input bg-card px-4")}
          disabled={isSubmitting}
          id={inputId}
          onChange={(event) => {
            setTyped(event.target.value);
            setFormError(null);
          }}
          ref={inputRef}
          spellCheck={false}
          type="text"
          value={typed}
        />
      </div>

      {formError && (
        <p className="text-sm font-medium text-status-error" id={errorId} role="alert">
          {formError}
        </p>
      )}

      <div className="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
        <Button disabled={isSubmitting} onClick={onCancel} type="button" variant="outline">
          Cancelar
        </Button>
        <Button disabled={!canDelete} type="submit" variant="destructive">
          {isSubmitting ? "Eliminando…" : "Eliminar empresa"}
        </Button>
      </div>
    </form>
  );
}
