"use client";

import { CircleAlert } from "lucide-react";
import { useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { useCompanyReceivers } from "@/features/companies/hooks/use-company-receivers";
import { useResetOnHide } from "@/hooks/use-reset-on-hide";
import { cn } from "@/lib/utils";
import { fieldErrorProps } from "@/components/form-field";
import {
  ADD_RECEIVER_VALUE,
  NO_RECEIVER_VALUE,
  buildReceiverOptions,
  receiverSelectValue,
} from "../utils";
import { AddReceiverDialog } from "./add-receiver-dialog";

type ReceivedBySelectProps = {
  id: string;
  /** The saved or typed name; the empty string means «Sin nombre». */
  value: string;
  /** The record's company; its receivers are the options. Null when the record has no company. */
  companyId: number | null;
  disabled?: boolean;
  error?: string;
  onChange: (name: string) => void;
};

/**
 * «Recibe» of a delivery (SPEC 41). Options come from the company's catalog. A saved name
 * that is no longer in the catalog stays selectable and is marked. The value is only ever
 * changed by the user, never by a failed list.
 */
export function ReceivedBySelect({ id, value, companyId, disabled, error, onChange }: ReceivedBySelectProps) {
  const receiversQuery = useCompanyReceivers(companyId ?? 0, companyId !== null);
  const receivers = receiversQuery.data ?? [];
  const listAvailable = receiversQuery.isSuccess;
  const triggerRef = useRef<HTMLButtonElement | null>(null);
  const [isAddOpen, setIsAddOpen] = useState(false);

  useResetOnHide(() => setIsAddOpen(false));

  const options = buildReceiverOptions(receivers, value, listAvailable).filter(
    (option) => option.value !== ADD_RECEIVER_VALUE || companyId !== null,
  );

  function handleValueChange(next: string | null) {
    if (next === ADD_RECEIVER_VALUE) {
      setIsAddOpen(true);
      return;
    }

    onChange(next === null || next === NO_RECEIVER_VALUE ? "" : next);
  }

  return (
    <div className="flex min-w-0 flex-col gap-1.5">
      <Select
        disabled={disabled}
        items={options}
        onValueChange={handleValueChange}
        value={receiverSelectValue(value)}
      >
        <SelectTrigger
          {...fieldErrorProps(id, error)}
          className={cn(
            "h-12 w-full rounded-sm border-input bg-card px-3 text-sm font-medium md:h-10",
            "aria-invalid:border-destructive",
          )}
          id={id}
          ref={triggerRef}
          size="lg"
        >
          <SelectValue />
        </SelectTrigger>
        <SelectContent alignItemWithTrigger={false} className="max-h-72">
          {options.map((option) => (
            <SelectItem key={option.value} value={option.value}>
              {option.label}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>

      {receiversQuery.isError && (
        <div className="flex items-center justify-between gap-3 text-xs text-destructive" role="alert">
          <span className="flex items-center gap-1.5">
            <CircleAlert aria-hidden="true" className="size-3.5 shrink-0" />
            No se pudo cargar la lista de personas.
          </span>
          <Button onClick={() => void receiversQuery.refetch()} size="sm" type="button" variant="outline">
            Reintentar
          </Button>
        </div>
      )}

      {companyId !== null && (
        <AddReceiverDialog
          companyId={companyId}
          onCreated={(receiver) => {
            onChange(receiver.name);
            setIsAddOpen(false);
          }}
          onOpenChange={setIsAddOpen}
          open={isAddOpen}
          openerRef={triggerRef}
        />
      )}
    </div>
  );
}
