import { useEffect, useState } from "react";
import { Loader2, MoreVertical, UserPlus, Mail, KeyRound, ShieldCheck, ScanLine, UserX, UserCheck } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { PasswordInput } from "@/components/ui/password-input";
import { Label } from "@/components/ui/label";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from "@/components/ui/dialog";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";
import { toast } from "@/hooks/use-toast";
import { api, errorMessage } from "@/lib/api";

export interface TeamMember {
  id: number; name: string; email: string; phone: string | null; role: string;
  is_active: boolean; pending: boolean; created_at: string; last_login_at: string | null;
}

type Role = "organizer" | "staff";

const ROLES: { id: Role; label: string; hint: string; icon: typeof ShieldCheck }[] = [
  { id: "organizer", label: "Organiser", hint: "Everything: events, guests, sales, wallet, campaigns, settings and team.", icon: ShieldCheck },
  { id: "staff", label: "Door staff", hint: "Check-in scanner, guest list and door registration only. No money or settings.", icon: ScanLine },
];
const roleLabel = (r: string) => (r === "staff" ? "Door staff" : r === "organizer" ? "Organiser" : r);

const when = (d: string | null) => d
  ? new Date(d).toLocaleString("en-KE", { day: "numeric", month: "short", year: "numeric", hour: "numeric", minute: "2-digit" })
  : "Never";

interface Props {
  /** GET + POST: the team list and "add person". */
  listPath: string;
  /** PUT, plus /password and /invite, for one person. */
  memberPath: (id: number) => string;
  /** The signed-in user, who can't remove their own access. */
  selfId?: number;
  /** Rows already loaded by the page (admin detail), to skip the first fetch. */
  initial?: TeamMember[];
  onChange?: () => void;
}

const blank = { name: "", email: "", phone: "", role: "staff" as Role, how: "email" as "email" | "password", password: "" };

/** Who can sign in to an organiser account: add, change role, deactivate, passwords. */
export default function TeamManager({ listPath, memberPath, selfId, initial, onChange }: Props) {
  const [rows, setRows] = useState<TeamMember[] | null>(initial ?? null);
  const [adding, setAdding] = useState(false);
  const [form, setForm] = useState(blank);
  const [busy, setBusy] = useState(false);
  const [pwFor, setPwFor] = useState<TeamMember | null>(null);
  const [pw, setPw] = useState("");

  const load = () => api.get<{ data: TeamMember[] }>(listPath).then((r) => setRows(r.data))
    .catch((e) => toast({ title: "Couldn't load the team", description: errorMessage(e), variant: "destructive" }));
  useEffect(() => { if (!initial) load(); }, [listPath]); // eslint-disable-line react-hooks/exhaustive-deps

  const changed = () => { load(); onChange?.(); };

  const act = async (fn: () => Promise<{ message?: string } | unknown>, ok: string) => {
    setBusy(true);
    try {
      const r = await fn() as { message?: string } | undefined;
      toast({ title: r && typeof r === "object" && "message" in r && r.message ? r.message : ok });
      changed();
      return true;
    } catch (e) {
      toast({ title: "Not done", description: errorMessage(e), variant: "destructive" });
      return false;
    } finally {
      setBusy(false);
    }
  };

  const add = async (e: React.FormEvent) => {
    e.preventDefault();
    const body = {
      name: form.name.trim(), email: form.email.trim(), phone: form.phone.trim() || null, role: form.role,
      password: form.how === "password" ? form.password : null,
    };
    const ok = await act(() => api.post(listPath, body),
      form.how === "email" ? `Invite emailed to ${body.email}` : `${body.name} can sign in now`);
    if (ok) { setAdding(false); setForm(blank); }
  };

  const savePassword = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!pwFor) return;
    const ok = await act(() => api.post(`${memberPath(pwFor.id)}/password`, { password: pw }), "Password set");
    if (ok) { setPwFor(null); setPw(""); }
  };

  const set = (k: keyof typeof blank) => (e: React.ChangeEvent<HTMLInputElement>) => setForm((f) => ({ ...f, [k]: e.target.value }));

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-3 px-4 pt-4 sm:px-5">
        <p className="text-sm text-muted-foreground max-w-xl">
          Everyone who can sign in to this account. Door staff only get the scanner, guest list and door registration.
        </p>
        <Button size="sm" onClick={() => setAdding(true)}><UserPlus className="w-4 h-4 mr-2" /> Add person</Button>
      </div>

      {!rows ? (
        <div className="flex justify-center py-10"><Loader2 className="w-5 h-5 animate-spin text-primary" /></div>
      ) : rows.length === 0 ? (
        <div className="px-5 py-10 text-center text-sm text-muted-foreground">
          Nobody can sign in to this account yet. Add an organiser so someone can run its events.
        </div>
      ) : (
        <ul className="divide-y divide-border">
          {rows.map((u) => {
            const self = u.id === selfId;
            return (
              <li key={u.id} className={`flex items-start gap-3 px-4 py-3 sm:px-5 ${u.is_active ? "" : "opacity-60"}`}>
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span className="font-medium text-foreground break-all">{u.name}</span>
                    {self && <span className="text-xs text-muted-foreground">(you)</span>}
                    <Badge variant="outline" className={u.role === "organizer" ? "border-primary/50 text-primary" : ""}>{roleLabel(u.role)}</Badge>
                    {!u.is_active
                      ? <Badge variant="outline" className="border-destructive/50 text-destructive">Deactivated</Badge>
                      : u.pending && <Badge variant="outline" className="border-yellow-500/50 text-yellow-500">Invited · no password yet</Badge>}
                  </div>
                  <div className="text-xs text-muted-foreground break-all mt-0.5">{u.email}{u.phone ? ` · ${u.phone}` : ""}</div>
                  <div className="text-[11px] text-muted-foreground/80 mt-0.5">Last sign-in: {when(u.last_login_at)}</div>
                </div>

                <DropdownMenu>
                  <DropdownMenuTrigger asChild>
                    <Button variant="ghost" size="icon" className="shrink-0" aria-label={`Manage ${u.name}`} disabled={busy}>
                      <MoreVertical className="w-4 h-4" />
                    </Button>
                  </DropdownMenuTrigger>
                  <DropdownMenuContent align="end" className="w-56">
                    <DropdownMenuItem onSelect={() => act(() => api.post(`${memberPath(u.id)}/invite`), "Link sent")}>
                      <Mail className="w-4 h-4 mr-2" /> {u.pending ? "Resend invite email" : "Email a reset link"}
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => { setPw(""); setPwFor(u); }}>
                      <KeyRound className="w-4 h-4 mr-2" /> Set a password…
                    </DropdownMenuItem>
                    {!self && (
                      <>
                        <DropdownMenuSeparator />
                        {u.role === "staff" ? (
                          <DropdownMenuItem onSelect={() => act(() => api.put(memberPath(u.id), { role: "organizer" }), `${u.name} is now an organiser`)}>
                            <ShieldCheck className="w-4 h-4 mr-2" /> Make organiser
                          </DropdownMenuItem>
                        ) : (
                          <DropdownMenuItem onSelect={() => act(() => api.put(memberPath(u.id), { role: "staff" }), `${u.name} is now door staff`)}>
                            <ScanLine className="w-4 h-4 mr-2" /> Make door staff
                          </DropdownMenuItem>
                        )}
                        {u.is_active ? (
                          <DropdownMenuItem className="text-destructive focus:text-destructive"
                            onSelect={() => act(() => api.put(memberPath(u.id), { is_active: false }), `${u.name} can no longer sign in`)}>
                            <UserX className="w-4 h-4 mr-2" /> Deactivate
                          </DropdownMenuItem>
                        ) : (
                          <DropdownMenuItem onSelect={() => act(() => api.put(memberPath(u.id), { is_active: true }), `${u.name} can sign in again`)}>
                            <UserCheck className="w-4 h-4 mr-2" /> Reactivate
                          </DropdownMenuItem>
                        )}
                      </>
                    )}
                  </DropdownMenuContent>
                </DropdownMenu>
              </li>
            );
          })}
        </ul>
      )}

      {/* Add person */}
      <Dialog open={adding} onOpenChange={(o) => { setAdding(o); if (!o) setForm(blank); }}>
        <DialogContent className="max-w-lg max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Add a person</DialogTitle>
            <DialogDescription>They sign in at tikooh.com with their email.</DialogDescription>
          </DialogHeader>
          <form id="add-member" onSubmit={add} className="space-y-4">
            <div className="grid gap-4 sm:grid-cols-2">
              <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="tm-name">Name</Label>
                <Input id="tm-name" required value={form.name} onChange={set("name")} autoComplete="off" /></div>
              <div className="space-y-1.5"><Label htmlFor="tm-email">Email (their login)</Label>
                <Input id="tm-email" type="email" required value={form.email} onChange={set("email")} autoComplete="off" /></div>
              <div className="space-y-1.5"><Label htmlFor="tm-phone">Phone (optional)</Label>
                <Input id="tm-phone" type="tel" value={form.phone} onChange={set("phone")} placeholder="0712 345 678" /></div>
            </div>

            <fieldset>
              <legend className="text-sm font-medium mb-2">What can they do?</legend>
              <div className="grid gap-2 sm:grid-cols-2">
                {ROLES.map((r) => (
                  <button key={r.id} type="button" aria-pressed={form.role === r.id} onClick={() => setForm((f) => ({ ...f, role: r.id }))}
                    className={`text-left rounded-xl border p-3 ${form.role === r.id ? "border-primary bg-primary/10" : "border-border hover:border-primary/50"}`}>
                    <r.icon className={`w-5 h-5 mb-1 ${form.role === r.id ? "text-primary" : "text-muted-foreground"}`} />
                    <div className="text-sm font-medium text-foreground">{r.label}</div>
                    <div className="text-xs text-muted-foreground">{r.hint}</div>
                  </button>
                ))}
              </div>
            </fieldset>

            <fieldset>
              <legend className="text-sm font-medium mb-2">How will they get a password?</legend>
              <div className="space-y-2 text-sm">
                <label className="flex items-start gap-2">
                  <input type="radio" name="tm-how" className="mt-1" checked={form.how === "email"} onChange={() => setForm((f) => ({ ...f, how: "email" }))} />
                  <span><span className="text-foreground">Email them a link</span><span className="block text-xs text-muted-foreground">They choose their own. The link works for 3 days.</span></span>
                </label>
                <label className="flex items-start gap-2">
                  <input type="radio" name="tm-how" className="mt-1" checked={form.how === "password"} onChange={() => setForm((f) => ({ ...f, how: "password" }))} />
                  <span><span className="text-foreground">Set one now</span><span className="block text-xs text-muted-foreground">For ushers without email access. Tell them in person.</span></span>
                </label>
              </div>
              {form.how === "password" && (
                <div className="mt-3 space-y-1.5"><Label htmlFor="tm-pw">Password (at least 8 characters)</Label>
                  <PasswordInput id="tm-pw" required minLength={8} value={form.password} onChange={set("password")} autoComplete="new-password" /></div>
              )}
            </fieldset>
          </form>
          <DialogFooter>
            <Button variant="secondary" onClick={() => setAdding(false)}>Cancel</Button>
            <Button type="submit" form="add-member" disabled={busy}>
              {busy ? <Loader2 className="w-4 h-4 animate-spin" /> : form.how === "email" ? "Add & email invite" : "Add person"}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Set password */}
      <Dialog open={!!pwFor} onOpenChange={(o) => { if (!o) { setPwFor(null); setPw(""); } }}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>Set a password</DialogTitle>
            <DialogDescription>
              For {pwFor?.name} ({pwFor?.email}). They'll be signed out of other devices.
            </DialogDescription>
          </DialogHeader>
          <form id="set-pw" onSubmit={savePassword} className="space-y-1.5">
            <Label htmlFor="tm-newpw">New password (at least 8 characters)</Label>
            <PasswordInput id="tm-newpw" required minLength={8} value={pw} onChange={(e) => setPw(e.target.value)} autoComplete="new-password" />
          </form>
          <DialogFooter>
            <Button variant="secondary" onClick={() => setPwFor(null)}>Cancel</Button>
            <Button type="submit" form="set-pw" disabled={busy}>{busy ? <Loader2 className="w-4 h-4 animate-spin" /> : "Set password"}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
