import { useEffect, useState } from "react";
import { Navigate } from "react-router-dom";
import {
  Loader2, Search, CheckCircle2, XCircle, Clock, Copy, Smartphone, CreditCard, Receipt, RotateCcw,
} from "lucide-react";
import Navigation from "@/components/Navigation";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription } from "@/components/ui/dialog";
import { toast } from "@/hooks/use-toast";
import { useAuth } from "@/context/AuthContext";
import { api, errorMessage, kes } from "@/lib/api";
import type { Page } from "@/lib/paging";
import Pager from "@/components/Pager";
import ConversionPanel from "@/components/admin/ConversionPanel";

interface Row {
  id: number;
  reference: string;
  pay_code: string | null;
  status: string;
  provider: string | null;
  provider_reference: string | null;
  receipt: string | null;
  provider_account: string | null;
  failure_reason: string | null;
  attempts_count: number;
  total: number;
  fee_amount: number;
  currency: string;
  buyer_name: string | null;
  buyer_email: string | null;
  buyer_phone: string | null;
  tickets_count: number;
  organiser: { id: number | null; name: string | null };
  event: { id: number | null; uuid: string | null; title: string | null; start_date: string | null };
  paid_at: string | null;
  created_at: string;
}

interface Attempt {
  id: number;
  provider: string | null;
  provider_reference: string | null;
  provider_account: string | null;
  amount: number;
  currency: string;
  status: string;
  failure_reason: string | null;
  confirmed_at: string | null;
  created_at: string;
  raw_response: unknown;
}

interface Detail {
  order: Row & {
    subtotal: number;
    discount_amount: number;
    items: { tier: string | null; unit_price: number; quantity: number }[];
    tickets: { code: string; holder_name: string | null; status: string }[];
    expires_at: string | null;
    metadata: unknown;
  };
  attempts: Attempt[];
  wallet_entries: { id: number; type: string; amount: string; description: string | null; created_at: string }[];
  collected_directly: boolean;
}

interface Totals {
  collected: number;
  fees: number;
  paid_count: number;
  pending_count: number;
  failed_count: number;
}

/** An event the admin can narrow this page down to. */
interface EventOption {
  event_id: number;
  uuid: string;
  title: string;
  organiser: string | null;
  start_date: string | null;
  orders_count: number;
  gross: number;
}

const when = (d: string | null) =>
  d ? new Date(d).toLocaleString("en-KE", { day: "numeric", month: "short", hour: "numeric", minute: "2-digit" }) : "—";

const PROVIDER: Record<string, string> = {
  mpesa: "M-Pesa (Daraja)", kopokopo: "Kopo Kopo", pesapal: "PesaPal", manual: "Recorded by hand", free: "Free ticket",
};

/** Paid / pending / failed, in the same words the organiser sees. */
function Status({ value }: { value: string }) {
  if (value === "paid") return <span className="inline-flex items-center gap-1 text-success"><CheckCircle2 className="w-3.5 h-3.5" /> Paid</span>;
  if (value === "pending") return <span className="inline-flex items-center gap-1 text-yellow-500"><Clock className="w-3.5 h-3.5" /> Pending</span>;
  if (value === "refunded") return <span className="inline-flex items-center gap-1 text-violet-400"><RotateCcw className="w-3.5 h-3.5" /> Refunded</span>;
  return <span className="inline-flex items-center gap-1 text-destructive"><XCircle className="w-3.5 h-3.5" /> {value === "failed" ? "Failed" : value}</span>;
}

/** A reference you can click to copy — the whole point of this screen. */
function Ref({ label, value, mono = true }: { label: string; value: string | null | undefined; mono?: boolean }) {
  if (!value) return null;

  return (
    <button
      type="button"
      onClick={(e) => {
        e.stopPropagation();
        navigator.clipboard?.writeText(value).then(
          () => toast({ title: `${label} copied`, description: value }),
          () => toast({ title: "Couldn't copy", variant: "destructive" }),
        );
      }}
      className="group inline-flex items-center gap-1.5 text-left"
      title={`Copy ${label.toLowerCase()}`}
    >
      <span className={mono ? "font-mono text-xs" : "text-xs"}>{value}</span>
      <Copy className="w-3 h-3 opacity-0 group-hover:opacity-60 shrink-0" />
    </button>
  );
}

export default function AdminPayments() {
  const { user } = useAuth();
  const [page, setPage] = useState<Page<Row> | null>(null);
  const [totals, setTotals] = useState<Totals | null>(null);
  const [n, setN] = useState(1);
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("all");
  const [provider, setProvider] = useState("all");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [open, setOpen] = useState<Detail | null>(null);
  const [opening, setOpening] = useState<string | null>(null);
  const [raw, setRaw] = useState<number | null>(null);
  const [eventId, setEventId] = useState("");
  const [events, setEvents] = useState<EventOption[]>([]);

  // Only events that have taken money, so the picker is a list of things
  // worth looking at rather than the whole calendar.
  useEffect(() => {
    api.get<{ events: EventOption[] }>("admin/payments/events")
      .then((r) => setEvents(r.events))
      .catch(() => setEvents([]));
  }, []);

  useEffect(() => {
    const t = window.setTimeout(() => {
      const qs = new URLSearchParams({ page: String(n), per_page: "25", status, provider });
      if (q.trim()) qs.set("q", q.trim());
      if (from) qs.set("from", from);
      if (to) qs.set("to", to);
      if (eventId) qs.set("event_id", eventId);

      api.get<{ orders: Page<Row>; totals: Totals }>(`admin/payments?${qs.toString()}`)
        .then((r) => { setPage(r.orders); setTotals(r.totals); })
        .catch((e) => toast({ title: "Couldn't load payments", description: errorMessage(e), variant: "destructive" }));
    }, 250);

    return () => window.clearTimeout(t);
  }, [n, q, status, provider, from, to, eventId]);

  const show = async (r: Row) => {
    setOpening(r.reference);
    try {
      setOpen(await api.get<Detail>(`admin/payments/${encodeURIComponent(r.reference)}`));
    } catch (e) {
      toast({ title: "Couldn't open payment", description: errorMessage(e), variant: "destructive" });
    } finally {
      setOpening(null);
    }
  };

  if (user?.role !== "super_admin") return <Navigate to="/dashboard" replace />;

  const select = "h-10 rounded-md border border-input bg-background px-3 text-sm";
  const filter = (set: (v: string) => void) => (e: React.ChangeEvent<HTMLSelectElement>) => { set(e.target.value); setN(1); };

  return (
    <div className="min-h-screen bg-background">
      <Navigation />
      <main className="pt-24 pb-12 px-4 md:px-6">
        <div className="container mx-auto max-w-7xl space-y-6">
          <div>
            <h1 className="text-3xl font-bold text-foreground">Payments</h1>
            <p className="text-muted-foreground">
              Every payment across every organiser, with the references behind it. Search by our reference, the
              M-Pesa receipt, the provider's own id, or the buyer's phone or email.
            </p>
          </div>

          {totals && (
            <div className="grid grid-cols-2 md:grid-cols-5 gap-3">
              {[
                { label: "Collected", value: kes(totals.collected) },
                { label: "Platform fees", value: kes(totals.fees) },
                { label: "Paid", value: totals.paid_count.toLocaleString() },
                { label: "Pending", value: totals.pending_count.toLocaleString() },
                { label: "Failed", value: totals.failed_count.toLocaleString(), bad: totals.failed_count > 0 },
              ].map((s) => (
                <div key={s.label} className={`glass rounded-2xl p-4 ${s.bad ? "border-destructive/40" : ""}`}>
                  <div className={`text-xl font-bold tabular-nums ${s.bad ? "text-destructive" : "text-foreground"}`}>{s.value}</div>
                  <div className="text-xs text-muted-foreground mt-0.5">{s.label}</div>
                </div>
              ))}
            </div>
          )}

          {/* Everything below follows the event chosen here, the panel included. */}
          {events.length > 0 && (
            <div className="flex flex-wrap items-center gap-2">
              <label htmlFor="ev" className="text-sm text-muted-foreground shrink-0">Event</label>
              <select
                id="ev"
                className="h-10 flex-1 min-w-[260px] rounded-md border border-input bg-background px-3 text-sm"
                value={eventId}
                onChange={(e) => { setEventId(e.target.value); setN(1); }}
              >
                <option value="">Every event</option>
                {events.map((e) => (
                  <option key={e.event_id} value={String(e.event_id)}>
                    {e.title}
                    {e.organiser ? ` — ${e.organiser}` : ""}
                    {/* An event with attempts but nothing collected is the most
                        interesting row on this screen, so say so rather than
                        showing a bare KES 0. */}
                    {e.gross > 0
                      ? ` · ${kes(e.gross)}`
                      : ` · ${e.orders_count} tried, none paid`}
                  </option>
                ))}
              </select>
              {eventId && (
                <Button size="sm" variant="outline" onClick={() => { setEventId(""); setN(1); }}>
                  Clear
                </Button>
              )}
            </div>
          )}

          <ConversionPanel eventId={eventId || undefined} />

          <div className="flex flex-wrap gap-2">
            <div className="relative flex-1 min-w-[240px]">
              <Search className="w-4 h-4 absolute left-3 top-3 text-muted-foreground" />
              <Input className="pl-9" placeholder="Reference, receipt, phone or email" value={q}
                onChange={(e) => { setQ(e.target.value); setN(1); }} />
            </div>
            <select className={select} value={status} onChange={filter(setStatus)} aria-label="Status">
              <option value="all">Any status</option>
              <option value="paid">Paid</option>
              <option value="pending">Pending</option>
              <option value="failed">Failed</option>
              <option value="refunded">Refunded</option>
              <option value="expired">Expired</option>
              <option value="cancelled">Cancelled</option>
            </select>
            <select className={select} value={provider} onChange={filter(setProvider)} aria-label="Provider">
              <option value="all">Any provider</option>
              <option value="kopokopo">Kopo Kopo</option>
              <option value="mpesa">M-Pesa (Daraja)</option>
              <option value="pesapal">PesaPal</option>
              <option value="manual">Recorded by hand</option>
            </select>
            <input type="date" className={select} value={from} onChange={(e) => { setFrom(e.target.value); setN(1); }} aria-label="From" />
            <input type="date" className={select} value={to} onChange={(e) => { setTo(e.target.value); setN(1); }} aria-label="To" />
          </div>

          {!page ? (
            <div className="flex justify-center py-16"><Loader2 className="w-6 h-6 animate-spin text-primary" /></div>
          ) : page.data.length === 0 ? (
            <div className="glass rounded-2xl p-12 text-center text-muted-foreground">No payments match.</div>
          ) : (
            <>
              <div className="glass rounded-2xl overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="text-left text-muted-foreground border-b border-border">
                    <tr>
                      <th className="px-4 py-3 font-medium">When</th>
                      <th className="px-4 py-3 font-medium">Reference</th>
                      <th className="px-4 py-3 font-medium">Buyer</th>
                      <th className="px-4 py-3 font-medium">Event · organiser</th>
                      <th className="px-4 py-3 font-medium">Provider &amp; receipt</th>
                      <th className="px-4 py-3 font-medium text-right">Amount</th>
                      <th className="px-4 py-3 font-medium">Status</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-border">
                    {page.data.map((r) => (
                      <tr key={r.id} className="hover:bg-muted/40 cursor-pointer align-top" onClick={() => show(r)}>
                        <td className="px-4 py-3 text-muted-foreground whitespace-nowrap">{when(r.paid_at ?? r.created_at)}</td>
                        <td className="px-4 py-3">
                          <Ref label="Reference" value={r.reference} />
                          {r.pay_code && <div className="text-xs text-muted-foreground">Pay code {r.pay_code}</div>}
                        </td>
                        <td className="px-4 py-3">
                          <div className="text-foreground truncate max-w-[160px]">{r.buyer_name ?? "—"}</div>
                          <div className="text-xs text-muted-foreground">{r.buyer_phone ?? r.buyer_email}</div>
                        </td>
                        <td className="px-4 py-3">
                          <div className="text-foreground truncate max-w-[200px]">{r.event.title ?? "—"}</div>
                          <div className="text-xs text-muted-foreground truncate max-w-[200px]">{r.organiser.name ?? `Organiser #${r.organiser.id}`}</div>
                        </td>
                        <td className="px-4 py-3">
                          <div className="text-xs text-muted-foreground">{PROVIDER[r.provider ?? ""] ?? r.provider ?? "—"}</div>
                          {r.receipt
                            ? <Ref label="M-Pesa receipt" value={r.receipt} />
                            : <Ref label="Provider reference" value={r.provider_reference} />}
                          {r.failure_reason && <div className="text-xs text-destructive max-w-[220px]">{r.failure_reason}</div>}
                        </td>
                        <td className="px-4 py-3 text-right whitespace-nowrap">
                          <div className="text-foreground tabular-nums">{kes(r.total)}</div>
                          {r.fee_amount > 0 && <div className="text-xs text-muted-foreground tabular-nums">fee {kes(r.fee_amount)}</div>}
                        </td>
                        <td className="px-4 py-3 whitespace-nowrap">
                          <Status value={r.status} />
                          {opening === r.reference && <Loader2 className="w-3.5 h-3.5 animate-spin text-primary mt-1" />}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <Pager page={page} onChange={setN} noun="payments" />
            </>
          )}
        </div>
      </main>

      <Dialog open={!!open} onOpenChange={(v) => { if (!v) { setOpen(null); setRaw(null); } }}>
        <DialogContent className="max-w-2xl max-h-[85vh] overflow-y-auto">
          {open && (
            <>
              <DialogHeader>
                <DialogTitle className="flex items-center gap-2">
                  <Receipt className="w-4 h-4 text-primary" /> {open.order.reference}
                </DialogTitle>
                <DialogDescription>
                  {open.order.event.title ?? "—"} · {open.order.organiser.name ?? `Organiser #${open.order.organiser.id}`}
                </DialogDescription>
              </DialogHeader>

              <div className="space-y-5 text-sm">
                <div className="grid grid-cols-2 gap-3">
                  {[
                    ["Status", <Status key="s" value={open.order.status} />],
                    ["Provider", PROVIDER[open.order.provider ?? ""] ?? open.order.provider ?? "—"],
                    ["Total", kes(open.order.total)],
                    ["Platform fee", kes(open.order.fee_amount)],
                    ["Created", when(open.order.created_at)],
                    ["Paid", when(open.order.paid_at)],
                  ].map(([label, value]) => (
                    <div key={String(label)} className="glass rounded-xl p-3">
                      <div className="text-xs text-muted-foreground">{label}</div>
                      <div className="text-foreground mt-0.5">{value}</div>
                    </div>
                  ))}
                </div>

                <section>
                  <h3 className="font-semibold text-foreground mb-2">References</h3>
                  <dl className="glass rounded-xl p-3 space-y-2">
                    {[
                      ["Our reference", open.order.reference],
                      ["Pay code", open.order.pay_code],
                      ["Provider request id", open.order.provider_reference],
                      ["M-Pesa receipt", open.order.receipt],
                      ["Till / paybill", open.order.provider_account],
                    ].map(([label, value]) => (
                      <div key={label as string} className="flex items-baseline justify-between gap-3">
                        <dt className="text-xs text-muted-foreground shrink-0">{label}</dt>
                        <dd className="text-right">{value ? <Ref label={label as string} value={value as string} /> : <span className="text-xs text-muted-foreground">—</span>}</dd>
                      </div>
                    ))}
                  </dl>
                </section>

                <section>
                  <h3 className="font-semibold text-foreground mb-2">Buyer</h3>
                  <div className="glass rounded-xl p-3 space-y-1">
                    <div className="text-foreground">{open.order.buyer_name ?? "—"}</div>
                    <div className="text-xs text-muted-foreground flex flex-wrap gap-x-4">
                      {open.order.buyer_phone && <span className="inline-flex items-center gap-1"><Smartphone className="w-3 h-3" /> {open.order.buyer_phone}</span>}
                      {open.order.buyer_email && <span>{open.order.buyer_email}</span>}
                    </div>
                    <div className="text-xs text-muted-foreground">
                      {open.order.items.map((i) => `${i.quantity} × ${i.tier ?? "ticket"}`).join(", ") || "No items"}
                      {open.order.discount_amount > 0 && ` · discount ${kes(open.order.discount_amount)}`}
                    </div>
                  </div>
                </section>

                <section>
                  <h3 className="font-semibold text-foreground mb-2">
                    Attempts <span className="text-xs font-normal text-muted-foreground">({open.attempts.length})</span>
                  </h3>
                  {open.attempts.length === 0 ? (
                    <div className="glass rounded-xl p-3 text-xs text-muted-foreground">
                      No attempt was recorded. Older failures were not stored, and free or hand-recorded orders never reach a provider.
                    </div>
                  ) : (
                    <div className="space-y-2">
                      {open.attempts.map((a) => (
                        <div key={a.id} className="glass rounded-xl p-3">
                          <div className="flex items-center justify-between gap-2">
                            <div className="flex items-center gap-2">
                              <CreditCard className="w-3.5 h-3.5 text-primary" />
                              <span className="text-foreground">{PROVIDER[a.provider ?? ""] ?? a.provider}</span>
                              <Status value={a.status === "completed" ? "paid" : a.status} />
                            </div>
                            <span className="text-xs text-muted-foreground">{when(a.created_at)}</span>
                          </div>
                          <div className="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1">
                            <Ref label="Reference" value={a.provider_reference} />
                            {a.provider_account && <span className="text-xs text-muted-foreground">till {a.provider_account}</span>}
                            <span className="text-xs text-muted-foreground tabular-nums">{kes(a.amount)}</span>
                          </div>
                          {a.failure_reason && <div className="text-xs text-destructive mt-1">{a.failure_reason}</div>}
                          {a.raw_response != null && (
                            <>
                              <button type="button" className="text-xs text-primary mt-2 hover:underline"
                                onClick={() => setRaw(raw === a.id ? null : a.id)}>
                                {raw === a.id ? "Hide" : "Show"} what the provider sent
                              </button>
                              {raw === a.id && (
                                <pre className="mt-2 max-h-56 overflow-auto rounded-lg bg-muted/60 p-2 text-[11px] leading-relaxed">
                                  {JSON.stringify(a.raw_response, null, 2)}
                                </pre>
                              )}
                            </>
                          )}
                        </div>
                      ))}
                    </div>
                  )}
                </section>

                <section>
                  <h3 className="font-semibold text-foreground mb-2">Where the money went</h3>
                  {open.collected_directly ? (
                    <div className="glass rounded-xl p-3 text-xs text-muted-foreground">
                      Collected straight into the organiser's own Kopo Kopo till
                      {open.order.provider_account ? ` (${open.order.provider_account})` : ""}. Tikooh never held this
                      money, so there is no wallet entry and no fee was deducted.
                    </div>
                  ) : open.wallet_entries.length === 0 ? (
                    <div className="glass rounded-xl p-3 text-xs text-muted-foreground">No wallet entries.</div>
                  ) : (
                    <div className="glass rounded-xl p-3 space-y-1">
                      {open.wallet_entries.map((w) => (
                        <div key={w.id} className="flex items-baseline justify-between gap-3">
                          <span className="text-xs text-muted-foreground">{w.description ?? w.type}</span>
                          <span className={`text-xs tabular-nums ${Number(w.amount) < 0 ? "text-destructive" : "text-success"}`}>{kes(w.amount)}</span>
                        </div>
                      ))}
                    </div>
                  )}
                </section>

                {open.order.tickets.length > 0 && (
                  <section>
                    <h3 className="font-semibold text-foreground mb-2">
                      Tickets <span className="text-xs font-normal text-muted-foreground">({open.order.tickets.length})</span>
                    </h3>
                    <div className="glass rounded-xl p-3 flex flex-wrap gap-2">
                      {open.order.tickets.map((t) => (
                        <span key={t.code} className="font-mono text-xs rounded-md bg-muted/60 px-2 py-1">
                          {t.code}{t.status !== "valid" ? ` · ${t.status}` : ""}
                        </span>
                      ))}
                    </div>
                  </section>
                )}
              </div>
            </>
          )}
        </DialogContent>
      </Dialog>
    </div>
  );
}
