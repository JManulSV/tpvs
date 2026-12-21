"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { CircleAlert } from "lucide-react";
import { useEffect, useState, type RefObject } from "react";
import { useForm } from "react-hook-form";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Sheet, SheetContent } from "@/components/ui/sheet";
import { useCreateCompanyReceiver } from "@/features/companies/hooks/use-company-receivers";
import { companyReceiverFormSchema, type CompanyReceiverFormValues } from "@/features/companies/schemas/company-receiver.schema";
import { CompaniesApiError, type CompanyReceiver } from "@/features/companies/types";
import { useIsMobile } from "@/hooks/use-mobile";
import { fieldControl } from "@/lib/styles";

type AddReceiverDialogProps = {
  companyId: number;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Called with the created person; the delivery selects it. */
  onCreated: (receiver: CompanyReceiver) => void;
  /** The «Recibe» control; focus returns to it on close. */
  openerRef: RefObject<HTMLElement | null>;
};

/**
 * Quick add from a delivery (SPEC 41): creates the person in the company's catalog, not
 * as default, and selects it. Editing and deleting happen only in /companies.
 */
export function AddReceiverDialog({ companyId, open, onOpenChange, onCreated, openerRef }: AddReceiverDialogProps) {
  const isMobile = useIsMobile();
  const [isBusy, setIsBusy] = useState(false);

  function handleOpenChange(next: boolean) {
    if (!next && isBusy) return;
    onOpenChange(next);
  }

  const content = (
    <AddReceiverContent
      companyId={companyId}
      onBusyChange={setIsBusy}
      onCancel={() => handleOpenChange(false)}
      onCreated={onCreated}
    />
  );

  if (isMobile) {
    return (
      <Sheet disablePointerDismissal={isBusy} onOpenChange={handleOpenChange} open={open}>
        <SheetContent
          className="gap-5 rounded-t-xl px-5 pt-3 pb-[calc(1.5rem+env(safe-area-inset-bottom))]"
          finalFocus={openerRef}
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
        className="max-w-[calc(100%-2rem)] gap-5 rounded-xl p-6 sm:max-w-[440px]"
        finalFocus={openerRef}
        showCloseButton={false}
      >
        {content}
      </DialogContent>
    </Dialog>
  );
}

/** Dialog body; it mounts only while open, so the field starts empty on every opening. */
export function AddReceiverContent({
  companyId,
  onBusyChange,
  onCancel,
  onCreated,
}: {
  companyId: number;
  onBusyChange?: (busy: boolean) => void;
  onCancel: () => void;
  onCreated: (receiver: CompanyReceiver) => void;
}) {
  const createReceiver = useCreateCompanyReceiver(companyId);
  const [formError, setFormError] = useState<string | null>(null);
  const {
    register,
    handleSubmit,
    setError,
    clearErrors,
    formState: { errors, isSubmitting },
  } = useForm<CompanyReceiverFormValues>({
    resolver: zodResolver(companyReceiverFormSchema),
    defaultValues: { name: "" },
    reValidateMode: "onSubmit",
  });
  const nameField = register("name", {
    onChange: () => {
      clearErrors("name");
      setFormError(null);
    },
  });
  const nameError = errors.name?.message;
  const busy = isSubmitting || createReceiver.isPending;

  useEffect(() => {
    onBusyChange?.(busy);
  }, [busy, onBusyChange]);

  async function onSubmit(values: CompanyReceiverFormValues) {
    setFormError(null);

    try {
      const created = await createReceiver.mutateAsync({ name: values.name });
      onCreated(created);
    } catch (error) {
      const nameMessages =
        error instanceof CompaniesApiError && error.status === 422 ? error.validationErrors.name : undefined;

      if (nameMessages) {
        setError("name", { type: "server", message: nameMessages[0] });
      } else {
        setFormError(
          error instanceof CompaniesApiError ? error.message : "No se pudo agregar la persona. Inténtalo nuevamente.",
        );
      }
    }
  }

  return (
    <form className="flex flex-col gap-5" noValidate onSubmit={(event) => {
      event.preventDefault();
      void handleSubmit(onSubmit)(event);
    }}>
      <div className="flex flex-col gap-1">
        <DialogTitle className="text-xl leading-7 font-bold tracking-[-0.01em]">Agregar persona</DialogTitle>
        <DialogDescription className="text-sm text-muted-foreground">
          Se agrega al catálogo de la empresa y queda seleccionada en «Recibe».
        </DialogDescription>
      </div>

      <div className="flex flex-col gap-1.5">
        <label className="text-xs/4 font-semibold text-muted-foreground" htmlFor="add-receiver-name">
          Nombre de la persona
        </label>
        <Input
          aria-describedby={nameError || formError ? "add-receiver-name-error" : undefined}
          aria-invalid={nameError ? true : undefined}
          autoComplete="off"
          className={fieldControl}
          disabled={busy}
          id="add-receiver-name"
          maxLength={255}
          {...nameField}
        />
        {(nameError || formError) && (
          <p className="flex items-center gap-1.5 text-sm font-medium text-destructive" id="add-receiver-name-error" role="alert">
            <CircleAlert aria-hidden="true" className="size-4 shrink-0" />
            {nameError ?? formError}
          </p>
        )}
      </div>

      <div className="flex justify-end gap-2">
        <Button disabled={busy} onClick={onCancel} type="button" variant="outline">
          Cancelar
        </Button>
        <Button disabled={busy} type="submit">
          {busy ? "Agregando…" : "Agregar y seleccionar"}
        </Button>
      </div>
    </form>
  );
}
