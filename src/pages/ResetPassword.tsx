import { useState } from "react";
import { Link, useNavigate, useSearchParams } from "react-router-dom";
import { CheckCircle2, Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { PasswordInput } from "@/components/ui/password-input";
import { Label } from "@/components/ui/label";
import { api, errorMessage } from "@/lib/api";

/**
 * /forgot-password: ask for a reset link.
 * /reset-password?token=…&email=…[&invite=1]: choose a password from an
 * emailed link (a reset, or a team invite).
 */
export default function ResetPassword() {
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const token = params.get("token");
  const invite = params.get("invite") === "1";

  const [email, setEmail] = useState(params.get("email") ?? "");
  const [password, setPassword] = useState("");
  const [confirm, setConfirm] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<string | null>(null);

  const requestLink = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true); setError(null);
    try {
      const r = await api.post<{ message: string }>("auth/forgot-password", { email });
      setDone(r.message);
    } catch (err) {
      setError(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  const choose = async (e: React.FormEvent) => {
    e.preventDefault();
    if (password !== confirm) { setError("The two passwords don't match."); return; }
    setBusy(true); setError(null);
    try {
      await api.post("auth/reset-password", { email, token, password, password_confirmation: confirm, invite });
      navigate("/admin/login", { replace: true, state: { email, notice: "Password saved. Sign in with it now." } });
    } catch (err) {
      setError(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="min-h-screen flex items-center justify-center bg-background px-4 py-10">
      <div className="max-w-md w-full glass p-6 sm:p-8 rounded-2xl">
        <Link to="/" className="block mb-6">
          <img src="/assets/logo.png" alt="Tikooh" className="h-10 object-contain" />
        </Link>

        {token ? (
          <>
            <h1 className="text-2xl font-bold mb-1 text-foreground">{invite ? "Choose your password" : "Choose a new password"}</h1>
            <p className="text-sm text-muted-foreground mb-6 break-all">For {email}</p>
            {error && <div role="alert" className="mb-4 p-3 text-sm text-destructive bg-destructive/15 rounded-lg">{error}
              {/expired|used/i.test(error) && <> <Link to="/forgot-password" className="underline">Get a new link</Link>.</>}</div>}
            <form onSubmit={choose} className="space-y-4">
              <div className="space-y-1.5"><Label htmlFor="pw">Password (at least 8 characters)</Label>
                <PasswordInput id="pw" required minLength={8} autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} /></div>
              <div className="space-y-1.5"><Label htmlFor="pw2">Type it again</Label>
                <PasswordInput id="pw2" required minLength={8} autoComplete="new-password" value={confirm} onChange={(e) => setConfirm(e.target.value)} /></div>
              <Button type="submit" className="w-full" disabled={busy}>{busy ? <Loader2 className="w-4 h-4 animate-spin" /> : "Save password"}</Button>
            </form>
          </>
        ) : done ? (
          <div className="text-center space-y-3">
            <CheckCircle2 className="w-10 h-10 text-success mx-auto" />
            <h1 className="text-xl font-bold text-foreground">Check your email</h1>
            <p className="text-sm text-muted-foreground">{done} The link works for 1 hour.</p>
            <Button asChild variant="secondary" className="w-full"><Link to="/admin/login">Back to sign in</Link></Button>
          </div>
        ) : (
          <>
            <h1 className="text-2xl font-bold mb-1 text-foreground">Forgot your password?</h1>
            <p className="text-sm text-muted-foreground mb-6">Enter your login email and we'll send you a link to choose a new one.</p>
            {error && <div role="alert" className="mb-4 p-3 text-sm text-destructive bg-destructive/15 rounded-lg">{error}</div>}
            <form onSubmit={requestLink} className="space-y-4">
              <div className="space-y-1.5"><Label htmlFor="em">Email</Label>
                <Input id="em" type="email" required autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} /></div>
              <Button type="submit" className="w-full" disabled={busy}>{busy ? <Loader2 className="w-4 h-4 animate-spin" /> : "Email me a link"}</Button>
            </form>
            <p className="text-sm text-muted-foreground mt-6 text-center"><Link to="/admin/login" className="text-primary hover:underline">Back to sign in</Link></p>
          </>
        )}
      </div>
    </div>
  );
}
