"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { CircleAlert } from "lucide-react";
import { useEffect, useState, type RefObject } from "react";
import { useForm } from "react-hook-form";
import { Button } from "@/components/ui/button";
// `Sheet` is built on the same Base UI dialog, so these title and description
// parts label both containers.
import { DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { cn } from "@/lib/utils";
import { getCompanyNameErrorMessage } from "../utils";
import { companyFormSchema, type CompanyFormValues } from "../schemas/company.schema";
import { CompaniesApiError, type CompanyDetail } from "../types";

const NAME_INPUT_ID = "company-name";
const NAME_HELP_ID = "company-name-help";
const NAME_ERROR_ID = "company-name-error";

type CompanyFormMode = "create" | "edit";

type CreateCompanyFormProps = {
  /** `create` starts empty; `edit` starts with `initialName`. */
  mode: CompanyFormMode;
  initialName?: string;
  /** `dialog`: actions aligned to the right. `sheet`: stacked, full width. */
  layout: "dialog" | "sheet";
  /** Lets the container focus the input when it opens. */
  inputRef?: RefObject<HTMLInputElement | null>;
  onCancel: () => void;
  /** Sends the trimmed name to the API (create or update). */
  onSave: (name: string) => Promise<CompanyDetail>;
  onSaved: (company: CompanyDetail) => void;
  /** The container must not close while the request is in flight. */
  onSubmittingChange?: (isSubmitting: boolean) => void;
};

const COPY: Record<CompanyFormMode, {
  title: string;
  description: string;
  help: string | null;
  submit: string;
  submitting: string;
  fallbackError: string;
}> = {
  create: {
    title: "Nueva empresa",
    description: "Agrégala al catálogo para poder asignarle registros.",
    help: "Puedes corregir el nombre después desde el menú de la empresa.",
    submit: "Crear empresa",
    submitting: "Creando…",
    fallbackError: "No se pudo crear la empresa. Inténtalo nuevamente.",
  },
  edit: {
    title: "Editar empresa",
    description: "Al guardar, reportes, Excel, Word y listados mostrarán el nombre nuevo.",
    help: null,
    submit: "Guardar cambios",
    submitting: "Guardando…",
    fallbackError: "No se pudo guardar la empresa. Inténtalo nuevamente.",
  },
};

/** Company name form for create and edit, without its container (`Dialog` or `Sheet`). */
export function CreateCompanyForm({
  mode,
  initialName = "",
  layout,
  inputRef,
  onCancel,
  onSave,
  onSaved,
  onSubmittingChange,
}: CreateCompanyFormProps) {
  const copy = COPY[mode];
  const [formError, setFormError] = useState<string | null>(null);
  const {
    register,
    handleSubmit,
    setError,
    setFocus,
    clearErrors,
    reset,
    formState: { errors, isSubmitting },
  } = useForm<CompanyFormValues>({
    resolver: zodResolver(companyFormSchema),
    defaultValues: { name: initialName },
    // Typing clears the error instead of revalidating on every keystroke.
    reValidateMode: "onSubmit",
  });
  const nameField = register("name", {
    onChange: () => {
      clearErrors("name");
      setFormError(null);
    },
  });
  const nameError = errors.name?.message;

  useEffect(() => {
    onSubmittingChange?.(isSubmitting);
  }, [isSubmitting, onSubmittingChange]);

  // The input is disabled while submitting, so focus returns to it once the
  // request ends with a field error.
  useEffect(() => {
    if (!isSubmitting && errors.name?.type === "server") setFocus("name");
  }, [errors.name, isSubmitting, setFocus]);

  async function onSubmit(values: CompanyFormValues) {
    setFormError(null);

    try {
      const company = await onSave(values.name);
      reset();
      onSaved(company);
    } catch (error) {
      const nameMessages =
        error instanceof CompaniesApiError && error.status === 422
          ? error.validationErrors.name
          : undefined;

      if (nameMessages) {
        setError("name", {
          type: "server",
          message: getCompanyNameErrorMessage(nameMessages),
        });
      } else {
        setFormError(
          error instanceof CompaniesApiError ? error.message : copy.fallbackError,
        );
      }
    }
  }

  const isSheet = layout === "sheet";

  return (
    <form
      className="flex flex-col gap-5"
      noValidate
      onSubmit={(event) => {
        event.preventDefault();
        void handleSubmit(onSubmit)(event);
      }}
    >
      <div className="flex flex-col gap-1">
        <DialogTitle className="text-xl leading-7 font-bold tracking-[-0.01em]">
          {copy.title}
        </DialogTitle>
        <DialogDescription className="text-sm text-muted-foreground">
          {copy.description}
        </DialogDescription>
      </div>

      <div className="flex flex-col gap-1.5">
        <label
          className="text-xs leading-4 font-semibold text-muted-foreground"
          htmlFor={NAME_INPUT_ID}
        >
          Nombre
        </label>
        <Input
          aria-describedby={nameError ? NAME_ERROR_ID : copy.help ? NAME_HELP_ID : undefined}
          aria-invalid={Boolean(nameError)}
          autoComplete="off"
          className={cn(
            "h-11 rounded-md border-input bg-card px-4",
            "aria-invalid:border-status-error aria-invalid:ring-1 aria-invalid:ring-status-error",
            "dark:aria-invalid:border-status-error dark:aria-invalid:ring-status-error",
          )}
          disabled={isSubmitting}
          id={NAME_INPUT_ID}
          maxLength={255}
          placeholder="Ej. Company Centro"
          type="text"
          {...nameField}
          ref={(element) => {
            nameField.ref(element);
            if (inputRef) inputRef.current = element;
          }}
        />
        {nameError ? (
          <p
            className="flex items-center gap-1.5 text-xs leading-4 font-semibold text-status-error"
            id={NAME_ERROR_ID}
          >
            <CircleAlert aria-hidden="true" className="size-4 shrink-0" />
            {nameError}
          </p>
        ) : (
          copy.help && (
            <p className="text-xs leading-4 font-medium text-muted-foreground" id={NAME_HELP_ID}>
              {copy.help}
            </p>
          )
        )}
      </div>

      {formError && (
        <p className="text-sm font-medium text-status-error" role="alert">
          {formError}
        </p>
      )}

      <div className={cn("flex gap-3", isSheet ? "flex-col" : "justify-end")}>
        {isSheet ? (
          <>
            <Button className="w-full" disabled={isSubmitting} size="lg" type="submit">
              {isSubmitting ? copy.submitting : copy.submit}
            </Button>
            <Button
              className="w-full"
              disabled={isSubmitting}
              onClick={onCancel}
              size="lg"
              type="button"
              variant="outline"
            >
              Cancelar
            </Button>
          </>
        ) : (
          <>
            <Button disabled={isSubmitting} onClick={onCancel} type="button" variant="outline">
              Cancelar
            </Button>
            <Button disabled={isSubmitting} type="submit">
              {isSubmitting ? copy.submitting : copy.submit}
            </Button>
          </>
        )}
      </div>
    </form>
  );
}
