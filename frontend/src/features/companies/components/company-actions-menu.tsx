"use client";

import { EllipsisVertical, Pencil } from "lucide-react";
import { useRef } from "react";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import type { Company } from "../types";

type CompanyActionsMenuProps = {
  company: Company;
  /** `opener` is the trigger button, where focus returns when the dialog closes. */
  onEdit: (company: Company, opener: HTMLElement | null) => void;
};

/**
 * Per-row and per-card actions, shown to `EDITOR` only. The trigger sits above the
 * row's link overlay, so opening the menu never navigates to the company's records.
 */
export function CompanyActionsMenu({ company, onEdit }: CompanyActionsMenuProps) {
  const triggerRef = useRef<HTMLButtonElement | null>(null);

  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        aria-label={`Acciones de ${company.name}`}
        className="relative z-10 grid size-9 shrink-0 place-items-center rounded-md text-muted-foreground transition-colors outline-none hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"
        ref={triggerRef}
      >
        <EllipsisVertical aria-hidden="true" className="size-4" />
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="min-w-40">
        <DropdownMenuItem onClick={() => onEdit(company, triggerRef.current)}>
          <Pencil aria-hidden="true" />
          Editar
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
