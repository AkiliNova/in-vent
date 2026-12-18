import { useEffect, useState } from "react";
import { AlertTriangle, CheckCircle2, Copy, Loader2, Trash2 } from "lucide-react";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Badge } from "@/components/ui/badge";
import { toast } from "@/hooks/use-toast";
import { api, errorMessage } from "@/lib/api";

export interface PaymentRails {
  kopokopo: {
    enabled: boolean;
    configured: boolean;
    collects_directly: boolean;
    has_api_key: boolean;
    sandbox: boolean;
    till_number: string | null;
    source: "own" | "platform" | "none";
    own_keys: { client_id: boolean; client_secret: boolean; api_key: boolean };
    updated_at: string | null;
    webhook_url: string;
  };
  mpesa: { enabled: boolean; configured: boolean };
  checkout_order: string[];
}

const SECRETS = [
  { key: "client_id", label: "Client ID (application key)" },
  { key: "client_secret", label: "Client secret" },
  { key: "api_key", label: "API key (signs their callbacks)" },
] as const;

/**
 * Super admin: puts one organiser on Kopo Kopo instead of the platform
 * paybill. Secrets are write-only — the API never sends them back, so a
 * blank field here means "leave it as it is".
 */
export default function PaymentRailsDialog({
  tenantId, organisation, open, onClose, onSaved,
}: {
  tenantId: string | number;
  organisation: string;
  open: boolean;
  onClose: () => void;
  onSaved?: (rails: PaymentRails) => void;
}) {
  const [rails, setRails] = useState<PaymentRails | null>(null);
  const [till, setTill] = useState("");
  const [secrets, setSecrets] = useState<Record<string, string>>({});
  const [sandbox, setSandbox] = useState(false);
  const [saving, setSaving] = useState(false);

  const load = () => api.get<PaymentRails>(`admin/organisers/${tenantId}/payments`)
    .then((r) => { setRails(r); setTill(r.kopokopo.till_number ?? ""); setSandbox(r.kopokopo.sandbox); setSecrets({}); })
    .catch((e) => toast({ title: "Couldn't load payment settings", description: errorMessage(e), variant: "destructive" }));

  useEffect(() => { if (open) load(); }, [open]); // eslint-disable-line react-hooks/exhaustive-deps

  const save = async (body: Record<string, unknown>, ok: string) => {
    setSaving(true);
    try {
      const r = await api.put<PaymentRails & { message: string }>(`admin/organisers/${tenantId}/payments`, body);
      setRails(r);
      setTill(r.kopokopo.till_number ?? "");
      setSandbox(r.kopokopo.sandbox);
      setSecrets({});
      onSaved?.(r);
      toast({ title: ok });
    } catch (e) {
      toast({ title: "Not saved", description: errorMessage(e), variant: "destructive" });
    } finally {
      setSaving(false);
    }
  };

  const k = rails?.kopokopo;
  const dirty = till !== (k?.till_number ?? "") || sandbox !== (k?.sandbox ?? false)
    || SECRETS.some((s) => (secrets[s.key] ?? "").trim() !== "");

  return (
    <Dialog open={open} onOpenChange={(v) => !v && onClose()}>
      <DialogContent className="max-w-xl max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>Payments for {organisation}</DialogTitle>
          <DialogDescription>
            Buyers always see the same M-Pesa prompt. This decides where the money lands: the platform paybill, or this organiser's own Kopo Kopo till.
          </DialogDescription>
        </DialogHeader>

        {!rails || !k ? (
          <div className="py-10 text-center"><Loader2 className="mx-auto w-5 h-5 animate-spin text-primary" /></div>
        ) : (
          <div className="space-y-5 py-2">
            <div className="rounded-xl border border-border p-4 space-y-3">
              <div className="flex items-start justify-between gap-4">
                <div>
                  <div className="font-medium text-foreground">Collect through Kopo Kopo</div>
                  <p className="text-xs text-muted-foreground mt-0.5">
                    {k.enabled
                      ? "Their buyers are charged into the Kopo Kopo till below."
                      : "Off — their buyers pay the platform paybill."}
                  </p>
                </div>
                <Switch checked={k.enabled} disabled={saving}
                  onCheckedChange={(v) => save({ enabled: v }, v ? "Kopo Kopo switched on" : "Kopo Kopo switched off")} />
              </div>

              <div className="flex flex-wrap items-center gap-2 text-xs">
                {k.configured
                  ? <Badge variant="outline" className="border-success/50 text-success"><CheckCircle2 className="w-3 h-3 mr-1" /> Credentials ready</Badge>
                  : <Badge variant="outline" className="border-yellow-500/50 text-yellow-500"><AlertTriangle className="w-3 h-3 mr-1" /> Credentials missing</Badge>}
                {k.sandbox && <Badge variant="outline" className="border-yellow-500/50 text-yellow-500">Sandbox</Badge>}
                <span className="text-muted-foreground">
                  {k.source === "own" ? "Their own Kopo Kopo application"
                    : k.source === "platform" ? "Using the platform's Kopo Kopo application"
                    : "No Kopo Kopo application configured"}
                </span>
              </div>

              {k.enabled && !k.configured && (
                <p className="text-xs text-destructive">Switched on but not configured — checkout falls back to the paybill until the keys below are filled in.</p>
              )}
              {k.configured && !k.has_api_key && (
                <p className="text-xs text-destructive">No API key, so Kopo Kopo's payment results can't be verified and no ticket will be issued. Add it below.</p>
              )}
              <p className="text-xs text-muted-foreground">
                Checkout order: {rails.checkout_order.length ? rails.checkout_order.join(" → ") : "nothing configured"}
              </p>
              {k.enabled && k.collects_directly && (
                <p className="text-xs text-yellow-500">
                  Buyers pay this organiser's own till directly, so these sales never reach the Tikooh wallet and no platform fee is taken on them. Invoice the fee separately, or put them on the platform's Kopo Kopo application instead by removing their keys below.
                </p>
              )}
            </div>

            <form className="space-y-4" onSubmit={(e) => {
              e.preventDefault();
              const body: Record<string, unknown> = { till_number: till.trim(), sandbox };
              SECRETS.forEach((s) => { if ((secrets[s.key] ?? "").trim()) body[s.key] = secrets[s.key].trim(); });
              save(body, "Kopo Kopo credentials saved");
            }}>
              <div className="space-y-1.5">
                <Label htmlFor="kk-till">Till / online payments account</Label>
                <Input id="kk-till" value={till} onChange={(e) => setTill(e.target.value)} placeholder="K123456" autoComplete="off" />
                <p className="text-xs text-muted-foreground">From the Kopo Kopo dashboard. Money is collected into this till.</p>
              </div>

              {SECRETS.map((s) => (
                <div key={s.key} className="space-y-1.5">
                  <Label htmlFor={`kk-${s.key}`}>{s.label}</Label>
                  <Input id={`kk-${s.key}`} type="password" autoComplete="new-password"
                    placeholder={k.own_keys[s.key] ? "•••••••• (set — leave blank to keep)" : "Not set"}
                    value={secrets[s.key] ?? ""} onChange={(e) => setSecrets((v) => ({ ...v, [s.key]: e.target.value }))} />
                </div>
              ))}

              <div className="flex items-center justify-between rounded-xl border border-border p-3">
                <div>
                  <div className="text-sm font-medium text-foreground">Sandbox</div>
                  <p className="text-xs text-muted-foreground">Test against sandbox.kopokopo.com. No real money moves.</p>
                </div>
                <Switch checked={sandbox} onCheckedChange={setSandbox} />
              </div>

              <div className="rounded-xl bg-secondary/60 p-3 text-xs">
                <div className="font-medium text-foreground mb-1">Webhook URL for the Kopo Kopo dashboard</div>
                <div className="flex items-center gap-2">
                  <code className="break-all text-muted-foreground">{k.webhook_url}</code>
                  <Button type="button" size="icon" variant="ghost" className="h-7 w-7 shrink-0"
                    onClick={() => { navigator.clipboard.writeText(k.webhook_url); toast({ title: "Copied" }); }}>
                    <Copy className="w-3.5 h-3.5" />
                  </Button>
                </div>
                <p className="mt-1 text-muted-foreground">STK results come back here automatically. Only needed for payments made straight to the till.</p>
              </div>

              <DialogFooter className="gap-2 sm:gap-2">
                {k.source === "own" && (
                  <Button type="button" variant="outline" className="text-destructive mr-auto" disabled={saving}
                    onClick={() => save({ clear_credentials: true }, "Their Kopo Kopo keys were removed")}>
                    <Trash2 className="w-4 h-4 mr-2" /> Remove their keys
                  </Button>
                )}
                <Button type="button" variant="outline" onClick={onClose}>Close</Button>
                <Button type="submit" disabled={saving || !dirty}>
                  {saving ? <Loader2 className="w-4 h-4 mr-2 animate-spin" /> : null}Save credentials
                </Button>
              </DialogFooter>
            </form>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}
