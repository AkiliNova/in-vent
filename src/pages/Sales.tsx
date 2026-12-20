import { useEffect, useState } from "react";
import { Loader2, Search, CheckCircle2, XCircle, Clock, Copy, Banknote, Smartphone } from "lucide-react";
import Navigation from "@/components/Navigation";
import { Input } from "@/components/ui/input";
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription } from "@/components/ui/dialog";
import { toast } from "@/hooks/use-toast";
import { api, errorMessage, isMissingEndpoint, kes } from "@/lib/api";
import type { Page } from "@/lib/paging";
import Pager from "@/components/Pager";

interface Row {
  reference: string;
  pay_code: string | null;
  status: string;
  provider: string | null;
  receipt: string | null;
  failure_reason: string | null;
  total: number;
  fee_amount: number;
  net_amount: number;
  currency: string;
  buyer_name: string | null;
  buyer_email: string | null;
  buyer_phone: string | null;
  tickets_count: number;
  channel: string;
  event: { uuid: string | null; title: string | null } | null;
  paid_at: string | null;
  created_at: string;
}

interface Totals {
  online: { orders: number; amount: number };
  door: { orders: number; amount: number };
  failed: { orders: number; amount: number };
  platform_fees: number;
  net_from_tikooh: number;
}

interface Result {
  orders: Page<Row>;
  totals: Totals;
  fee_percent: number;
}

interface Detail {
  order: Row & {
    subtotal: number;
    discount_amount: number;
    items: { tier: string | null; unit_price: number; quantity: number }[];
    tickets: { code: string; holder_name: string | null; status: string }[];
  };
  attempts: {
    provider: string | null;
    amount: number;
    status: string;
    receipt: string | null;
    failure_reason: string | null;
    confirmed_at: string | null;
    created_at: string;
  }[];
}

const when = (d: string | null) =>
  d ? new Date(d).toLocaleString("en-KE", { day: "numeric", month: "short", hour: "numeric", minute: "2-digit" }) : "—";

const STATUS: Record<string, { label: string; className: string; Icon: typeof CheckCircle2 }> = {
  paid: { label: "Paid", className: "text-success", Icon: CheckCircle2 },
  failed: { label: "Did not pay", className: "text-destructive", Icon: XCircle },
  pending: { label: "Waiting", className: "text-amber-500", Icon: Clock },
  expired: { label: "Expired", className: "text-muted-foreground", Icon: Clock },
  cancelled: { label: "Cancelled", className: "text-muted-foreground", Icon: XCircle },
  refunded: { label: "Refunded", className: "text-muted-foreground", Icon: XCircle },
};

/**
 * An organiser's own sales.
 *
 * Built around the question asked at the gate — *this person says they paid,
 * did they?* — so the search box takes the phone number they paid from, in
 * whatever shape they say it, and the M-Pesa receipt is on every row.
 */
export default function Sales() {
  const [result, setResult] = useState<Result | null>(null);
  const [n, setN] = useState(1);
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [open, setOpen] = useState<Detail | null>(null);
  const [loading, setLoading] = useState(true);
  // This page can reach the server before the endpoint it needs does.
  const [absent, setAbsent] = useState(false);

  useEffect(() => {
    setLoading(true);
    const t = window.setTimeout(() => {
      const qs = new URLSearchParams({ page: String(n), q, status: status || "all" }).toString();
      api.get<Result>(`sales?${qs}`)
        .then((r) => { setResult(r); setAbsent(false); })
        .catch((e) => {
          if (isMissingEndpoint(e)) { setAbsent(true); return; }
          toast({ title: "Couldn't load sales", description: errorMessage(e), variant: "destructive" });
        })
        .finally(() => setLoading(false));
    }, 250);
    return () => window.clearTimeout(t);
  }, [n, q, status]);

  const show = async (r: Row) => {
    try {
      setOpen(await api.get<Detail>(`sales/${encodeURIComponent(r.reference)}`));
    } catch (e) {
      toast({ title: "Couldn't open that sale", description: errorMessage(e), variant: "destructive" });
    }
  };

  const copy = (text: string, what: string) => {
    navigator.clipboard?.writeText(text);
    toast({ title: `${what} copied` });
  };

  const t = result?.totals;

  return (
    <div className="min-h-screen bg-background">
      <Navigation />
      <main className="pt-24 pb-12 px-4 md:px-6">
        <div className="container mx-auto max-w-6xl space-y-6">
          <div>
            <h1 className="text-3xl font-bold text-foreground">Sales</h1>
            <p className="text-muted-foreground">
              Every ticket sold, with the M-Pesa code against it. Search by the number someone paid from to check
              whether their payment landed.
            </p>
          </div>

          {t && (
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
              <div className="glass rounded-2xl p-4">
                <div className="text-2xl font-bold tabular-nums text-foreground">{kes(t.online.amount)}</div>
                <div className="text-xs text-muted-foreground mt-0.5">Paid online · {t.online.orders} orders</div>
                {/* The fee spans both columns, so it is named as covering all
                    sales: only the online money is Tikooh's to pay out of. */}
                <div className="text-xs text-muted-foreground mt-1">
                  less {kes(t.platform_fees)} Tikooh fee on all sales → <span className="text-success">{kes(t.net_from_tikooh)}</span> payable to you
                </div>
              </div>
              <div className="glass rounded-2xl p-4">
                <div className="text-2xl font-bold tabular-nums text-foreground">{kes(t.door.amount)}</div>
                <div className="text-xs text-muted-foreground mt-0.5">Cash at the door · {t.door.orders} orders</div>
                <div className="text-xs text-muted-foreground mt-1">Already in your hand — its fee comes off the online balance</div>
              </div>
              <div className="glass rounded-2xl p-4">
                <div className="text-2xl font-bold tabular-nums text-foreground">
                  {kes(t.online.amount + t.door.amount)}
                </div>
                <div className="text-xs text-muted-foreground mt-0.5">Everything taken</div>
                <div className="text-xs text-muted-foreground mt-1">Online and cash together</div>
              </div>
              <div className="glass rounded-2xl p-4">
                <div className={`text-2xl font-bold tabular-nums ${t.failed.orders > 0 ? "text-destructive" : "text-foreground"}`}>
                  {kes(t.failed.amount)}
                </div>
                <div className="text-xs text-muted-foreground mt-0.5">Tried and failed · {t.failed.orders} orders</div>
                <div className="text-xs text-muted-foreground mt-1">Buyers who started but never paid</div>
              </div>
            </div>
          )}

          <div className="flex flex-wrap gap-2">
            <div className="relative flex-1 min-w-[260px]">
              <Search className="w-4 h-4 absolute left-3 top-3 text-muted-foreground" />
              <Input
                className="pl-9"
                placeholder="Phone number, name, email, reference or M-Pesa code"
                value={q}
                onChange={(e) => { setQ(e.target.value); setN(1); }}
              />
            </div>
            <select
              className="h-10 rounded-md border border-input bg-background px-3 text-sm"
              value={status}
              onChange={(e) => { setStatus(e.target.value); setN(1); }}
              aria-label="Status"
            >
              <option value="">Any status</option>
              <option value="paid">Paid</option>
              <option value="failed">Did not pay</option>
              <option value="pending">Waiting</option>
            </select>
          </div>

          {q.replace(/\D/g, "").length >= 7 && (
            <p className="text-xs text-muted-foreground -mt-3">
              Matching on the last 9 digits, so 0712…, +254712… and 712… all find the same person.
            </p>
          )}

          {absent ? (
            <div className="glass rounded-2xl p-12 text-center space-y-2">
              <Banknote className="w-8 h-8 text-muted-foreground mx-auto" />
              <p className="text-foreground font-medium">Not switched on yet.</p>
              <p className="text-sm text-muted-foreground">
                Checking a payment by phone number is nearly ready — it needs the next server update.
              </p>
            </div>
          ) : loading && !result ? (
            <div className="flex justify-center py-16"><Loader2 className="w-6 h-6 animate-spin text-primary" /></div>
          ) : !result || result.orders.data.length === 0 ? (
            <div className="glass rounded-2xl p-12 text-center text-muted-foreground">
              {q ? `Nothing matches "${q}".` : "No sales yet."}
            </div>
          ) : (
            <div className="glass rounded-2xl overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="text-left text-muted-foreground border-b border-border">
                  <tr>
                    <th className="px-4 py-3 font-medium">When</th>
                    <th className="px-4 py-3 font-medium">Buyer</th>
                    <th className="px-4 py-3 font-medium">M-Pesa code</th>
                    <th className="px-4 py-3 font-medium text-right">Amount</th>
                    <th className="px-4 py-3 font-medium">Status</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border">
                  {result.orders.data.map((r) => {
                    const s = STATUS[r.status] ?? { label: r.status, className: "text-muted-foreground", Icon: Clock };
                    return (
                      <tr key={r.reference} className="hover:bg-muted/40 cursor-pointer" onClick={() => show(r)}>
                        <td className="px-4 py-3 text-muted-foreground whitespace-nowrap">{when(r.paid_at ?? r.created_at)}</td>
                        <td className="px-4 py-3">
                          <div className="text-foreground">{r.buyer_name || "—"}</div>
                          <div className="text-xs text-muted-foreground">{r.buyer_phone || r.buyer_email || r.reference}</div>
                        </td>
                        <td className="px-4 py-3">
                          {r.receipt ? (
                            <button
                              onClick={(e) => { e.stopPropagation(); copy(r.receipt!, "M-Pesa code"); }}
                              className="inline-flex items-center gap-1.5 font-mono text-xs text-foreground hover:text-primary"
                            >
                              {r.receipt} <Copy className="w-3 h-3" />
                            </button>
                          ) : r.channel === "door" ? (
                            <span className="inline-flex items-center gap-1.5 text-xs text-muted-foreground">
                              <Banknote className="w-3.5 h-3.5" /> Cash at the door
                            </span>
                          ) : (
                            <span className="text-xs text-muted-foreground">—</span>
                          )}
                        </td>
                        <td className="px-4 py-3 text-right tabular-nums text-foreground whitespace-nowrap">
                          {kes(r.total)}
                          {r.fee_amount > 0 && (
                            <div className="text-xs text-muted-foreground">{kes(r.net_amount)} yours</div>
                          )}
                        </td>
                        <td className="px-4 py-3">
                          <span className={`inline-flex items-center gap-1 ${s.className}`}>
                            <s.Icon className="w-3.5 h-3.5" /> {s.label}
                          </span>
                          {r.failure_reason && (
                            <div className="text-xs text-muted-foreground max-w-[200px] truncate">{r.failure_reason}</div>
                          )}
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}

          {result && <Pager page={result.orders} onChange={setN} noun="sales" />}
        </div>
      </main>

      <Dialog open={!!open} onOpenChange={(o) => !o && setOpen(null)}>
        <DialogContent className="max-w-xl max-h-[92vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle className="pr-6">{open?.order.buyer_name || "Sale"}</DialogTitle>
            <DialogDescription>
              {open?.order.event?.title} · {open && when(open.order.paid_at ?? open.order.created_at)}
            </DialogDescription>
          </DialogHeader>

          {open && (
            <div className="space-y-4">
              {open.order.receipt && (
                <div className="rounded-xl border border-success/40 bg-success/10 p-3">
                  <div className="text-xs text-muted-foreground">M-Pesa confirmation</div>
                  <button
                    onClick={() => copy(open.order.receipt!, "M-Pesa code")}
                    className="inline-flex items-center gap-2 font-mono font-semibold text-foreground hover:text-primary"
                  >
                    {open.order.receipt} <Copy className="w-3.5 h-3.5" />
                  </button>
                  <div className="text-xs text-muted-foreground mt-1">
                    This is the code on the buyer&apos;s own M-Pesa message. If it matches, the money reached Tikooh.
                  </div>
                </div>
              )}

              <dl className="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                <dt className="text-muted-foreground">Phone</dt>
                <dd className="text-foreground">{open.order.buyer_phone || "—"}</dd>
                <dt className="text-muted-foreground">Email</dt>
                <dd className="text-foreground break-all">{open.order.buyer_email || "—"}</dd>
                <dt className="text-muted-foreground">Reference</dt>
                <dd className="font-mono text-xs text-foreground">{open.order.reference}</dd>
                <dt className="text-muted-foreground">Paid</dt>
                <dd className="text-foreground">{kes(open.order.total)}</dd>
                {open.order.fee_amount > 0 && (
                  <>
                    <dt className="text-muted-foreground">Tikooh fee</dt>
                    <dd className="text-foreground">−{kes(open.order.fee_amount)}</dd>
                    <dt className="text-muted-foreground">Yours</dt>
                    <dd className="text-success font-semibold">{kes(open.order.net_amount)}</dd>
                  </>
                )}
                <dt className="text-muted-foreground">How</dt>
                <dd className="text-foreground">
                  {open.order.channel === "door" ? "Cash at the door" : open.order.provider === "kopokopo" ? "M-Pesa" : open.order.provider || "—"}
                </dd>
              </dl>

              {open.order.tickets.length > 0 && (
                <div>
                  <div className="text-sm font-medium text-foreground mb-1.5">
                    {open.order.tickets.length} ticket{open.order.tickets.length === 1 ? "" : "s"}
                  </div>
                  <div className="space-y-1">
                    {open.order.tickets.map((tk) => (
                      <div key={tk.code} className="flex justify-between text-xs">
                        <span className="font-mono text-muted-foreground">{tk.code}</span>
                        <span className="text-foreground">{tk.holder_name || "—"}</span>
                        <span className="text-muted-foreground">{tk.status}</span>
                      </div>
                    ))}
                  </div>
                </div>
              )}

              {open.attempts.length > 1 && (
                <div>
                  <div className="text-sm font-medium text-foreground mb-1.5">Attempts</div>
                  <div className="space-y-1.5">
                    {open.attempts.map((a, i) => (
                      <div key={i} className="flex items-start gap-2 text-xs">
                        <Smartphone className="w-3.5 h-3.5 mt-0.5 text-muted-foreground shrink-0" />
                        <div>
                          <span className="text-foreground">{when(a.created_at)} · {kes(a.amount)} · {a.status}</span>
                          {a.receipt && <span className="font-mono text-muted-foreground"> · {a.receipt}</span>}
                          {a.failure_reason && <div className="text-muted-foreground">{a.failure_reason}</div>}
                        </div>
                      </div>
                    ))}
                  </div>
                </div>
              )}
            </div>
          )}
        </DialogContent>
      </Dialog>
    </div>
  );
}
