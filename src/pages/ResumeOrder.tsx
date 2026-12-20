import { useEffect, useRef, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { QRCodeSVG } from "qrcode.react";
import { CheckCircle2, Clock, Hash, Loader2, Smartphone } from "lucide-react";
import Navigation from "@/components/Navigation";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import RetryNotice from "@/components/checkout/RetryNotice";
import { OrderStatus, holdLeft } from "@/components/checkout/payment";
import { api, errorMessage, kes } from "@/lib/api";

/**
 * Finish an order you started earlier — the page the recovery SMS points at.
 *
 * A buyer who got this far already chose their tickets and typed their
 * details, so this asks for nothing again: it shows what they were buying and
 * puts the M-Pesa prompt one tap away.
 */
export default function ResumeOrder() {
  const { reference } = useParams();
  const [status, setStatus] = useState<OrderStatus | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [phone, setPhone] = useState("");
  const [busy, setBusy] = useState(false);
  const [sent, setSent] = useState(false);
  const [left, setLeft] = useState<string | null>(null);
  const poller = useRef<number>();

  const load = async () => {
    try {
      const s = await api.get<OrderStatus>(`public/orders/${reference}`);
      setStatus(s);
      setLeft(holdLeft(s.expires_at));
      return s;
    } catch (e) {
      setLoadError(errorMessage(e));
      return null;
    }
  };

  useEffect(() => {
    load();
    return () => window.clearInterval(poller.current);
  }, [reference]); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    const t = window.setInterval(() => setLeft(holdLeft(status?.expires_at)), 1000);
    return () => window.clearInterval(t);
  }, [status?.expires_at]);

  const poll = () => {
    window.clearInterval(poller.current);
    const started = Date.now();
    poller.current = window.setInterval(async () => {
      const s = await load();
      if (!s || s.status === "paid" || Date.now() - started > 10 * 60_000) window.clearInterval(poller.current);
    }, 4000);
  };

  const pay = async () => {
    if (!status?.stk_provider) return;
    setBusy(true);
    setError(null);
    setStatus((s) => (s ? { ...s, failure: null } : s));
    try {
      // No phone sent means "use the number I gave at checkout".
      await api.post(`public/orders/${reference}/pay/${status.stk_provider}`, phone ? { phone } : {});
      setSent(true);
      poll();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const rebuild = async () => {
    setBusy(true);
    setError(null);
    try {
      const fresh = await api.post<{ reference: string }>(`public/orders/${reference}/rebuild`, {});
      // The new order has its own reference; carry on there.
      window.location.href = `/pay/${fresh.reference}`;
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const tickets = status?.items?.reduce((n, i) => n + i.quantity, 0) ?? 0;

  return (
    <div className="min-h-screen bg-background">
      <Navigation />
      <main className="pt-28 pb-16 px-4">
        <div className="container mx-auto max-w-md glass rounded-2xl p-6 space-y-4">
          {loadError ? (
            <div className="text-center space-y-3">
              <p className="text-muted-foreground">We couldn't find that order.</p>
              <Button asChild variant="secondary"><Link to="/search-events">Browse events</Link></Button>
            </div>
          ) : !status ? (
            <div className="text-center py-8"><Loader2 className="w-6 h-6 animate-spin text-primary mx-auto" /></div>
          ) : status.status === "paid" ? (
            <div className="space-y-4 text-center">
              <CheckCircle2 className="w-10 h-10 text-success mx-auto" />
              <h1 className="text-2xl font-bold text-foreground">You're going to {status.event?.title}</h1>
              <p className="text-sm text-muted-foreground">Show these at the gate.</p>
              <div className="grid grid-cols-2 gap-3">
                {status.tickets.map((t) => (
                  <div key={t.code} className="bg-white rounded-xl p-3">
                    <QRCodeSVG value={t.code} size={110} className="mx-auto" />
                    <div className="font-mono text-[10px] text-black mt-1 break-all">{t.code}</div>
                  </div>
                ))}
              </div>
              <Link to="/my-tickets" className="text-sm text-primary hover:underline">Find your tickets later</Link>
            </div>
          ) : (
            <>
              <div className="space-y-1">
                <h1 className="text-xl font-bold text-foreground">
                  {status.buyer.first_name ? `${status.buyer.first_name}, finish your order` : "Finish your order"}
                </h1>
                <p className="text-sm text-muted-foreground">
                  {tickets} {tickets === 1 ? "ticket" : "tickets"} for {status.event?.title}
                </p>
              </div>

              <div className="rounded-xl bg-secondary/60 p-4 space-y-1 text-sm">
                {status.items.map((i) => (
                  <div key={i.tier_name} className="flex justify-between">
                    <span className="text-muted-foreground">{i.quantity} × {i.tier_name}</span>
                  </div>
                ))}
                <div className="flex justify-between pt-2 border-t border-border font-semibold text-foreground">
                  <span>Total</span><span>{kes(status.total)}</span>
                </div>
              </div>

              {status.failure && (
                <RetryNotice status={status} onRetry={pay} onRebuild={rebuild} busy={busy} />
              )}

              {status.can_retry ? (
                <div className="space-y-3">
                  {sent && !status.failure ? (
                    <div className="flex items-center gap-2 text-sm text-muted-foreground">
                      <Loader2 className="w-4 h-4 animate-spin" /> Check your phone and enter your M-Pesa PIN.
                    </div>
                  ) : !status.failure && (
                    <>
                      <div className="space-y-1.5">
                        <Label htmlFor="ph">M-Pesa number</Label>
                        <Input id="ph" type="tel" inputMode="tel"
                          placeholder={status.buyer.phone_hint ? `Using ${status.buyer.phone_hint}` : "0712 345 678"}
                          value={phone} onChange={(e) => setPhone(e.target.value)} />
                        <p className="text-xs text-muted-foreground">
                          Leave it as it is to use the number you gave before.
                        </p>
                      </div>
                      <Button onClick={pay} disabled={busy} className="w-full">
                        {busy ? <Loader2 className="w-4 h-4 mr-2 animate-spin" /> : <Smartphone className="w-4 h-4 mr-2" />}
                        Pay {kes(status.total)}
                      </Button>
                    </>
                  )}
                  {left && (
                    <p className="flex items-center gap-1 text-xs text-muted-foreground">
                      <Clock className="w-3 h-3" /> Your tickets are held for {left}
                    </p>
                  )}
                </div>
              ) : !status.failure && status.can_rebuild ? (
                <div className="space-y-3">
                  <p className="text-sm text-muted-foreground">The hold on these tickets ran out, but nothing is lost — start the same order again.</p>
                  <Button onClick={rebuild} disabled={busy} className="w-full">
                    {busy ? <Loader2 className="w-4 h-4 mr-2 animate-spin" /> : null}
                    Start the same order again
                  </Button>
                </div>
              ) : null}

              {status.paybill && (
                <div className="rounded-xl bg-secondary/60 p-4 space-y-2 text-sm">
                  <div className="flex items-center gap-2 font-medium text-foreground"><Hash className="w-4 h-4 text-primary" /> Or pay via Paybill</div>
                  <dl className="grid grid-cols-2 gap-y-1">
                    <dt className="text-muted-foreground">Business no.</dt><dd className="font-mono text-foreground">{status.paybill}</dd>
                    <dt className="text-muted-foreground">Account no.</dt><dd className="font-mono text-foreground text-base font-bold">{status.pay_code}</dd>
                    <dt className="text-muted-foreground">Amount</dt><dd className="font-mono text-foreground">{Math.ceil(Number(status.total))}</dd>
                  </dl>
                </div>
              )}

              {error && <p className="text-sm text-destructive">{error}</p>}
            </>
          )}
        </div>
      </main>
    </div>
  );
}
