import { Button } from "@/components/ui/button";
import { aboveBottomNav } from "@/lib/styles";
import { cn } from "@/lib/utils";

type CorrectionSaveBarProps = {
  dirtyCount: number;
  onDiscard: () => void;
  canSave: boolean;
  isSubmitting: boolean;
};

/**
 * Bar for a record edit: unsaved change count, discard and save. It follows the screen
 * like the delivery action bar. Submits the parent form; the optional reason lives in the form.
 */
export function CorrectionSaveBar({ dirtyCount, onDiscard, canSave, isSubmitting }: CorrectionSaveBarProps) {
  return (
    <>
      {/* Mobile only: keeps the end of the form visible above the fixed bar. */}
      <div aria-hidden className="h-24 md:hidden" />
      <div
        aria-label="Guardar corrección"
        className={cn(
          "fixed inset-x-4 z-40 flex flex-wrap items-center justify-between gap-x-4 gap-y-3 rounded-lg border bg-card px-4 py-3 shadow-popover",
          aboveBottomNav,
          "md:sticky md:inset-x-auto md:bottom-4 md:px-5 md:py-3.5",
        )}
        role="region"
      >
        <p aria-live="polite" className="text-sm font-medium">
          {dirtyCount} {dirtyCount === 1 ? "cambio sin guardar" : "cambios sin guardar"}
        </p>
        <div className="flex gap-2">
          <Button disabled={isSubmitting} onClick={onDiscard} type="button" variant="outline">
            Descartar
          </Button>
          <Button disabled={isSubmitting || !canSave} type="submit">
            {isSubmitting ? "Guardando…" : "Guardar corrección"}
          </Button>
        </div>
      </div>
    </>
  );
}
