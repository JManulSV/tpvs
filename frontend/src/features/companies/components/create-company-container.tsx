"use client";

import { useCallback, useRef, useState, type RefObject } from "react";
import { Dialog, DialogContent } from "@/components/ui/dialog";
import { Sheet, SheetContent } from "@/components/ui/sheet";
import { useIsMobile } from "@/hooks/use-mobile";
import { useCreateCompany } from "../hooks/use-companies";
import type { CompanyDetail } from "../types";
import { CreateCompanyForm } from "./create-company-form";

type CompanyFormContainerProps = {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Button that opened the form; focus returns to it on close. */
  openerRef: RefObject<HTMLElement | null>;
  mode: "create" | "edit";
  initialName?: string;
  onSave: (name: string) => Promise<CompanyDetail>;
  onSaved: (company: CompanyDetail) => void;
};

/**
 * Shared shell for the company form: `Dialog` from `md`, bottom `Sheet` below it.
 * It cannot be dismissed while a request is pending.
 */
export function CompanyFormContainer({
  open,
  onOpenChange,
  openerRef,
  mode,
  initialName,
  onSave,
  onSaved,
}: CompanyFormContainerProps) {
  const isMobile = useIsMobile();
  const nameInputRef = useRef<HTMLInputElement | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const handleSubmittingChange = useCallback((submitting: boolean) => setIsSubmitting(submitting), []);

  function handleOpenChange(next: boolean) {
    if (!next && isSubmitting) return;
    onOpenChange(next);
  }

  const form = (
    <CreateCompanyForm
      initialName={initialName}
      inputRef={nameInputRef}
      layout={isMobile ? "sheet" : "dialog"}
      mode={mode}
      onCancel={() => onOpenChange(false)}
      onSave={onSave}
      onSaved={onSaved}
      onSubmittingChange={handleSubmittingChange}
    />
  );

  if (isMobile) {
    return (
      <Sheet disablePointerDismissal={isSubmitting} onOpenChange={handleOpenChange} open={open}>
        <SheetContent
          className="gap-5 rounded-t-xl px-5 pt-3 pb-[calc(1.5rem+env(safe-area-inset-bottom))]"
          finalFocus={openerRef}
          initialFocus={nameInputRef}
          showCloseButton={false}
          side="bottom"
        >
          <span aria-hidden="true" className="h-1 w-10 self-center rounded-full bg-border" />
          {form}
        </SheetContent>
      </Sheet>
    );
  }

  return (
    <Dialog disablePointerDismissal={isSubmitting} onOpenChange={handleOpenChange} open={open}>
      <DialogContent
        className="max-w-[calc(100%-2rem)] gap-5 rounded-xl p-6 sm:max-w-[440px]"
        finalFocus={openerRef}
        initialFocus={nameInputRef}
        showCloseButton={false}
      >
        {form}
      </DialogContent>
    </Dialog>
  );
}

type CreateCompanyContainerProps = {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onCreated: (company: CompanyDetail) => void;
  openerRef: RefObject<HTMLElement | null>;
};

export function CreateCompanyContainer({ open, onOpenChange, onCreated, openerRef }: CreateCompanyContainerProps) {
  const createCompany = useCreateCompany();

  return (
    <CompanyFormContainer
      mode="create"
      onOpenChange={onOpenChange}
      onSave={(name) => createCompany.mutateAsync(name)}
      onSaved={onCreated}
      open={open}
      openerRef={openerRef}
    />
  );
}
