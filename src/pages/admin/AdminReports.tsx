import { useCallback, useEffect, useMemo, useState } from "react";
import { Navigate, useNavigate, useParams } from "react-router-dom";
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import {
  Loader2, Download, Printer, FileText, Users, Banknote, BarChart3, Building2,
  Eye, EyeOff, CalendarDays, ChevronRight, Info,
} from "lucide-react";
import Navigation from "@/components/Navigation";
import { Button } from "@/components/ui/button";
import { useAuth } from "@/context/AuthContext";
import { api, downloadFile, errorMessage, isMissingEndpoint, kes } from "@/lib/api";
import { toast } from "@/hooks/use-toast";

type Format = "money" | "number" | "percent" | "text" | "date" | "datetime" | "status";

interface Column { key: string; label: string; format: Format; align?: "right" }
interface Tile { label: string; value: number | string | null; format: Format; hint?: string | null }

interface Section {
  kind: "table" | "bars" | "timeseries" | "statement" | "notes";
  title: string;
  note?: string | null;
  bar?: string;
  columns?: Column[];
  rows?: Record<string, unknown>[];
  total?: Record<string, unknown>;
  notes?: string[];
}

interface Report {
  report: string;
  title: string;
  subtitle: string;
  audience: "internal" | "organiser";
  needs_event: boolean;
  scope: {
    heading: string;
    organiser: string | null;
    event_date: string | null;
    venue: string | null;
    period: string;
    generated_at: string;
  };
  tiles: Tile[];
  sections: Section[];
}

interface NavEntry {
  key: string; group: string; title: string; subtitle: string; internal: boolean; needs_event: boolean;
}

interface Catalogue {
  reports: NavEntry[];
  events: { id: number; uuid: string; title: string; start_date: string; tenant_id: number | null; organiser: string | null }[];
  organisers: { id: number; name: string }[];
}

const GROUP_ICON: Record<string, typeof FileText> = {
  Performance: BarChart3,
  Money: Banknote,
  People: Users,
  Platform: Building2,
};

// Validated against both the dark surface (#0b1020) and white paper.
const BAR = "#0fa797";

const compact = (n: number) =>
  n >= 1_000_000 ? `${(n / 1_000_000).toFixed(1)}M` : n >= 1_000 ? `${Math.round(n / 1_000)}K` : String(Math.round(n));

function cell(value: unknown, format: Format): string {
  if (value === null || value === undefined || value === "") return "—";
  switch (format) {
    case "money": return kes(value as number);
    case "number": return Number(value).toLocaleString("en-KE", { maximumFractionDigits: 2 });
    case "percent": return `${Number(value).toFixed(1)}%`;
    case "date": return new Date(`${value}T00:00:00`).toLocaleDateString("en-KE", { day: "numeric", month: "short", year: "numeric" });
    case "datetime": return new Date(value as string).toLocaleString("en-KE", { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });
    default: return String(value);
  }
}

/** The document header — what makes a screen look like a report. */
function Masthead({ report }: { report: Report }) {
  const s = report.scope;

  // Built as a list and joined, so a missing venue or date never leaves a
  // stray separator behind.
  const line = [
    s.event_date && new Date(s.event_date).toLocaleDateString("en-KE", { weekday: "long", day: "numeric", month: "long", year: "numeric" }),
    s.venue,
    s.organiser && !s.heading.startsWith(s.organiser) ? s.organiser : null,
  ].filter(Boolean).join(" · ");

  return (
    <header className="border-b border-border pb-5">
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div className="min-w-0">
          <div className="text-xs uppercase tracking-[0.18em] text-muted-foreground">{report.title}</div>
          <h1 className="text-3xl font-bold text-foreground mt-1 leading-tight">{s.heading}</h1>
          {line && <p className="text-sm text-muted-foreground mt-1.5">{line}</p>}
        </div>
        <div className="text-right text-xs text-muted-foreground shrink-0">
          <div className="font-semibold text-foreground">Tikooh</div>
          <div className="mt-1">{s.period}</div>
          <div>Prepared {new Date(s.generated_at).toLocaleString("en-KE", { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" })}</div>
        </div>
      </div>
      <p className="text-sm text-muted-foreground mt-3">{report.subtitle}</p>
    </header>
  );
}

function Tiles({ tiles }: { tiles: Tile[] }) {
  if (!tiles.length) return null;
  return (
    <div className={`grid gap-4 sm:grid-cols-2 ${tiles.length >= 5 ? "lg:grid-cols-5" : "lg:grid-cols-4"}`}>
      {tiles.map((t) => (
        <div key={t.label} className="glass rounded-2xl p-4 print:border print:border-neutral-300 print:rounded-lg">
          <div className="text-xs text-muted-foreground">{t.label}</div>
          <div className="text-2xl font-bold text-foreground tabular-nums mt-1.5">{cell(t.value, t.format)}</div>
          {t.hint && <div className="text-xs text-muted-foreground mt-1 leading-snug">{t.hint}</div>}
        </div>
      ))}
    </div>
  );
}

function DataTable({ section }: { section: Section }) {
  const cols = section.columns ?? [];
  const rows = section.rows ?? [];
  const widest = section.bar
    ? Math.max(...rows.map((r) => Math.abs(Number(r[section.bar!] ?? 0))), 1)
    : 0;

  return (
    <div className="overflow-x-auto print:overflow-visible">
      <table className="w-full text-sm">
        <thead>
          <tr className="text-xs text-muted-foreground border-y border-border">
            {cols.map((c) => (
              <th key={c.key} className={`font-medium px-3 py-2.5 ${c.align === "right" ? "text-right" : "text-left"}`}>
                {c.label}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.map((row, i) => (
            <tr key={i} className="border-b border-border/50 last:border-0">
              {cols.map((c, j) => (
                <td key={c.key} className={`px-3 py-2.5 ${c.align === "right" ? "text-right tabular-nums" : ""} ${j === 0 ? "text-foreground" : "text-muted-foreground"}`}>
                  {/* The first column of a bar section carries the bar, so the
                      shape of the data is readable without a chart. */}
                  {j === 0 && section.bar ? (
                    <span className="block">
                      <span className="block text-foreground">{cell(row[c.key], c.format)}</span>
                      <span className="mt-1 block h-1.5 rounded-full bg-secondary print:bg-neutral-200 overflow-hidden" aria-hidden>
                        <span className="block h-full rounded-full"
                          style={{ width: `${(Math.abs(Number(row[section.bar!] ?? 0)) / widest) * 100}%`, background: BAR }} />
                      </span>
                    </span>
                  ) : c.format === "status" ? (
                    <span className="capitalize">{cell(row[c.key], "text")}</span>
                  ) : (
                    cell(row[c.key], c.format)
                  )}
                </td>
              ))}
            </tr>
          ))}
          {!rows.length && (
            <tr><td colSpan={cols.length} className="px-3 py-8 text-center text-muted-foreground">Nothing to show.</td></tr>
          )}
        </tbody>
        {section.total && (
          <tfoot>
            <tr className="border-t-2 border-border font-semibold text-foreground">
              {cols.map((c) => (
                <td key={c.key} className={`px-3 py-2.5 ${c.align === "right" ? "text-right tabular-nums" : ""}`}>
                  {section.total![c.key] === undefined ? "" : cell(section.total![c.key], c.format)}
                </td>
              ))}
            </tr>
          </tfoot>
        )}
      </table>
    </div>
  );
}

function Timeseries({ section }: { section: Section }) {
  const rows = (section.rows ?? []) as { day: string; gross: number }[];
  return (
    <div className="h-56 print:h-44">
      <ResponsiveContainer width="100%" height="100%">
        <BarChart data={rows} margin={{ top: 4, right: 4, left: -16, bottom: 0 }}>
          <CartesianGrid strokeDasharray="3 3" stroke="currentColor" className="text-border" vertical={false} />
          <XAxis dataKey="day" tick={{ fontSize: 11 }} stroke="currentColor" className="text-muted-foreground"
            tickLine={false} axisLine={false} minTickGap={24}
            tickFormatter={(d: string) => new Date(`${d}T00:00:00`).toLocaleDateString("en-KE", { day: "numeric", month: "short" })} />
          <YAxis tickFormatter={compact} tick={{ fontSize: 11 }} stroke="currentColor" className="text-muted-foreground"
            tickLine={false} axisLine={false} width={48} />
          <Tooltip cursor={{ fill: "rgba(127,127,127,0.12)" }} formatter={(v: number) => kes(v)}
            labelFormatter={(d: string) => new Date(`${d}T00:00:00`).toLocaleDateString("en-KE", { weekday: "short", day: "numeric", month: "short" })}
            contentStyle={{ fontSize: 12 }} />
          <Bar dataKey="gross" name="Collected" fill={BAR} radius={[3, 3, 0, 0]} />
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}

function SectionBlock({ section }: { section: Section }) {
  return (
    <section className="glass rounded-2xl p-5 print:border print:border-neutral-300 print:rounded-lg print:break-inside-avoid">
      <h2 className="text-sm font-semibold text-foreground">{section.title}</h2>
      {section.note && <p className="text-xs text-muted-foreground mt-1 mb-3 max-w-prose">{section.note}</p>}
      <div className={section.note ? "" : "mt-3"}>
        {section.kind === "notes" ? (
          <ul className="space-y-2.5">
            {(section.notes ?? []).map((n, i) => (
              <li key={i} className="flex gap-2.5 text-sm text-muted-foreground leading-relaxed">
                <Info className="w-4 h-4 mt-0.5 shrink-0 text-primary" aria-hidden />
                <span>{n}</span>
              </li>
            ))}
          </ul>
        ) : section.kind === "timeseries" ? (
          <Timeseries section={section} />
        ) : (
          <DataTable section={section} />
        )}
      </div>
    </section>
  );
}

/** Reports: pick one on the left, narrow it at the top, print or export it. */
export default function AdminReports() {
  const { user } = useAuth();
  const { report: routeReport } = useParams<{ report: string }>();
  const navigate = useNavigate();

  const active = routeReport || "summary";

  const [catalogue, setCatalogue] = useState<Catalogue | null>(null);
  const [data, setData] = useState<Report | null>(null);
  const [absent, setAbsent] = useState(false);
  const [busy, setBusy] = useState(false);
  const [eventId, setEventId] = useState("");
  const [tenantId, setTenantId] = useState("");
  const [audience, setAudience] = useState<"internal" | "organiser">("internal");

  const query = useMemo(() => {
    const qs = new URLSearchParams();
    if (eventId) qs.set("event_id", eventId);
    else if (tenantId) qs.set("tenant_id", tenantId);
    if (audience === "organiser") qs.set("audience", "organiser");
    return qs;
  }, [eventId, tenantId, audience]);

  useEffect(() => {
    api.get<Catalogue>("admin/reports")
      .then((c) => { setCatalogue(c); setAbsent(false); })
      .catch((e) => {
        if (isMissingEndpoint(e)) { setAbsent(true); return; }
        toast({ title: "Couldn't load reports", description: errorMessage(e), variant: "destructive" });
      });
  }, []);

  useEffect(() => {
    setData(null);
    api.get<Report>(`admin/reports/${active}?${query}`)
      .then(setData)
      .catch((e) => {
        if (isMissingEndpoint(e)) { setAbsent(true); return; }
        toast({ title: "Couldn't load the report", description: errorMessage(e), variant: "destructive" });
      });
  }, [active, query]);

  const save = useCallback(async () => {
    setBusy(true);
    try {
      await downloadFile(`admin/reports/${active}/export?${query}`, `tikooh-${active}.csv`);
    } catch (e) {
      toast({ title: "Couldn't export", description: errorMessage(e), variant: "destructive" });
    } finally {
      setBusy(false);
    }
  }, [active, query]);

  const grouped = useMemo(() => {
    const out: Record<string, NavEntry[]> = {};
    for (const r of catalogue?.reports ?? []) {
      if (audience === "organiser" && r.internal) continue;
      (out[r.group] ??= []).push(r);
    }
    return out;
  }, [catalogue, audience]);

  // Keep the event and organiser pickers consistent: choosing an event implies
  // its organiser, so showing a conflicting one would be a lie.
  const chosenEvent = catalogue?.events.find((e) => String(e.id) === eventId);

  if (user?.role !== "super_admin") return <Navigate to="/dashboard" replace />;

  return (
    <div className="min-h-screen bg-background print:bg-white">
      <style>{`
        @media print {
          /* The admin theme is dark; paper is not. */
          :root, html.dark { color-scheme: light; }
          html, body { background: #fff !important; }
          .print-hide { display: none !important; }
          .glass { background: #fff !important; backdrop-filter: none !important; box-shadow: none !important; }
          * { color: #111 !important; border-color: #d4d4d4 !important; }
          .text-muted-foreground { color: #555 !important; }
          @page { margin: 14mm; size: A4; }
        }
      `}</style>

      <div className="print-hide"><Navigation /></div>

      <main className="pt-24 pb-12 px-4 md:px-6 print:pt-0 print:px-0">
        <div className="container mx-auto max-w-7xl print:max-w-none">

          {absent && (
            <div className="glass rounded-2xl p-6 text-sm text-muted-foreground">
              Reports are ahead of the API this page talks to. They will appear once the server has caught up.
            </div>
          )}

          {!absent && (
            <div className="flex gap-8">
              {/* ── The nav ───────────────────────────────────────────────── */}
              <nav aria-label="Reports" className="print-hide hidden lg:block w-56 shrink-0">
                <div className="sticky top-24 space-y-5">
                  {Object.entries(grouped).map(([group, entries]) => {
                    const Icon = GROUP_ICON[group] ?? FileText;
                    return (
                      <div key={group}>
                        <div className="flex items-center gap-2 text-xs uppercase tracking-wider text-muted-foreground mb-2">
                          <Icon className="w-3.5 h-3.5" aria-hidden />{group}
                        </div>
                        <ul className="space-y-0.5">
                          {entries.map((r) => (
                            <li key={r.key}>
                              <button
                                onClick={() => navigate(`/admin/reports/${r.key}`)}
                                aria-current={active === r.key ? "page" : undefined}
                                className={`w-full text-left text-sm rounded-lg px-2.5 py-1.5 flex items-center justify-between gap-1 transition-colors ${
                                  active === r.key
                                    ? "bg-primary/15 text-foreground font-medium"
                                    : "text-muted-foreground hover:text-foreground hover:bg-secondary/50"
                                }`}>
                                <span className="truncate">{r.title}</span>
                                {active === r.key && <ChevronRight className="w-3.5 h-3.5 shrink-0" aria-hidden />}
                              </button>
                            </li>
                          ))}
                        </ul>
                      </div>
                    );
                  })}
                </div>
              </nav>

              <div className="flex-1 min-w-0 space-y-6">
                {/* ── Scope bar ───────────────────────────────────────────── */}
                <div className="print-hide glass rounded-2xl p-4 space-y-3">
                  <div className="flex flex-wrap items-end gap-3">
                    <label className="text-sm min-w-[14rem] flex-1">
                      <span className="block text-xs text-muted-foreground mb-1">Event</span>
                      <select value={eventId} onChange={(e) => setEventId(e.target.value)}
                        className="w-full bg-secondary/60 border border-border rounded-lg px-3 py-2 text-sm text-foreground">
                        <option value="">All events</option>
                        {catalogue?.events.map((e) => (
                          <option key={e.id} value={e.id}>
                            {e.title}{e.organiser ? ` — ${e.organiser}` : ""}
                          </option>
                        ))}
                      </select>
                    </label>

                    <label className="text-sm min-w-[12rem] flex-1">
                      <span className="block text-xs text-muted-foreground mb-1">Organiser</span>
                      <select value={chosenEvent ? String(chosenEvent.tenant_id ?? "") : tenantId}
                        disabled={!!eventId}
                        onChange={(e) => setTenantId(e.target.value)}
                        className="w-full bg-secondary/60 border border-border rounded-lg px-3 py-2 text-sm text-foreground disabled:opacity-60">
                        <option value="">All organisers</option>
                        {catalogue?.organisers.map((o) => (
                          <option key={o.id} value={o.id}>{o.name}</option>
                        ))}
                      </select>
                    </label>

                    <div role="group" aria-label="Who this is for"
                      className="inline-flex rounded-lg border border-border p-0.5 self-end">
                      {([
                        ["internal", "Internal", Eye],
                        ["organiser", "For the organiser", EyeOff],
                      ] as const).map(([value, label, Icon]) => (
                        <button key={value} onClick={() => setAudience(value)} aria-pressed={audience === value}
                          className={`px-3 py-1.5 text-sm rounded-md inline-flex items-center gap-1.5 transition-colors ${
                            audience === value ? "bg-primary text-primary-foreground" : "text-muted-foreground hover:text-foreground"
                          }`}>
                          <Icon className="w-3.5 h-3.5" aria-hidden />{label}
                        </button>
                      ))}
                    </div>

                    <div className="flex gap-2 self-end">
                      <Button variant="outline" size="sm" onClick={() => window.print()}>
                        <Printer className="w-3.5 h-3.5 mr-1.5" aria-hidden />Print
                      </Button>
                      <Button variant="outline" size="sm" onClick={save} disabled={busy}>
                        {busy ? <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" aria-hidden />
                              : <Download className="w-3.5 h-3.5 mr-1.5" aria-hidden />}
                        CSV
                      </Button>
                    </div>
                  </div>

                  {audience === "organiser" && (
                    <p className="text-xs text-muted-foreground flex items-start gap-2 border-t border-border pt-3">
                      <EyeOff className="w-3.5 h-3.5 mt-0.5 shrink-0" aria-hidden />
                      Safe to show the merchant. What Tikooh earned, the fee rate and every other organiser are left out
                      of this copy — not hidden in it. The settlement still names the service fee, because a statement
                      that does not add up raises more questions than it answers.
                    </p>
                  )}

                  {/* The nav again, for narrow screens. */}
                  <div className="lg:hidden border-t border-border pt-3">
                    <label className="text-sm block">
                      <span className="block text-xs text-muted-foreground mb-1">Report</span>
                      <select value={active} onChange={(e) => navigate(`/admin/reports/${e.target.value}`)}
                        className="w-full bg-secondary/60 border border-border rounded-lg px-3 py-2 text-sm text-foreground">
                        {Object.entries(grouped).map(([group, entries]) => (
                          <optgroup key={group} label={group}>
                            {entries.map((r) => <option key={r.key} value={r.key}>{r.title}</option>)}
                          </optgroup>
                        ))}
                      </select>
                    </label>
                  </div>
                </div>

                {/* ── The report ──────────────────────────────────────────── */}
                {!data ? (
                  <div className="flex items-center gap-2 text-muted-foreground py-20 justify-center">
                    <Loader2 className="w-4 h-4 animate-spin" aria-hidden /> Building the report…
                  </div>
                ) : (
                  <article className="space-y-6">
                    <Masthead report={data} />

                    {data.needs_event ? (
                      <div className="glass rounded-2xl p-8 text-center">
                        <CalendarDays className="w-6 h-6 mx-auto text-muted-foreground mb-3" aria-hidden />
                        <p className="text-sm text-muted-foreground max-w-sm mx-auto">
                          Pick an event above. This report is about the people at one door, so it has nothing to say
                          across all of them at once.
                        </p>
                      </div>
                    ) : (
                      <>
                        <Tiles tiles={data.tiles} />
                        {data.sections.map((s, i) => <SectionBlock key={`${s.title}-${i}`} section={s} />)}
                      </>
                    )}

                    <footer className="hidden print:block text-[10px] text-muted-foreground border-t border-border pt-3">
                      {data.scope.heading} · {data.title} · {data.scope.period} · Prepared by Tikooh on{" "}
                      {new Date(data.scope.generated_at).toLocaleDateString("en-KE", { day: "numeric", month: "long", year: "numeric" })}
                    </footer>
                  </article>
                )}
              </div>
            </div>
          )}
        </div>
      </main>
    </div>
  );
}
