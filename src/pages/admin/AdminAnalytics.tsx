import { useCallback, useEffect, useMemo, useState } from "react";
import { Link, Navigate, useNavigate, useParams } from "react-router-dom";
import {
  Bar, BarChart, CartesianGrid, Cell, Legend, ResponsiveContainer, Tooltip, XAxis, YAxis,
} from "recharts";
import {
  Loader2, Download, ArrowLeft, ArrowUpDown, Banknote, Coins, Percent, Receipt,
  Ticket, ScanLine, TrendingDown, Lightbulb, CalendarDays, Users, ExternalLink,
} from "lucide-react";
import Navigation from "@/components/Navigation";
import { Button } from "@/components/ui/button";
import { useAuth } from "@/context/AuthContext";
import { api, downloadFile, errorMessage, isMissingEndpoint, kes } from "@/lib/api";
import { toast } from "@/hooks/use-toast";

interface EventRow {
  event_id: number;
  uuid: string | null;
  title: string | null;
  organiser: string | null;
  tenant_id: number | null;
  start_date: string | null;
  status: string | null;
  gross: number;
  online: number;
  cash: number;
  fees: number;
  effective_rate: number | null;
  orders_started: number;
  orders_paid: number;
  conversion: number | null;
  avg_order: number;
  tickets: number;
  capacity: number | null;
  sell_through: number | null;
  registered: number;
  checked_in: number;
  check_in_rate: number | null;
  last_sale: string | null;
}

interface Analytics {
  range: { from: string; to: string };
  totals: {
    gross: number; online: number; cash: number; fees: number; effective_rate: number | null;
    owed_to_organisers: number; orders_paid: number; orders_lost: number; orders_pending: number;
    conversion: number | null; avg_order: number; buyers: number; events_selling: number;
  };
  channels: { provider: string; orders: number; gross: number; held_by_tikooh: boolean }[];
  daily: { day: string; orders: number; gross: number; cash: number }[];
  events: EventRow[];
}

interface EventReport {
  event: { id: number; uuid: string; title: string; start_date: string | null; status: string; capacity: number | null };
  money: { gross: number; cash: number; fees: number; paid_out: number };
  orders: { started: number; paid: number; lost: number; pending: number; avg_value: number; buyers: number };
  door: { tickets: number; attendees: number; checked_in: number };
  tiers: { tier: string; sold: number; gross: number; avg_price: number }[];
  daily: { day: string; orders: number; gross: number; cash: number }[];
}

const RANGES: { label: string; days: number }[] = [
  { label: "7d", days: 7 },
  { label: "30d", days: 30 },
  { label: "90d", days: 90 },
  { label: "1y", days: 365 },
  { label: "All", days: 3650 },
];

// Validated against the dark surface (#0b1020): lightness band + 3:1 contrast.
const ONLINE = "#0fa797";
const CASH = "#f5a524";

const compact = (n: number) =>
  n >= 1_000_000 ? `${(n / 1_000_000).toFixed(1)}M` : n >= 1_000 ? `${Math.round(n / 1_000)}K` : String(Math.round(n));

const pct = (n: number | null | undefined, dp = 1) => (n == null ? "—" : `${n.toFixed(dp)}%`);

const dayLabel = (iso: string) =>
  new Date(`${iso}T00:00:00`).toLocaleDateString("en-KE", { day: "numeric", month: "short" });

const since = (days: number) => {
  const d = new Date();
  d.setDate(d.getDate() - (days - 1));
  return d.toISOString().slice(0, 10);
};

function Tile({ label, value, sub, icon: Icon, tone }: {
  label: string; value: string; sub?: React.ReactNode; icon: typeof Banknote; tone?: "warn";
}) {
  return (
    <div className={`glass rounded-2xl p-4 ${tone === "warn" ? "ring-1 ring-yellow-500/40" : ""}`}>
      <div className="flex items-center justify-between text-muted-foreground text-xs">
        <span>{label}</span><Icon className="w-4 h-4" aria-hidden />
      </div>
      <div className="text-2xl font-bold text-foreground tabular-nums mt-2">{value}</div>
      <div className="mt-1 min-h-[18px] text-xs text-muted-foreground">{sub}</div>
    </div>
  );
}

/** A proportion shown as a bar, because 23% of gross means nothing on its own. */
function Split({ online, cash }: { online: number; cash: number }) {
  const total = online + cash;
  if (total <= 0) return null;
  const share = Math.round((online / total) * 100);
  return (
    <div className="space-y-1">
      <div className="h-1.5 w-full rounded-full overflow-hidden bg-secondary flex" role="img"
        aria-label={`${share}% online, ${100 - share}% cash at the door`}>
        <div style={{ width: `${share}%`, background: ONLINE }} />
        <div style={{ width: `${100 - share}%`, background: CASH }} />
      </div>
      <div className="flex justify-between text-[11px] text-muted-foreground">
        <span>{share}% online</span><span>{100 - share}% door</span>
      </div>
    </div>
  );
}

function MoneyTooltip({ active, payload, label }: {
  active?: boolean; payload?: { payload: { day: string; gross: number; cash: number; orders: number } }[]; label?: string;
}) {
  if (!active || !payload?.length) return null;
  const d = payload[0].payload;
  return (
    <div className="rounded-lg border border-border bg-popover px-3 py-2 text-xs shadow-lg">
      <div className="text-muted-foreground">{label ? dayLabel(label) : ""}</div>
      <div className="text-foreground font-semibold tabular-nums">{kes(d.gross)}</div>
      {d.cash > 0 && <div style={{ color: CASH }} className="tabular-nums">{kes(d.cash)} at the door</div>}
      <div className="text-muted-foreground">{d.orders} order{d.orders === 1 ? "" : "s"}</div>
    </div>
  );
}

/**
 * The part of the page that is worth reading first: what the numbers above
 * actually imply. Each line only appears when the data earns it, so an empty
 * panel means nothing needs a decision.
 */
function Insights({ data, headline }: { data: Analytics; headline: number }) {
  const t = data.totals;
  const notes: { tone: "warn" | "info"; text: string }[] = [];

  if (t.gross > 0 && t.cash / t.gross >= 0.15) {
    const owed = data.events.reduce((n, e) => n + (e.cash > 0 ? e.cash : 0), 0);
    notes.push({
      tone: "warn",
      text: `${Math.round((t.cash / t.gross) * 100)}% of everything sold was cash at the door (${kes(owed)}). `
        + `The fee on it is a debt, not revenue — it only lands when that organiser sells online again.`,
    });
  }

  if (t.effective_rate != null && Math.abs(t.effective_rate - headline) >= 0.5) {
    notes.push({
      tone: "info",
      text: `You are keeping ${pct(t.effective_rate, 2)} of gross, not the ${headline}% headline. `
        + `The gap is organisers on their own rate, or collecting into their own till.`,
    });
  }

  const lossy = [...data.events]
    .filter((e) => e.orders_started >= 10 && e.conversion != null && e.conversion < 60)
    .sort((a, b) => (a.conversion ?? 0) - (b.conversion ?? 0))[0];
  if (lossy) {
    notes.push({
      tone: "warn",
      text: `${lossy.title} converts at ${pct(lossy.conversion)} — ${lossy.orders_started - lossy.orders_paid} `
        + `checkouts started and never paid. Worth a look at the payment step before the next on-sale.`,
    });
  }

  const unscanned = [...data.events]
    .filter((e) => e.registered >= 20 && e.check_in_rate != null && e.check_in_rate < 10)
    .sort((a, b) => b.registered - a.registered)[0];
  if (unscanned) {
    notes.push({
      tone: "warn",
      text: `${unscanned.title} registered ${unscanned.registered} guests but scanned ${unscanned.checked_in}. `
        + `Either the door skipped the scanner, or nobody came — the ledger cannot tell you which.`,
    });
  }

  const best = [...data.events].filter((e) => e.sell_through != null).sort((a, b) => (b.sell_through ?? 0) - (a.sell_through ?? 0))[0];
  if (best && (best.sell_through ?? 0) >= 80) {
    notes.push({
      tone: "info",
      text: `${best.title} sold ${pct(best.sell_through)} of its capacity. Priced low, or room to add a tier next time.`,
    });
  }

  if (!notes.length) return null;

  return (
    <div className="glass rounded-2xl p-5">
      <h2 className="text-sm font-semibold text-foreground inline-flex items-center gap-2 mb-3">
        <Lightbulb className="w-4 h-4 text-primary" aria-hidden /> What this says
      </h2>
      <ul className="space-y-2.5">
        {notes.map((n, i) => (
          <li key={i} className="flex gap-2.5 text-sm text-muted-foreground leading-relaxed">
            <span aria-hidden className={`mt-1.5 h-1.5 w-1.5 flex-shrink-0 rounded-full ${n.tone === "warn" ? "bg-yellow-500" : "bg-primary"}`} />
            <span>{n.text}</span>
          </li>
        ))}
      </ul>
    </div>
  );
}

type SortKey = "gross" | "fees" | "cash" | "conversion" | "sell_through" | "check_in_rate" | "start_date";

/** Platform analytics: one row per event, and the exports behind every figure. */
export default function AdminAnalytics() {
  const { user } = useAuth();
  const { uuid } = useParams<{ uuid: string }>();
  const navigate = useNavigate();

  const [days, setDays] = useState(90);
  const [tenantId, setTenantId] = useState("");
  const [data, setData] = useState<Analytics | null>(null);
  const [report, setReport] = useState<EventReport | null>(null);
  const [absent, setAbsent] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);
  const [sort, setSort] = useState<SortKey>("gross");

  const filters = useMemo(() => {
    const qs = new URLSearchParams();
    if (days < 3650) qs.set("from", since(days));
    if (tenantId) qs.set("tenant_id", tenantId);
    return qs;
  }, [days, tenantId]);

  useEffect(() => {
    setData(null);
    api.get<Analytics>(`admin/analytics?${filters}`)
      .then((d) => { setData(d); setAbsent(false); })
      .catch((e) => {
        // The SPA ships through Vercel and the API through the server, so this
        // page can be newer than the endpoint behind it.
        if (isMissingEndpoint(e)) { setAbsent(true); return; }
        toast({ title: "Couldn't load analytics", description: errorMessage(e), variant: "destructive" });
      });
  }, [filters]);

  useEffect(() => {
    if (!uuid) { setReport(null); return; }
    setReport(null);
    api.get<EventReport>(`admin/analytics/events/${uuid}`)
      .then(setReport)
      .catch((e) => toast({ title: "Couldn't load the event", description: errorMessage(e), variant: "destructive" }));
  }, [uuid]);

  const save = useCallback(async (kind: string) => {
    setBusy(kind);
    try {
      await downloadFile(`admin/analytics/exports/${kind}?${filters}`, `tikooh-${kind}.csv`);
    } catch (e) {
      toast({ title: `Couldn't export ${kind}`, description: errorMessage(e), variant: "destructive" });
    } finally {
      setBusy(null);
    }
  }, [filters]);

  const rows = useMemo(() => {
    if (!data) return [];
    const by = (r: EventRow) => (sort === "start_date" ? new Date(r.start_date ?? 0).getTime() : (r[sort] ?? -1));
    return [...data.events].sort((a, b) => Number(by(b)) - Number(by(a)));
  }, [data, sort]);

  if (user?.role !== "super_admin") return <Navigate to="/dashboard" replace />;

  const t = data?.totals;
  const headline = 10;

  return (
    <div className="min-h-screen bg-background">
      <Navigation />
      <main className="pt-24 pb-12 px-4 md:px-6">
        <div className="container mx-auto max-w-7xl space-y-6">

          {uuid ? (
            <EventDetail report={report} onBack={() => navigate(`/admin/analytics`)} />
          ) : (
            <>
              <div className="flex flex-wrap items-end justify-between gap-4">
                <div>
                  <h1 className="text-3xl font-bold text-foreground">Analytics</h1>
                  <p className="text-muted-foreground">
                    Per event, read from the ledger rather than the settings. Amounts in KES.
                  </p>
                </div>
                <div role="group" aria-label="Time range" className="inline-flex rounded-lg border border-border p-0.5">
                  {RANGES.map((r) => (
                    <button key={r.days} onClick={() => setDays(r.days)} aria-pressed={days === r.days}
                      className={`px-3 py-1.5 text-sm rounded-md transition-colors ${
                        days === r.days ? "bg-primary text-primary-foreground" : "text-muted-foreground hover:text-foreground"}`}>
                      {r.label}
                    </button>
                  ))}
                </div>
              </div>

              {absent && (
                <div className="glass rounded-2xl p-6 text-sm text-muted-foreground">
                  This screen is ahead of the API it talks to. It will fill in once the server has caught up.
                </div>
              )}

              {!data && !absent && (
                <div className="flex items-center gap-2 text-muted-foreground py-16 justify-center">
                  <Loader2 className="w-4 h-4 animate-spin" aria-hidden /> Reading the ledger…
                </div>
              )}

              {data && t && (
                <>
                  <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <Tile label="Sold through Tikooh" value={kes(t.gross)} icon={Banknote}
                      sub={<Split online={t.online} cash={t.cash} />} />
                    <Tile label="Tikooh earned" value={kes(t.fees)} icon={Receipt}
                      sub={<>{pct(t.effective_rate, 2)} of everything sold{t.effective_rate != null && Math.abs(t.effective_rate - headline) >= 0.5 ? ` · headline is ${headline}%` : ""}</>}
                      tone={t.effective_rate != null && Math.abs(t.effective_rate - headline) >= 0.5 ? "warn" : undefined} />
                    <Tile label="Money Tikooh holds" value={kes(t.online)} icon={Coins}
                      sub={<>{kes(t.cash)} never passed through us</>} />
                    <Tile label="Owed to organisers" value={kes(t.owed_to_organisers)} icon={Users}
                      sub="Every wallet, after fees and payouts" />
                  </div>

                  <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <Tile label="Paid orders" value={t.orders_paid.toLocaleString()} icon={Ticket}
                      sub={<>avg {kes(t.avg_order)} · {t.buyers.toLocaleString()} buyers</>} />
                    <Tile label="Checkout conversion" value={pct(t.conversion)} icon={Percent}
                      sub={<>{t.orders_lost.toLocaleString()} started and never paid</>}
                      tone={t.conversion != null && t.conversion < 60 ? "warn" : undefined} />
                    <Tile label="Events that sold" value={String(t.events_selling)} icon={CalendarDays}
                      sub={<>{data.events.length} saw at least one checkout</>} />
                    <Tile label="In flight" value={t.orders_pending.toLocaleString()} icon={Loader2}
                      sub="Prompts still waiting on a PIN" />
                  </div>

                  <Insights data={data} headline={headline} />

                  {data.daily.length > 1 && (
                    <div className="glass rounded-2xl p-5">
                      <h2 className="text-sm font-semibold text-foreground mb-4">Taken per day</h2>
                      <div className="h-64">
                        <ResponsiveContainer width="100%" height="100%">
                          <BarChart data={data.daily} margin={{ top: 4, right: 4, left: -16, bottom: 0 }}>
                            <CartesianGrid strokeDasharray="3 3" stroke="currentColor" className="text-border" vertical={false} />
                            <XAxis dataKey="day" tickFormatter={dayLabel} tick={{ fontSize: 11 }} stroke="currentColor"
                              className="text-muted-foreground" tickLine={false} axisLine={false} minTickGap={24} />
                            <YAxis tickFormatter={compact} tick={{ fontSize: 11 }} stroke="currentColor"
                              className="text-muted-foreground" tickLine={false} axisLine={false} width={48} />
                            <Tooltip content={<MoneyTooltip />} cursor={{ fill: "rgba(255,255,255,0.04)" }} />
                            <Legend wrapperStyle={{ fontSize: 12 }} />
                            <Bar dataKey="online" name="Online" stackId="m" fill={ONLINE} radius={[0, 0, 0, 0]} />
                            <Bar dataKey="cash" name="At the door" stackId="m" fill={CASH} radius={[3, 3, 0, 0]} />
                          </BarChart>
                        </ResponsiveContainer>
                      </div>
                    </div>
                  )}

                  {data.channels.length > 0 && (
                    <div className="glass rounded-2xl p-5">
                      <h2 className="text-sm font-semibold text-foreground mb-1">How the money arrived</h2>
                      <p className="text-xs text-muted-foreground mb-4">
                        Only the rails marked as held can be paid out. The rest is already with the organiser.
                      </p>
                      <ul className="space-y-2">
                        {data.channels.map((c) => (
                          <li key={c.provider} className="flex items-center gap-3 text-sm">
                            <span className="w-28 flex-shrink-0 text-muted-foreground capitalize">{c.provider}</span>
                            <span className="flex-1 h-2 rounded-full bg-secondary overflow-hidden">
                              <span className="block h-full rounded-full"
                                style={{ width: `${t.gross > 0 ? (c.gross / t.gross) * 100 : 0}%`, background: c.held_by_tikooh ? ONLINE : CASH }} />
                            </span>
                            <span className="w-32 text-right tabular-nums text-foreground">{kes(c.gross)}</span>
                            <span className="w-24 text-right tabular-nums text-xs text-muted-foreground">{c.orders} orders</span>
                          </li>
                        ))}
                      </ul>
                    </div>
                  )}

                  <div className="glass rounded-2xl overflow-hidden">
                    <div className="flex flex-wrap items-center justify-between gap-3 p-5 pb-3">
                      <div>
                        <h2 className="text-sm font-semibold text-foreground">Every event</h2>
                        <p className="text-xs text-muted-foreground">Click a row for the full report.</p>
                      </div>
                      <div className="flex flex-wrap gap-2">
                        {(["events", "orders", "payouts", "ledger"] as const).map((kind) => (
                          <Button key={kind} variant="outline" size="sm" onClick={() => save(kind)} disabled={busy !== null}>
                            {busy === kind
                              ? <Loader2 className="w-3.5 h-3.5 animate-spin" aria-hidden />
                              : <Download className="w-3.5 h-3.5" aria-hidden />}
                            <span className="ml-1.5 capitalize">{kind}</span>
                          </Button>
                        ))}
                      </div>
                    </div>

                    <div className="overflow-x-auto">
                      <table className="w-full text-sm">
                        <thead>
                          <tr className="text-xs text-muted-foreground border-y border-border">
                            <th className="text-left font-medium px-5 py-2.5">Event</th>
                            <Th label="Gross" k="gross" sort={sort} set={setSort} />
                            <th className="text-right font-medium px-3 py-2.5">Door cash</th>
                            <Th label="Fee" k="fees" sort={sort} set={setSort} />
                            <th className="text-right font-medium px-3 py-2.5">Rate</th>
                            <Th label="Conv." k="conversion" sort={sort} set={setSort} />
                            <Th label="Sold" k="sell_through" sort={sort} set={setSort} />
                            <Th label="Scanned" k="check_in_rate" sort={sort} set={setSort} />
                          </tr>
                        </thead>
                        <tbody>
                          {rows.map((e) => (
                            <tr key={e.event_id}
                              onClick={() => e.uuid && navigate(`/admin/analytics/${e.uuid}`)}
                              className="border-b border-border/50 last:border-0 hover:bg-secondary/40 cursor-pointer">
                              <td className="px-5 py-3">
                                <div className="font-medium text-foreground truncate max-w-[22ch] md:max-w-[34ch]">{e.title}</div>
                                <div className="text-xs text-muted-foreground truncate max-w-[22ch] md:max-w-[34ch]">
                                  {e.organiser}
                                  {e.start_date ? ` · ${new Date(e.start_date).toLocaleDateString("en-KE", { day: "numeric", month: "short", year: "numeric" })}` : ""}
                                </div>
                              </td>
                              <td className="px-3 py-3 text-right tabular-nums text-foreground">{kes(e.gross)}</td>
                              <td className="px-3 py-3 text-right tabular-nums" style={{ color: e.cash > 0 ? CASH : undefined }}>
                                {e.cash > 0 ? kes(e.cash) : <span className="text-muted-foreground">—</span>}
                              </td>
                              <td className="px-3 py-3 text-right tabular-nums text-foreground">{kes(e.fees)}</td>
                              <td className="px-3 py-3 text-right tabular-nums text-muted-foreground">{pct(e.effective_rate, 1)}</td>
                              <td className={`px-3 py-3 text-right tabular-nums ${e.conversion != null && e.conversion < 60 ? "text-yellow-500" : "text-muted-foreground"}`}>
                                {pct(e.conversion)}
                              </td>
                              <td className="px-3 py-3 text-right tabular-nums text-muted-foreground">
                                {e.capacity ? `${e.tickets}/${e.capacity}` : e.tickets}
                              </td>
                              <td className={`px-3 py-3 text-right tabular-nums ${e.check_in_rate != null && e.check_in_rate < 10 && e.registered >= 20 ? "text-yellow-500" : "text-muted-foreground"}`}>
                                {e.registered ? `${e.checked_in}/${e.registered}` : "—"}
                              </td>
                            </tr>
                          ))}
                          {!rows.length && (
                            <tr><td colSpan={8} className="px-5 py-10 text-center text-muted-foreground">
                              No checkouts in this window.
                            </td></tr>
                          )}
                        </tbody>
                      </table>
                    </div>
                  </div>
                </>
              )}
            </>
          )}
        </div>
      </main>
    </div>
  );
}

function Th({ label, k, sort, set }: { label: string; k: SortKey; sort: SortKey; set: (k: SortKey) => void }) {
  return (
    <th className="text-right font-medium px-3 py-2.5">
      <button onClick={() => set(k)} aria-pressed={sort === k}
        className={`inline-flex items-center gap-1 ${sort === k ? "text-foreground" : "hover:text-foreground"}`}>
        {label}<ArrowUpDown className="w-3 h-3" aria-hidden />
      </button>
    </th>
  );
}

/** One event, in the detail a post-mortem needs. */
function EventDetail({ report, onBack }: { report: EventReport | null; onBack: () => void }) {
  if (!report) {
    return (
      <div className="flex items-center gap-2 text-muted-foreground py-16 justify-center">
        <Loader2 className="w-4 h-4 animate-spin" aria-hidden /> Loading the event…
      </div>
    );
  }

  const { event, money, orders, door, tiers } = report;
  const online = Math.round((money.gross - money.cash) * 100) / 100;
  const rate = money.gross > 0 ? (money.fees / money.gross) * 100 : null;
  const turnout = door.attendees > 0 ? (door.checked_in / door.attendees) * 100 : null;

  return (
    <>
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div className="min-w-0">
          <Button variant="ghost" size="sm" onClick={onBack} className="-ml-2 mb-2">
            <ArrowLeft className="w-4 h-4 mr-1" aria-hidden /> All events
          </Button>
          <h1 className="text-3xl font-bold text-foreground">{event.title}</h1>
          <p className="text-muted-foreground">
            {event.start_date ? new Date(event.start_date).toLocaleDateString("en-KE", { weekday: "long", day: "numeric", month: "long", year: "numeric" }) : "No date"}
            {" · "}{event.status}
          </p>
        </div>
        <Button variant="outline" size="sm" asChild>
          <Link to={`/admin/payments?event=${event.id}`}>
            Payments for this event <ExternalLink className="w-3.5 h-3.5 ml-1.5" aria-hidden />
          </Link>
        </Button>
      </div>

      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Tile label="Sold" value={kes(money.gross)} icon={Banknote} sub={<Split online={online} cash={money.cash} />} />
        <Tile label="Tikooh earned" value={kes(money.fees)} icon={Receipt} sub={<>{pct(rate, 2)} of gross</>} />
        <Tile label="Paid to the organiser" value={kes(money.paid_out)} icon={Coins}
          sub={<>{kes(Math.max(0, online - money.fees - money.paid_out))} still to go</>} />
        <Tile label="Conversion" value={pct(orders.paid + orders.lost > 0 ? (orders.paid / (orders.paid + orders.lost)) * 100 : null)}
          icon={Percent} sub={<>{orders.lost} started and never paid</>}
          tone={orders.lost > orders.paid ? "warn" : undefined} />
      </div>

      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Tile label="Tickets issued" value={door.tickets.toLocaleString()} icon={Ticket}
          sub={event.capacity ? `of ${event.capacity.toLocaleString()} capacity` : "No capacity set"} />
        <Tile label="Registered" value={door.attendees.toLocaleString()} icon={Users} sub="Guests on the list" />
        <Tile label="Scanned in" value={door.checked_in.toLocaleString()} icon={ScanLine}
          sub={<>{pct(turnout)} of the list</>}
          tone={turnout != null && turnout < 10 && door.attendees >= 20 ? "warn" : undefined} />
        <Tile label="Avg order" value={kes(orders.avg_value)} icon={TrendingDown}
          sub={<>{orders.buyers} distinct buyers</>} />
      </div>

      {tiers.length > 0 && (
        <div className="glass rounded-2xl p-5">
          <h2 className="text-sm font-semibold text-foreground mb-4">What sold</h2>
          <div className="h-56">
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={tiers} layout="vertical" margin={{ top: 0, right: 16, left: 8, bottom: 0 }}>
                <CartesianGrid strokeDasharray="3 3" stroke="currentColor" className="text-border" horizontal={false} />
                <XAxis type="number" tickFormatter={compact} tick={{ fontSize: 11 }} stroke="currentColor"
                  className="text-muted-foreground" tickLine={false} axisLine={false} />
                <YAxis type="category" dataKey="tier" width={110} tick={{ fontSize: 11 }} stroke="currentColor"
                  className="text-muted-foreground" tickLine={false} axisLine={false} />
                <Tooltip cursor={{ fill: "rgba(255,255,255,0.04)" }}
                  formatter={(v: number) => kes(v)} contentStyle={{ fontSize: 12 }} />
                <Bar dataKey="gross" name="Gross" radius={[0, 3, 3, 0]}>
                  {tiers.map((_, i) => <Cell key={i} fill={ONLINE} />)}
                </Bar>
              </BarChart>
            </ResponsiveContainer>
          </div>
          <ul className="mt-4 space-y-1.5 text-sm">
            {tiers.map((t) => (
              <li key={t.tier} className="flex justify-between gap-4 text-muted-foreground">
                <span className="truncate">{t.tier}</span>
                <span className="tabular-nums flex-shrink-0">
                  {t.sold} × {kes(t.avg_price)} = <span className="text-foreground">{kes(t.gross)}</span>
                </span>
              </li>
            ))}
          </ul>
        </div>
      )}

      {report.daily.length > 1 && (
        <div className="glass rounded-2xl p-5">
          <h2 className="text-sm font-semibold text-foreground mb-4">Sales curve</h2>
          <div className="h-56">
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={report.daily} margin={{ top: 4, right: 4, left: -16, bottom: 0 }}>
                <CartesianGrid strokeDasharray="3 3" stroke="currentColor" className="text-border" vertical={false} />
                <XAxis dataKey="day" tickFormatter={dayLabel} tick={{ fontSize: 11 }} stroke="currentColor"
                  className="text-muted-foreground" tickLine={false} axisLine={false} minTickGap={24} />
                <YAxis tickFormatter={compact} tick={{ fontSize: 11 }} stroke="currentColor"
                  className="text-muted-foreground" tickLine={false} axisLine={false} width={48} />
                <Tooltip content={<MoneyTooltip />} cursor={{ fill: "rgba(255,255,255,0.04)" }} />
                <Bar dataKey="gross" name="Taken" fill={ONLINE} radius={[3, 3, 0, 0]} />
              </BarChart>
            </ResponsiveContainer>
          </div>
        </div>
      )}
    </>
  );
}
