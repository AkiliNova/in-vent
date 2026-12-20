import { useEffect, useState } from "react";
import { Navigate, Link } from "react-router-dom";
import { Loader2, MessageSquareQuote, ThumbsUp, ThumbsDown, Minus, ExternalLink } from "lucide-react";
import Navigation from "@/components/Navigation";
import Pager from "@/components/Pager";
import { toast } from "@/hooks/use-toast";
import { useAuth } from "@/context/AuthContext";
import { api, errorMessage, isMissingEndpoint, kes } from "@/lib/api";
import type { Page } from "@/lib/paging";

interface Row {
  id: number;
  score: number | null;
  sentiment: "promoter" | "passive" | "detractor" | "unanswered";
  comment: string | null;
  organiser: string | null;
  contact: string | null;
  event: { uuid: string; title: string; start_date: string } | null;
  snapshot: {
    tickets?: number;
    gross?: number;
    net?: number;
    conversion?: number | null;
    lost_value?: number;
    check_in_rate?: number | null;
  } | null;
  asked_at: string | null;
  answered_at: string | null;
}

interface Summary {
  asked: number;
  answered: number;
  average: number | null;
  promoters: number;
  passives: number;
  detractors: number;
}

const when = (d: string | null) =>
  d ? new Date(d).toLocaleDateString("en-KE", { day: "numeric", month: "short", year: "numeric" }) : "—";

function Score({ row }: { row: Row }) {
  if (row.score === null) {
    return <span className="text-xs text-muted-foreground">Waiting for an answer</span>;
  }

  const style = row.sentiment === "promoter"
    ? { cls: "text-success", Icon: ThumbsUp }
    : row.sentiment === "detractor"
      ? { cls: "text-destructive", Icon: ThumbsDown }
      : { cls: "text-yellow-500", Icon: Minus };

  return (
    <span className={`inline-flex items-center gap-1.5 font-semibold ${style.cls}`}>
      <style.Icon className="w-4 h-4" /> {row.score}/5
    </span>
  );
}

/**
 * What organisers think of Tikooh.
 *
 * Thirteen of sixteen organisers have never sold a ticket, and until now
 * nobody had asked any of them why. Every row here is one event's verdict from
 * the person paying the platform 10%.
 */
export default function AdminFeedback() {
  const { user } = useAuth();
  const [page, setPage] = useState<Page<Row> | null>(null);
  const [summary, setSummary] = useState<Summary | null>(null);
  const [n, setN] = useState(1);
  const [loading, setLoading] = useState(true);
  // This screen can be newer than the endpoint behind it; say so plainly.
  const [absent, setAbsent] = useState(false);

  useEffect(() => {
    setLoading(true);
    api.get<{ summary: Summary; feedback: Page<Row> }>(`admin/organiser-feedback?page=${n}&per_page=25`)
      .then((r) => { setSummary(r.summary); setPage(r.feedback); setAbsent(false); })
      .catch((e) => {
        if (isMissingEndpoint(e)) { setAbsent(true); return; }
        toast({ title: "Couldn't load feedback", description: errorMessage(e), variant: "destructive" });
      })
      .finally(() => setLoading(false));
  }, [n]);

  if (user?.role !== "super_admin") return <Navigate to="/dashboard" replace />;

  return (
    <div className="min-h-screen bg-background">
      <Navigation />
      <main className="pt-24 pb-12 px-4 md:px-6">
        <div className="container mx-auto max-w-5xl space-y-6">
          <div>
            <h1 className="text-3xl font-bold text-foreground">Organiser feedback</h1>
            <p className="text-muted-foreground">
              Asked once after each event ends, with that event's numbers attached. A score of 1 or 2 also
              pings the ops chat the same day.
            </p>
          </div>

          {summary && (
            <div className="grid grid-cols-2 md:grid-cols-5 gap-3">
              {[
                { label: "Average score", value: summary.average != null ? `${summary.average}/5` : "—" },
                { label: "Answered", value: `${summary.answered} of ${summary.asked}` },
                { label: "Happy (4–5)", value: summary.promoters.toLocaleString(), good: summary.promoters > 0 },
                { label: "Lukewarm (3)", value: summary.passives.toLocaleString() },
                { label: "Unhappy (1–2)", value: summary.detractors.toLocaleString(), bad: summary.detractors > 0 },
              ].map((s) => (
                <div key={s.label} className={`glass rounded-2xl p-4 ${s.bad ? "border-destructive/40" : ""}`}>
                  <div className={`text-xl font-bold tabular-nums ${s.bad ? "text-destructive" : s.good ? "text-success" : "text-foreground"}`}>
                    {s.value}
                  </div>
                  <div className="text-xs text-muted-foreground mt-0.5">{s.label}</div>
                </div>
              ))}
            </div>
          )}

          {absent ? (
            <div className="glass rounded-2xl p-8 text-center space-y-2">
              <MessageSquareQuote className="w-8 h-8 text-muted-foreground mx-auto" />
              <p className="text-foreground font-medium">Not switched on yet.</p>
              <p className="text-sm text-muted-foreground">
                This screen is ready, but the server it reads from has not been updated yet.
              </p>
            </div>
          ) : loading && !page ? (
            <div className="py-16 text-center"><Loader2 className="w-6 h-6 animate-spin text-primary mx-auto" /></div>
          ) : !page?.data.length ? (
            <div className="glass rounded-2xl p-8 text-center space-y-2">
              <MessageSquareQuote className="w-8 h-8 text-muted-foreground mx-auto" />
              <p className="text-foreground font-medium">Nobody has been asked yet.</p>
              <p className="text-sm text-muted-foreground">
                The first recap goes out the morning after an event ends.
              </p>
            </div>
          ) : (
            <>
              <div className="space-y-3">
                {page.data.map((r) => (
                  <div key={r.id} className="glass rounded-2xl p-4 space-y-3">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                      <div className="min-w-0">
                        <div className="font-medium text-foreground flex items-center gap-1.5">
                          {r.organiser || "Unknown organiser"}
                          {r.event?.uuid && (
                            <Link to={`/e/${r.event.uuid}`} target="_blank" className="text-muted-foreground hover:text-primary">
                              <ExternalLink className="w-3 h-3" />
                            </Link>
                          )}
                        </div>
                        <div className="text-sm text-muted-foreground truncate">
                          {r.event?.title || "Event removed"}
                          {r.contact ? ` · ${r.contact}` : ""}
                        </div>
                      </div>
                      <div className="text-right shrink-0">
                        <Score row={r} />
                        <div className="text-xs text-muted-foreground mt-0.5">
                          {r.answered_at ? when(r.answered_at) : `asked ${when(r.asked_at)}`}
                        </div>
                      </div>
                    </div>

                    {r.comment && (
                      <blockquote className="border-l-2 border-primary/50 pl-3 text-sm text-foreground/90 whitespace-pre-line">
                        {r.comment}
                      </blockquote>
                    )}

                    {r.snapshot && (
                      // The numbers as they stood when we asked, so a verdict
                      // can be read against the event it was actually about.
                      <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground pt-1 border-t border-border">
                        <span>{(r.snapshot.tickets ?? 0).toLocaleString()} tickets</span>
                        <span>{kes(r.snapshot.gross ?? 0)} collected</span>
                        <span>{kes(r.snapshot.net ?? 0)} theirs</span>
                        {r.snapshot.conversion != null && (
                          <span className={r.snapshot.conversion < 85 ? "text-destructive" : ""}>
                            {r.snapshot.conversion}% checkout
                          </span>
                        )}
                        {(r.snapshot.lost_value ?? 0) > 0 && (
                          <span className="text-destructive">{kes(r.snapshot.lost_value!)} lost</span>
                        )}
                        {r.snapshot.check_in_rate != null && <span>{r.snapshot.check_in_rate}% turned up</span>}
                      </div>
                    )}
                  </div>
                ))}
              </div>

              <Pager page={page} onChange={setN} noun="verdicts" />
            </>
          )}
        </div>
      </main>
    </div>
  );
}
