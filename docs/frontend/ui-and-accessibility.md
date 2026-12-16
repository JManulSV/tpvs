# UI and Accessibility

## Design system

- The INNOVA design tokens are the source of truth in `frontend/src/app/globals.css`; the reference theme is `docs/design/shadcn-theme.css`. Keep their `:root` and `.dark` color values synchronized.
- Use semantic theme and status utilities such as `bg-background`, `text-foreground`, `bg-primary`, and `text-status-confirmed`. Do not add literal color values or Tailwind palette colors in feature UI; add or reuse a named token instead.
- Always use `primary` with its paired `primary-foreground`. In dark mode, the sky-blue primary (`#64B3DD`) uses dark foreground text (`#0D1426`), never white text.
- Follow the CSS radius scale: `rounded-sm` 8 px for inputs, `rounded-md` 12 px for metric icons/navigation/alerts, `rounded-lg` 16 px for cards, `rounded-xl` 24 px for hero/sidebar/dialogs, and `rounded-full` for pill controls, buttons, and badges.
- Buttons and inputs use a visible keyboard focus ring of 2 px with a 2 px offset. Preserve `focus-visible` styling when composing or extending controls.
- Pair status color with readable text and an icon; keep decorative icons `aria-hidden`. Use Lucide icons consistently, with 16 px icons in status badges. Animated status icons must honor reduced-motion preferences.
- Apply `tabular-nums` to money, totals, and other columns of figures so digits align consistently.
- Use `frontend/src/lib/status.ts` as the single source for record status labels, icons, and token classes. Render status with `StatusBadge` where the UI contract calls for a status indicator, and use the shared label for filters and history values.
- Use `frontend/src/lib/format.ts` for money, calendar dates, date-times, and file sizes. Keep domain-specific date and amount calculations in their feature utilities.

## Scope

Screen designs and flows are in [`../ui-ux.md`](../ui-ux.md); templates are mapped to screens in [`../design/README.md`](../design/README.md).

## Application shell

- The authenticated shared shell lives in `frontend/src/components/app-shell/`. It composes the collapsible sidebar, topbar, and each screen's existing content; screens keep their own `<h1>`.
- The shell does not import feature code. Feature-specific pieces, including the `NEEDS_REVIEW` records badge and logout actions, are passed through slots by `frontend/src/app/(app)/layout.tsx`.
- The desktop sidebar uses shadcn's floating variant and collapses to icons. Its expanded/collapsed state is stored in the `sidebar_state` cookie and read by the server layout to avoid an incorrect initial state. At viewports below 768 px the same navigation is shown in a drawer; selecting a route closes it.
- Navigation links use `aria-current="page"` for the exact route or nested routes. In collapsed mode, each icon has a tooltip with the link label.
- On mobile, the floating «Nuevo registro» button in `AppBottomNav` is shown to the `EDITOR` on `/dashboard` and `/records` only, decided by `shouldShowNewRecordFab` in `nav-items.ts`. On desktop the same action is the topbar button, so screens must not add their own «Nuevo registro» button.
- The sidebar's Cuenta section and topbar show the authenticated user's name, initials, and role. Role-specific actions remain controlled by the app layout and feature slots.

## Design and Component Use

- Treat [`../ui-ux.md`](../ui-ux.md) as the source for MVP navigation, screen content, and role-specific experience.
- Use existing primitives in `src/components/ui/` and add shadcn components only when a feature needs them.
- Shared class strings live in `src/lib/styles.ts` (`focusRing`, `cardSurface`, `fieldControl`, `textareaControl`, `aboveBottomNav`, `floatingActionButton`). Use them instead of repeating the literal classes.
- Form fields use `FormField` and `fieldErrorProps` (`src/components/form-field.tsx`) so the label, `aria-invalid` and `aria-describedby` stay consistent. Recoverable load failures use `LoadError` (`src/components/load-error.tsx`).
- Keep domain-specific compositions inside their feature; promote a component to shared UI only after more than one feature needs a consistent primitive.
- Prefer semantic HTML and native controls where suitable.
- Choose between a table and a card list with a container query (`@container` and `@[60rem]:`), not the window width, so the result is correct whether the sidebar is expanded, collapsed, or a drawer. Render both and hide one with `display: none` so it leaves the accessibility tree and the Tab order.
- Filter controls use the shadcn `Select` with a pill shape. Because it has no empty value, represent «all» with an internal sentinel and translate it to "no filter" before calling the API.
- Keep visual consistency for spacing, typography, status indicators, forms, tables, dialogs, and feedback.
- Do not add MVP navigation modules beyond those approved in the UX document without a product decision.

## Container-based layouts

Layouts that depend on the space the content gets use container queries (`@container` with `@[60rem]:` and `@[45rem]:` variants), not the window width, because the sidebar expanded, collapsed, or as a drawer changes the usable space. The record list (SPEC 19) and the record detail (SPEC 20) follow this rule.

When a container switches between a table and a list of cards, both are rendered and CSS hides one. The hidden one is outside the accessibility tree and the Tab order.

The record history is a timeline (`<ol>` with a colored dot per row, `aria-hidden`). The color comes from status tokens, never from literal colors.

## Record capture and review (SPEC 21)

- **Upload progress:** the progress bar uses `role="progressbar"` with `aria-valuemin`, `aria-valuemax`, and `aria-valuenow` from 0 to 100. Until the first upload event it has no value (indeterminate), and the text «Subiendo imagen… n%» is `aria-live="polite"`.
- **Reading states:** the queued and reading messages use `role="status"` and `aria-live="polite"`. Errors use `role="alert"`.
- **Delete dialog:** «Eliminar registro» opens the shared `RecordActionDialog` (`role="dialog"`, destructive confirm button, focus on the first button, Escape closes it unless a request is pending). No reason field.
- **Save bar:** the fixed «Guardar corrección» region has an accessible name and is placed above `AppBottomNav` with `bottom-[calc(5.25rem+env(safe-area-inset-bottom))]` on mobile and `md:bottom-4` on desktop. Its change count is `aria-live="polite"`.
- **Zoom:** the image zoom controls are labelled «Acercar» and «Alejar»; the level is shown as text.
- **Origin selector:** the screen uses two option cards, not the `radiogroup` with arrow keys that SPEC 21 specifies. This is a known gap.

## Delivery preparation (SPEC 22)

- **Document amount:** a `role="radiogroup"` with three `role="radio"` options and `aria-checked`. Arrow keys move the selection and the focus. Only the selected option is in the Tab order (`tabIndex` 0). The selected option is styled `bg-primary text-primary-foreground`.
- **Cash stepper:** each row has a `−` button labelled `Quitar uno de {denominación}` (disabled at 0), a numeric input labelled `Cantidad de {denominación}` with `inputmode="numeric"` and `aria-invalid` on error, and a `+` button labelled `Agregar uno de {denominación}`. Focusing the input selects its value. The input accepts typing and keeps digits only, capped at 999.
- **Status strips:** the hero strip and the change banner use `role="status"`. The blocking banner uses `role="alert"`. Color is always paired with an icon and text.
- **Fixed action bar:** a `role="region"` named «Acciones de la entrega». On mobile it sits above `AppBottomNav` with `bottom-[calc(5.25rem+env(safe-area-inset-bottom))]`, the same offset as the SPEC 21 save bar. From `md` it is sticky at the bottom. On mobile a spacer keeps the bar from hiding the last content.
- **Focus:** every control shows a 2 px `focus-visible` ring with a 2 px offset (`outline-ring`), including the stepper buttons, the input, the document-amount options, and the change checkbox.
- **Touch targets:** 44 px on mobile for stepper buttons, the cash input, document-amount options, and bar buttons. These sizes come back to 32 px / 40 px from `md`.

## Companies (SPEC 23)

- **Container switch:** the companies list switches between table and cards at `@[40rem]` (not `@[60rem]`), because its table has four columns. Both lists render and CSS hides one with `display: none`.
- **Row link:** the name link carries the row's whole click area through `after:absolute after:inset-0`. Its `aria-label` is «Ver registros de {nombre}». Focus shows a 2 px inset ring on the row.
- **Creation container:** `Dialog` from `md` and `Sheet side="bottom"` below it, chosen with `useIsMobile()`. Only one is mounted.
- **Focus:** the name input gets focus on open. Focus returns to the button that opened the container (`finalFocus`).
- **Dismissal:** `Escape` and outside clicks do not close the container while a create request is pending (`disablePointerDismissal`).
- **Field error:** the input has `aria-invalid`, and `aria-describedby` points to the error text. A duplicate name shows the Spanish message.
- **Notice:** the success notice is a `role="status"` live region that stays mounted, so screen readers announce it.
- **Pending and error:** while submitting, the button reads «Creando…» and the controls are disabled. A non-field error uses `role="alert"`.
- **Loading and errors:** the loading state uses an `aria-live="polite"` «Cargando empresas…» text, and the error state uses `role="alert"`.
- **Pagination:** the nav is labelled «Paginación de empresas». Its buttons are 44 px tall on mobile.
- **Floating button:** the mobile «Nueva empresa» button is a `<button>` that opens the sheet, not a link.

## Interaction States

Interactive controls must communicate:

- loading or pending work;
- success or completion;
- validation errors and how to correct them;
- unavailable/forbidden actions;
- empty results and no-results-after-filtering;
- destructive or consequential actions that need a deliberate user choice.

Disable duplicate submission while a mutation is pending. Do not use color alone to communicate record status or validation; pair color with readable text or an accessible label.

## Accessibility

- Use keyboard-accessible controls and visible focus indicators.
- Associate labels, instructions, and validation messages with their inputs.
- Ensure dialogs manage focus and have an accessible name.
- Use headings in a logical hierarchy and landmarks for navigation/main content.
- Provide meaningful alternative text for informative images; mark decorative images appropriately.
- Make status and asynchronous feedback available to assistive technology, using suitable live regions when necessary.
- Preserve usable contrast and avoid relying only on color, hover, or pointer gestures.
- Ensure tables and filters remain navigable at narrow viewport widths.

## Role-Aware Interface

Use the authenticated user's role to improve the experience by showing relevant actions. The server must still enforce each permission. Handle `401` and `403` responses even if the action was hidden in the UI.

## Related Documents

- `conventions.md`
- `testing.md`
- [`../ui-ux.md`](../ui-ux.md)
- [`../backend/validation-authorization.md`](../backend/validation-authorization.md)
