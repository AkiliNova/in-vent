import { AlertCircle, Clock, RotateCw, Loader2 } from "lucide-react";
import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { Button } from "@/components/ui/button";
import { OrderStatus, holdLeft, supportsRetry } from "./payment";

interface Props {
  status: OrderStatus;
  /** Re-sends the M-Pesa prompt on the same order. */
  onRetry: () => void;
  /** Starts the same basket over once the hold has gone. */
  onRebuild?: () => void;
  busy?: boolean;
}

/**
 * What a buyer sees when a payment did not go through.
 *
 * The whole point is that it is not a dead end: the seats are usually still
 * theirs, so the page says what went wrong, what to do about it, and offers
 * the prompt again — rather than sending them back to pick tickets afresh.
 */
export default function RetryNotice({ status, onRetry, onRebuild, busy }: Props) {
  const [left, setLeft] = useState(() => holdLeft(status.expires_at));

  // The countdown is the honest bit: it tells the buyer the hold is real and
  // running, which is what makes trying again feel urgent rather than hopeless.
  useEffect(() => {
    if (!status.can_retry) return;
    const t = window.setInterval(() => setLeft(holdLeft(status.expires_at)), 1000);
    return () => window.clearInterval(t);
  }, [status.expires_at, status.can_retry]);

  if (status.status === "paid") return null;

  // An API that predates retrying says nothing about it. Offering a button it
  // cannot honour would fail, and saying "start the same order again" without
  // one is a dead end, so fall back to the plain route: back to the event.
  if (!supportsRetry(status)) {
    return (
      <div className="rounded-xl border border-destructive/40 bg-destructive/5 p-4 space-y-3">
        <div className="flex gap-2">
          <AlertCircle className="w-4 h-4 text-destructive shrink-0 mt-0.5" />
          <div className="space-y-1 min-w-0">
            <p className="text-sm font-medium text-foreground">The payment did not go through.</p>
            <p className="text-sm text-muted-foreground">
              Nothing has been charged. You can pick your tickets again and we will send a fresh M-Pesa prompt.
            </p>
          </div>
        </div>
        {status.event && (
          <Button asChild className="w-full">
            <Link to={`/e/${status.event.uuid}`}>Start again</Link>
          </Button>
        )}
      </div>
    );
  }

  const failure = status.failure;

  return (
    <div className="rounded-xl border border-destructive/40 bg-destructive/5 p-4 space-y-3">
      <div className="flex gap-2">
        <AlertCircle className="w-4 h-4 text-destructive shrink-0 mt-0.5" />
        <div className="space-y-1 min-w-0">
          <p className="text-sm font-medium text-foreground">
            {failure?.reason || "The payment did not go through."}
          </p>
          <p className="text-sm text-muted-foreground">
            {status.can_retry
              ? failure?.advice || "Send the prompt again and enter your M-Pesa PIN."
              : "The hold on these tickets ran out, but you can start the same order again."}
          </p>
        </div>
      </div>

      {status.can_retry ? (
        <>
          <Button onClick={onRetry} disabled={busy} className="w-full">
            {busy ? <Loader2 className="w-4 h-4 mr-2 animate-spin" /> : <RotateCw className="w-4 h-4 mr-2" />}
            Send the prompt again
          </Button>
          <div className="flex items-center justify-between text-xs text-muted-foreground">
            {left ? (
              <span className="flex items-center gap-1">
                <Clock className="w-3 h-3" /> Your tickets are held for {left}
              </span>
            ) : <span />}
            {(status.attempts_left ?? 0) > 0 && (status.attempts_left ?? 0) <= 2 && (
              <span>{status.attempts_left} {status.attempts_left === 1 ? "try" : "tries"} left</span>
            )}
          </div>
        </>
      ) : status.can_rebuild && onRebuild ? (
        <Button onClick={onRebuild} disabled={busy} variant="secondary" className="w-full">
          {busy ? <Loader2 className="w-4 h-4 mr-2 animate-spin" /> : <RotateCw className="w-4 h-4 mr-2" />}
          Start the same order again
        </Button>
      ) : null}
    </div>
  );
}
