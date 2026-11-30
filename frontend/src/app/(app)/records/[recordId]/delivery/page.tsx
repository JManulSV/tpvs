import { redirect } from "next/navigation";
import { getAuthenticatedUser } from "@/features/auth/server/auth-session";
import { DeliveryScreen } from "@/features/deliveries/components/delivery-screen";
import { canEditDeliveryScreen } from "@/features/deliveries/utils";

export const instant = false;

export default async function DeliveryPage({
  params,
  searchParams,
}: {
  params: Promise<{ recordId: string }>;
  searchParams: Promise<{ mode?: string | string[] }>;
}) {
  const user = await getAuthenticatedUser();
  if (!user) redirect("/login?returnTo=%2Frecords");

  const { recordId } = await params;
  const { mode } = await searchParams;
  const id = Number(recordId);
  if (!Number.isInteger(id) || id < 1) redirect("/records");

  return (
    <DeliveryScreen
      canEdit={canEditDeliveryScreen(user.role, mode)}
      isEditor={user.role === "EDITOR"}
      isViewMode={mode === "view"}
      recordId={id}
      userName={user.name}
    />
  );
}
