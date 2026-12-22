"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { CircleAlert, Pencil, Star, Trash2 } from "lucide-react";
import { useEffect, useId, useRef, useState, type RefObject } from "react";
import { useForm } from "react-hook-form";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Sheet, SheetContent } from "@/components/ui/sheet";
import { useIsMobile } from "@/hooks/use-mobile";
import {
  useCompanyReceivers,
  useCreateCompanyReceiver,
  useDeleteCompanyReceiver,
  useUpdateCompanyReceiver,
} from "../hooks/use-company-receivers";
import { companyReceiverFormSchema, type CompanyReceiverFormValues } from "../schemas/company-receiver.schema";
import { CompaniesApiError, type Company, type CompanyReceiver } from "../types";

type CompanyReceiversDialogProps = {
  company: Company | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Button that opened the dialog; focus returns to it on close. */
  openerRef: RefObject<HTMLElement | null>;
};

/**
 * People who receive deliveries for one company (SPEC 41). Only `EDITOR` can open it: the
 * screen does not render the menu entry for other roles. Closing is blocked while a request is pending.
 */
export function CompanyReceiversDialog({ company, open, onOpenChange, openerRef }: CompanyReceiversDialogProps) {
  const isMobile = useIsMobile();
  const inputRef = useRef<HTMLInputElement | null>(null);
  const [isBusy, setIsBusy] = useState(false);

  function handleOpenChange(next: boolean) {
    if (!next && isBusy) return;
    onOpenChange(next);
  }

  if (!company) return null;

  const currentCompany = company;
  const content = (
    <CompanyReceiversContent
      company={currentCompany}
      inputRef={inputRef}
      onBusyChange={setIsBusy}
      onClose={() => handleOpenChange(false)}
    />
  );

  if (isMobile) {
    return (
      <Sheet disablePointerDismissal={isBusy} onOpenChange={handleOpenChange} open={open}>
        <SheetContent
          className="max-h-[90dvh] gap-5 overflow-y-auto rounded-t-xl px-5 pt-3 pb-[calc(1.5rem+env(safe-area-inset-bottom))]"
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
    <Dialog disablePointerDismissal={isBusy} onOpenChange={handleOpenChange} open={open}>
      <DialogContent
        className="max-h-[90dvh] max-w-[calc(100%-2rem)] gap-5 overflow-y-auto rounded-xl p-6 sm:max-w-[520px]"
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
 * Dialog body. It mounts only while the dialog is open, so the inline edit and delete
 * confirmation start closed on every opening.
 */
export function CompanyReceiversContent({
  company,
  inputRef,
  onBusyChange,
  onClose,
}: {
  company: Company;
  inputRef: RefObject<HTMLInputElement | null>;
  onBusyChange?: (busy: boolean) => void;
  onClose: () => void;
}) {
  const receiversQuery = useCompanyReceivers(company.id);
  const createReceiver = useCreateCompanyReceiver(company.id);
  const updateReceiver = useUpdateCompanyReceiver(company.id);
  const deleteReceiver = useDeleteCompanyReceiver(company.id);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null);
  const [actionError, setActionError] = useState<string | null>(null);
  const isBusy = createReceiver.isPending || updateReceiver.isPending || deleteReceiver.isPending;
  const receivers = receiversQuery.data ?? [];
  const listId = useId();

  useEffect(() => {
    onBusyChange?.(isBusy);
  }, [isBusy, onBusyChange]);

  async function saveNew(name: string) {
    setActionError(null);
    await createReceiver.mutateAsync({ name });
  }

  async function saveEdit(receiver: CompanyReceiver, name: string) {
    setActionError(null);
    // A rename keeps the current default: the backend leaves is_default alone when it is omitted.
    await updateReceiver.mutateAsync({ receiverId: receiver.id, input: { name } });
    setEditingId(null);
  }

  async function markDefault(receiver: CompanyReceiver, isDefault: boolean) {
    setActionError(null);

    try {
      await updateReceiver.mutateAsync({
        receiverId: receiver.id,
        input: { name: receiver.name, is_default: isDefault },
      });
    } catch (error) {
      setActionError(errorMessage(error));
    }
  }

  async function confirmDelete(receiver: CompanyReceiver) {
    setActionError(null);

    try {
      await deleteReceiver.mutateAsync(receiver.id);
      setDeletingId(null);
    } catch (error) {
      setActionError(errorMessage(error));
    }
  }

  return (
    <div className="flex flex-col gap-5">
      <div className="flex flex-col gap-1">
        <DialogTitle className="text-xl leading-7 font-bold tracking-[-0.01em]">Personas que reciben</DialogTitle>
        <DialogDescription className="text-sm text-muted-foreground">
          Aparecen al elegir «Recibe» en las entregas de <strong className="font-semibold text-foreground">{company.name}</strong>.
          Cambiar o eliminar una persona no modifica las entregas ya guardadas.
        </DialogDescription>
      </div>

      <section aria-label="Agregar persona" className="flex flex-col gap-2">
        <p className="text-xs leading-4 font-semibold text-muted-foreground">Agregar persona</p>
        <ReceiverNameForm
          inputRef={inputRef}
          onSave={saveNew}
          submitLabel="Agregar"
          submittingLabel="Agregando…"
          fallbackError="No se pudo agregar la persona. Inténtalo nuevamente."
        />
      </section>

      {actionError && (
        <p className="flex items-center gap-1.5 text-sm font-medium text-status-error" role="alert">
          <CircleAlert aria-hidden="true" className="size-4 shrink-0" />
          {actionError}
        </p>
      )}

      <section aria-labelledby={listId} className="flex flex-col gap-2">
        <h3 className="text-xs leading-4 font-semibold text-muted-foreground" id={listId}>
          Lista de la empresa
        </h3>

        {receiversQuery.isPending && (
          <p className="text-sm text-muted-foreground" role="status">
            Cargando personas…
          </p>
        )}

        {receiversQuery.isError && (
          <div className="flex items-center justify-between gap-3 text-sm text-status-error" role="alert">
            <span className="flex items-center gap-1.5">
              <CircleAlert aria-hidden="true" className="size-4 shrink-0" />
              No se pudo cargar la lista.
            </span>
            <Button onClick={() => void receiversQuery.refetch()} size="sm" type="button" variant="outline">
              Reintentar
            </Button>
          </div>
        )}

        {receiversQuery.isSuccess && receivers.length === 0 && (
          <p className="rounded-md bg-muted px-4 py-3 text-sm text-muted-foreground">
            Esta empresa aún no tiene personas que reciben.
          </p>
        )}

        {receivers.length > 0 && (
          <ul className="flex flex-col divide-y divide-border rounded-md border border-border bg-card">
            {receivers.map((receiver) => (
              <li className="flex flex-col gap-2 px-4 py-3" key={receiver.id}>
                {editingId === receiver.id ? (
                  <ReceiverNameForm
                    fallbackError="No se pudo guardar la persona. Inténtalo nuevamente."
                    initialName={receiver.name}
                    onCancel={() => setEditingId(null)}
                    onSave={(name) => saveEdit(receiver, name)}
                    submitLabel="Guardar"
                    submittingLabel="Guardando…"
                  />
                ) : deletingId === receiver.id ? (
                  <div className="flex flex-col gap-2">
                    <p className="text-sm text-foreground">
                      ¿Eliminar a <strong className="font-semibold">{receiver.name}</strong>? Las entregas guardadas
                      conservan su nombre.
                    </p>
                    <div className="flex justify-end gap-2">
                      <Button onClick={() => setDeletingId(null)} size="sm" type="button" variant="outline">
                        Cancelar
                      </Button>
                      <Button
                        disabled={isBusy}
                        onClick={() => void confirmDelete(receiver)}
                        size="sm"
                        type="button"
                        variant="destructive"
                      >
                        {deleteReceiver.isPending ? "Eliminando…" : "Eliminar"}
                      </Button>
                    </div>
                  </div>
                ) : (
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="flex min-w-0 items-center gap-2">
                      <span className="truncate text-sm font-semibold text-foreground">{receiver.name}</span>
                      {receiver.is_default && <Badge variant="secondary">Predeterminada</Badge>}
                    </span>
                    <span className="flex flex-wrap items-center gap-1">
                      <Button
                        aria-label={`Editar ${receiver.name}`}
                        disabled={isBusy}
                        onClick={() => {
                          setActionError(null);
                          setEditingId(receiver.id);
                        }}
                        size="sm"
                        type="button"
                        variant="ghost"
                      >
                        <Pencil aria-hidden="true" />
                        Editar
                      </Button>
                      <Button
                        aria-label={
                          receiver.is_default
                            ? `Quitar predeterminada a ${receiver.name}`
                            : `Marcar como predeterminada a ${receiver.name}`
                        }
                        disabled={isBusy}
                        onClick={() => void markDefault(receiver, !receiver.is_default)}
                        size="sm"
                        type="button"
                        variant="ghost"
                      >
                        <Star aria-hidden="true" />
                        {receiver.is_default ? "Quitar predeterminada" : "Marcar como predeterminada"}
                      </Button>
                      <Button
                        aria-label={`Eliminar ${receiver.name}`}
                        disabled={isBusy}
                        onClick={() => {
                          setActionError(null);
                          setDeletingId(receiver.id);
                        }}
                        size="sm"
                        type="button"
                        variant="ghost"
                      >
                        <Trash2 aria-hidden="true" />
                        Eliminar
                      </Button>
                    </span>
                  </div>
                )}
              </li>
            ))}
          </ul>
        )}
      </section>

      <div className="flex justify-end">
        <Button onClick={onClose} type="button" variant="outline">
          Cerrar
        </Button>
      </div>
    </div>
  );
}

/** Name field shared by the add form and the inline edit. A 422 on `name` shows under the field. */
function ReceiverNameForm({
  initialName = "",
  inputRef,
  submitLabel,
  submittingLabel,
  fallbackError,
  onSave,
  onCancel,
}: {
  initialName?: string;
  inputRef?: RefObject<HTMLInputElement | null>;
  submitLabel: string;
  submittingLabel: string;
  fallbackError: string;
  onSave: (name: string) => Promise<void>;
  onCancel?: () => void;
}) {
  const inputId = useId();
  const errorId = useId();
  const [formError, setFormError] = useState<string | null>(null);
  const {
    register,
    handleSubmit,
    setError,
    clearErrors,
    reset,
    formState: { errors, isSubmitting },
  } = useForm<CompanyReceiverFormValues>({
    resolver: zodResolver(companyReceiverFormSchema),
    defaultValues: { name: initialName },
    reValidateMode: "onSubmit",
  });
  const nameField = register("name", {
    onChange: () => {
      clearErrors("name");
      setFormError(null);
    },
  });
  const nameError = errors.name?.message;

  async function onSubmit(values: CompanyReceiverFormValues) {
    setFormError(null);

    try {
      await onSave(values.name);
      if (!onCancel) reset({ name: "" });
    } catch (error) {
      const nameMessages =
        error instanceof CompaniesApiError && error.status === 422 ? error.validationErrors.name : undefined;

      if (nameMessages) {
        setError("name", { type: "server", message: nameMessages[0] });
      } else {
        setFormError(error instanceof CompaniesApiError ? error.message : fallbackError);
      }
    }
  }

  return (
    <form
      className="flex flex-col gap-2"
      noValidate
      onSubmit={(event) => {
        event.preventDefault();
        void handleSubmit(onSubmit)(event);
      }}
    >
      <div className="flex flex-wrap items-start gap-2">
        <div className="flex min-w-48 flex-1 flex-col gap-1">
          <label className="sr-only" htmlFor={inputId}>
            Nombre de la persona
          </label>
          <Input
            aria-describedby={nameError || formError ? errorId : undefined}
            aria-invalid={nameError ? true : undefined}
            autoComplete="off"
            className="h-10 rounded-md border-input bg-card px-3"
            disabled={isSubmitting}
            id={inputId}
            placeholder="Nombre y apellido"
            {...nameField}
            ref={(element) => {
              nameField.ref(element);
              if (inputRef) inputRef.current = element;
            }}
          />
        </div>
        <div className="flex items-center gap-1">
          {onCancel && (
            <Button disabled={isSubmitting} onClick={onCancel} size="sm" type="button" variant="outline">
              Cancelar
            </Button>
          )}
          <Button disabled={isSubmitting} size="sm" type="submit">
            {isSubmitting ? submittingLabel : submitLabel}
          </Button>
        </div>
      </div>
      {(nameError || formError) && (
        <p
          className="flex items-center gap-1.5 text-sm font-medium text-status-error"
          id={errorId}
          role="alert"
        >
          <CircleAlert aria-hidden="true" className="size-4 shrink-0" />
          {nameError ?? formError}
        </p>
      )}
    </form>
  );
}

function errorMessage(error: unknown): string {
  return error instanceof CompaniesApiError ? error.message : "Inténtalo nuevamente.";
}
