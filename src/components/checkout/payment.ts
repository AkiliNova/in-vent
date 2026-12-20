/** Shared shape of the public order-status endpoint, used by every checkout surface. */
export interface OrderStatus {
  reference: string;
  pay_code: string;
  paybill: string | null;
  stk_provider: "mpesa" | "kopokopo" | null;
  status: "pending" | "paid" | "failed" | "expired" | "cancelled" | "refunded";
  total: string;
  currency: string;
  event: { uuid: string; title: string; start_date: string } | null;
  tickets: { code: string; holder_name: string | null; status: string }[];
  expires_at: string | null;
  can_retry: boolean;
  attempts_left: number;
  can_rebuild: boolean;
  failure: { reason: string; advice: string; action: string } | null;
  buyer: { first_name: string | null; phone_hint: string | null };
  items: { tier_name: string; quantity: number }[];
}

/** Minutes:seconds left on a ticket hold, or null once it has gone. */
export const holdLeft = (expiresAt: string | null | undefined): string | null => {
  if (!expiresAt) return null;
  const ms = new Date(expiresAt).getTime() - Date.now();
  if (ms <= 0) return null;
  const total = Math.floor(ms / 1000);
  return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, "0")}`;
};
