import { useEffect, useRef, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { QRCodeSVG } from "qrcode.react";
import { CheckCircle2, Loader2 } from "lucide-react";
import Navigation from "@/components/Navigation";
import RetryNotice from "@/components/checkout/RetryNotice";
import { OrderStatus } from "@/components/checkout/payment";
import { api, errorMessage } from "@/lib/api";

/** Where Pesapal sends buyers back to. The API confirms with the provider. */
export default function PaymentResponsePage() {
  const [params] = useSearchParams();
  const reference = params.get("OrderMerchantReference") || params.get("reference");
  const [s, setS] = useState<OrderStatus | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const timer = useRef<number>();

  const load = async () => {
    if (!reference) return null;
    try {
      const r = await api.get<OrderStatus>(`public/orders/${reference}`);
      setS(r);
      return r;
    } catch {
      return null;
    }
  };

  useEffect(() => {
    if (!reference) return;
    let tries = 0;
    const tick = async () => {
      const r = await load();
      // Keep polling while the payment is genuinely still in flight — a failed
      // attempt that the buyer can retry is not a reason to stop.
      if (r && r.status === "pending" && !r.failure && ++tries < 40) {
        timer.current = window.setTimeout(tick, 3000);
      }
    };
    timer.current = window.setTimeout(tick, 0);
    return () => window.clearTimeout(timer.current);
  }, [reference]); // eslint-disable-line react-hooks/exhaustive-deps

  const retry = async () => {
    if (!s?.stk_provider || !reference) return;
    setBusy(true);
    setError(null);
    setS((p) => (p ? { ...p, failure: null } : p));
    try {
      await api.post(`public/orders/${reference}/pay/${s.stk_provider}`, {});
      timer.current = window.setTimeout(load, 3000);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const rebuild = async () => {
    if (!reference) return;
    setBusy(true);
    setError(null);
    try {
      const fresh = await api.post<{ reference: string }>(`public/orders/${reference}/rebuild`, {});
      window.location.href = `/pay/${fresh.reference}`;
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="min-h-screen bg-background">
      <Navigation />
      <main className="pt-28 px-4">
        <div className="container mx-auto max-w-md glass rounded-2xl p-6 text-center space-y-4">
          {!reference ? <p className="text-muted-foreground">No order reference in this link.</p>
            : !s || (s.status === "pending" && !s.failure) ? (
              <><Loader2 className="w-8 h-8 animate-spin text-primary mx-auto" /><p className="text-muted-foreground">Confirming your payment…</p></>
            ) : s.status === "paid" ? (
              <>
                <CheckCircle2 className="w-10 h-10 text-success mx-auto" />
                <h1 className="text-2xl font-bold text-foreground">You're going to {s.event?.title}</h1>
                <div className="grid grid-cols-2 gap-3">
                  {s.tickets.map((t) => (
                    <div key={t.code} className="bg-white rounded-xl p-3"><QRCodeSVG value={t.code} size={110} className="mx-auto" />
                      <div className="font-mono text-[10px] text-black mt-1 break-all">{t.code}</div></div>
                  ))}
                </div>
                <Link to="/my-tickets" className="text-sm text-primary hover:underline">Find your tickets later</Link>
              </>
            ) : (
              <div className="text-left space-y-3">
                <RetryNotice status={s} onRetry={retry} onRebuild={rebuild} busy={busy} />
                {error && <p className="text-sm text-destructive">{error}</p>}
                {s.event && (
                  <Link to={`/e/${s.event.uuid}`} className="block text-sm text-primary hover:underline">
                    Back to {s.event.title}
                  </Link>
                )}
              </div>
            )}
        </div>
      </main>
    </div>
  );
}
