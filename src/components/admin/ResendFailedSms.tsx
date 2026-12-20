import { useCallback, useEffect, useState } from "react";
import { Loader2, RefreshCw, Send, CheckCircle2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { toast } from "@/hooks/use-toast";
import { api, errorMessage } from "@/lib/api";

interface Reason {
  label: string;
  class: "no_credit" | "rejected" | "unknown" | "permanent";
  count: number;
  resendable: boolean;
}

interface Pending {
  total: number;
  /** Failures we could send again at all. */
  resendable: number;
  /** Of those, the ones we know for certain never arrived. */
  auto: number;
  reasons: Reason[];
  since: string;
}

interface Result {
  candidates: number;
  sent: number;
  failed: number;
  skipped: number;
  message: string;
}

/**
 * "Resend today's failures".
 *
 * The usual cause is the SMS account running out of credit part-way through a
 * batch — ticket confirmations included. Topping up does nothing for the texts
 * already dropped, so somebody has to say "go again", and this is that button.
 */
export default function ResendFailedSms({ onDone }: { onDone?: () => void }) {
  const [pending, setPending] = useState<Pending | null>(null);
  const [busy, setBusy] = useState(false);
  const [includeUnknown, setIncludeUnknown] = useState(false);

  const load = useCallback(() => {
    api.get<Pending>("admin/messages/failed-sms")
      .then(setPending)
      .catch(() => setPending(null));
  }, []);

  useEffect(load, [load]);

  if (!pending || pending.total === 0) return null;

  // Only what the current switch position would actually send.
  const willSend = includeUnknown ? pending.resendable : pending.auto;
  const unsure = pending.resendable - pending.auto;

  const resend = async () => {
    setBusy(true);
    try {
      const r = await api.post<Result>("admin/messages/resend-failed-sms", { include_unknown: includeUnknown });
      toast({
        title: r.sent > 0 ? `Resent ${r.sent} ${r.sent === 1 ? "message" : "messages"}` : "Nothing went out",
        description: r.failed > 0 ? `${r.failed} failed again — check the SMS balance.` : r.message,
      });
      load();
      onDone?.();
    } catch (e) {
      toast({ title: "Couldn't resend", description: errorMessage(e), variant: "destructive" });
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="glass rounded-2xl border-amber-500/40 p-4 md:p-5 space-y-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="font-semibold text-foreground flex items-center gap-2">
            <RefreshCw className="w-4 h-4 text-amber-500" />
            {pending.total} SMS failed today
          </h2>
          <p className="text-sm text-muted-foreground mt-0.5">
            {willSend > 0
              ? `${willSend} can go out again. Each failure is only ever resent once.`
              : "None of them can be safely resent — the numbers or the opt-outs are the problem, not us."}
          </p>
        </div>
        <Button onClick={resend} disabled={busy || willSend === 0} className="shrink-0">
          {busy ? <Loader2 className="w-4 h-4 mr-2 animate-spin" /> : <Send className="w-4 h-4 mr-2" />}
          {busy ? "Sending…" : `Resend ${willSend}`}
        </Button>
      </div>

      <div className="flex flex-wrap gap-2">
        {pending.reasons.map((r) => (
          <span
            key={r.label}
            className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs ${
              r.resendable ? "bg-amber-500/10 text-amber-600 dark:text-amber-400" : "bg-muted text-muted-foreground"
            }`}
          >
            <span className="tabular-nums font-semibold">{r.count}</span>
            {r.label}
            {!r.resendable && " · not resendable"}
          </span>
        ))}
      </div>

      {unsure > 0 && (
        <label className="flex items-start gap-2.5 text-sm text-muted-foreground cursor-pointer">
          <input
            type="checkbox"
            checked={includeUnknown}
            onChange={(e) => setIncludeUnknown(e.target.checked)}
            className="mt-0.5 h-4 w-4 rounded border-input accent-primary"
          />
          <span>
            Also send the {unsure} we aren&apos;t sure about.{" "}
            <span className="text-muted-foreground/80">
              Those timed out or errored mid-send, so a few may already have arrived — the recipient could get it twice.
            </span>
          </span>
        </label>
      )}

      <p className="text-xs text-muted-foreground flex items-center gap-1.5">
        <CheckCircle2 className="w-3.5 h-3.5 text-success" />
        Credit failures also retry on their own every hour, so a top-up clears the backlog without anyone pressing this.
      </p>
    </div>
  );
}
