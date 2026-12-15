"use client";

import type { RefObject } from "react";
import { useUpdateCompany } from "../hooks/use-companies";
import type { Company, CompanyDetail } from "../types";
import { CompanyFormContainer } from "./create-company-container";

type EditCompanyContainerProps = {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** The company being edited. Kept while the form is open. */
  company: Company | null;
  onUpdated: (company: CompanyDetail) => void;
  openerRef: RefObject<HTMLElement | null>;
};

/** Edit dialog for a company name. Reuses the create form and its Dialog/Sheet shell. */
export function EditCompanyContainer({ open, onOpenChange, company, onUpdated, openerRef }: EditCompanyContainerProps) {
  const updateCompany = useUpdateCompany();

  if (!company) return null;

  const companyId = company.id;

  return (
    <CompanyFormContainer
      initialName={company.name}
      mode="edit"
      onOpenChange={onOpenChange}
      onSave={(name) => updateCompany.mutateAsync({ id: companyId, name })}
      onSaved={onUpdated}
      open={open}
      openerRef={openerRef}
    />
  );
}
