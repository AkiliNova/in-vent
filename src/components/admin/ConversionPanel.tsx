import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { TrendingDown, Loader2, ExternalLink } from "lucide-react";
import { toast } from "@/hooks/use-toast";
import { api, errorMessage, isMissingEndpoint, kes } from "@/lib/api";

interface Conversion {
  range: { days: number; from: string };
  funnel: {
    started: number;
    prompted: number;
    paid: number;
    lost: number;
    in_flight: number;
    rate: number | null;
    collected: number;
    lost_value: number;
  };
  reasons: { reason: string; action: string; orders: number; value: number }[];
  worst_events: {
    event_id: number;
    uuid: string | null;
    title: string | null;
    organiser: string | null;
    start_date: string | null;
    paid: number;
    lost: number;
    lost_value: number;
    rate: number | null;
  }[];
}

const DAYS = [7, 30, 90];

/**
 * Where checkouts are being lost.
 *
 * The table beside this one counts money that arrived. This counts the money
 * that asked to arrive and didn't, which is the number you can still do
 * something about.
 */
export default function ConversionPanel({ eventId }: { eventId?: string }) {
  const [days, setDays] = useState(30);
  const [data, setData] = useState<Conversion | null>(null);
  const [loading, setLoading] = useState(true);
  // The SPA ships through Vercel and the API through the server, so this page
  // can be newer than the endpoint behind it. Missing is not broken: hide the
  // panel rather than shouting a 404 at somebody who can do nothing about it.
  const [absent, setAbsent] = useState(false);

  useEffect(() => {
    setLoading(true);
    const qs = new URLSearchParams({ days: String(days) });
    if (eventId) qs.set("event_id", eventId);
    api.get<Conversion>(`admin/payments/conversion?${qs}`)
      .then((d) => { setData(d); setAbsent(false); })
      .catch((e) => {
        if (isMissingEndpoint(e)) { setAbsent(true); return; }
        toast({ title: "Couldn't load conversion", description: errorMessage(e), variant: "destructive" });
      })
      .finally(() => setLoading(false));
  }, [days, eventId]);

  if (absent) return null;

  const f = data?.funnel;
  // Below this, something is wrong rather than merely normal: M-Pesa's own
  // first-attempt success sits around 80%, and retries should recover most.
  const poor = f?.rate != null && f.rate < 85;

  return (
    <div className="glass rounded-2xl p-5 space-y-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="font-semibold text-foreground flex items-center gap-2">
            <TrendingDown className="w-4 h-4 text-primary" /> Where checkouts are lost
          </h2>
          <p className="text-sm text-muted-foreground">
            Paid ticket orders only — free tickets never meet a payment provider.
          </p>
        </div>
        <div className="flex gap-1">
          {DAYS.map((d) => (
            <button
              key={d}
              onClick={() => setDays(d)}
              className={`px-2.5 py-1 rounded-md text-xs ${d === days ? "bg-primary text-primary-foreground" : "bg-secondary text-muted-foreground"}`}
            >
              {d}d
            </button>
          ))}
        </div>
      </div>

      {loading && !data ? (
        <div className="py-8 text-center"><Loader2 className="w-5 h-5 animate-spin text-primary mx-auto" /></div>
      ) : !f ? null : f.started === 0 ? (
        <p className="text-sm text-muted-foreground py-4">No paid ticket orders in this window.</p>
      ) : (
        <>
          <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
            <div className="rounded-xl bg-secondary/60 p-3">
              <div className={`text-2xl font-bold tabular-nums ${poor ? "text-destructive" : "text-success"}`}>
                {f.rate != null ? `${f.rate}%` : "—"}
              </div>
              <div className="text-xs text-muted-foreground mt-0.5">Of settled orders paid</div>
            </div>
            <div className="rounded-xl bg-secondary/60 p-3">
              <div className="text-2xl font-bold tabular-nums text-destructive">{kes(f.lost_value)}</div>
              <div className="text-xs text-muted-foreground mt-0.5">Demand that walked away</div>
            </div>
            <div className="rounded-xl bg-secondary/60 p-3">
              <div className="text-2xl font-bold tabular-nums text-foreground">{f.paid.toLocaleString()}</div>
              <div className="text-xs text-muted-foreground mt-0.5">Paid · {kes(f.collected)}</div>
            </div>
            <div className="rounded-xl bg-secondary/60 p-3">
              <div className="text-2xl font-bold tabular-nums text-foreground">{f.lost.toLocaleString()}</div>
              <div className="text-xs text-muted-foreground mt-0.5">
                Lost{f.in_flight > 0 ? ` · ${f.in_flight} still trying` : ""}
              </div>
            </div>
          </div>

          {data.reasons.length > 0 && (
            <div className="space-y-2">
              <h3 className="text-sm font-medium text-foreground">Why they failed</h3>
              {data.reasons.map((r) => {
                const share = f.lost ? Math.round((100 * r.orders) / f.lost) : 0;
                return (
                  <div key={r.reason} className="space-y-1">
                    <div className="flex justify-between gap-3 text-sm">
                      <span className="text-muted-foreground min-w-0 truncate">{r.reason}</span>
                      <span className="tabular-nums text-foreground shrink-0">{r.orders} · {kes(r.value)}</span>
                    </div>
                    <div className="h-1.5 rounded-full bg-secondary overflow-hidden">
                      <div className="h-full bg-destructive/70" style={{ width: `${share}%` }} />
                    </div>
                  </div>
                );
              })}
              <p className="text-xs text-muted-foreground pt-1">
                Timeouts and cancellations are buyers who can be won back — they now get the prompt again
                without rebuilding their order, and one SMS if they walk away.
              </p>
            </div>
          )}

          {data.worst_events.length > 0 && (
            <div className="space-y-2">
              <h3 className="text-sm font-medium text-foreground">Events losing the most</h3>
              <div className="space-y-1.5">
                {data.worst_events.map((e) => (
                  <div key={e.event_id} className="flex items-center justify-between gap-3 text-sm py-1.5 border-b border-border last:border-0">
                    <div className="min-w-0">
                      <div className="text-foreground truncate flex items-center gap-1.5">
                        {e.title || `Event ${e.event_id}`}
                        {e.uuid && (
                          <Link to={`/e/${e.uuid}`} target="_blank" className="text-muted-foreground hover:text-primary shrink-0">
                            <ExternalLink className="w-3 h-3" />
                          </Link>
                        )}
                      </div>
                      <div className="text-xs text-muted-foreground truncate">{e.organiser}</div>
                    </div>
                    <div className="text-right shrink-0">
                      <div className={`tabular-nums ${e.rate != null && e.rate < 85 ? "text-destructive" : "text-foreground"}`}>
                        {e.rate != null ? `${e.rate}%` : "—"}
                      </div>
                      <div className="text-xs text-muted-foreground tabular-nums">{kes(e.lost_value)} lost</div>
                    </div>
                  </div>
                ))}
              </div>
            </div>
          )}
        </>
      )}
    </div>
  );
}
