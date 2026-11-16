import { useState } from "react";
import { Link, useLocation, useNavigate } from "react-router-dom";
import { homeFor } from "@/components/shell/nav";
import { useAuth } from "@/context/AuthContext";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { PasswordInput } from "@/components/ui/password-input";
import { Label } from "@/components/ui/label";
import { errorMessage } from "@/lib/api";

const AdminLogin = () => {
  const { login } = useAuth();
  const navigate = useNavigate();
  // After choosing a password from an emailed link: prefill and say so.
  const arrived = (useLocation().state ?? {}) as { email?: string; notice?: string };

  const [email, setEmail] = useState(arrived.email ?? "");
  const [password, setPassword] = useState("");
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setLoading(true);
    setError(null);

    try {
      const user = await login(email, password);
      navigate(homeFor(user));
    } catch (err) {
      setError(errorMessage(err));
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="min-h-screen flex items-center justify-center bg-background px-4">
      <div className="max-w-md w-full glass p-8 rounded-2xl">
        <Link to="/" className="block mb-6">
          <img src="/assets/logo.png" alt="Tikooh" className="h-10 object-contain" />
        </Link>
        <h1 className="text-2xl font-bold mb-1 text-foreground">Welcome back</h1>
        <p className="text-sm text-muted-foreground mb-6">Sign in to manage your events and wallet.</p>

        {arrived.notice && !error && (
          <div role="status" className="mb-4 p-3 text-sm text-success bg-success/15 rounded-lg">{arrived.notice}</div>
        )}

        {error && (
          <div role="alert" className="mb-4 p-3 text-sm text-destructive bg-destructive/15 rounded-lg">
            {error}
          </div>
        )}

        <form onSubmit={handleSubmit} className="space-y-4">
          <div className="space-y-1.5">
            <Label htmlFor="email">Email</Label>
            <Input id="email" type="email" autoComplete="email" value={email}
              onChange={(e) => setEmail(e.target.value)} required />
          </div>

          <div className="space-y-1.5">
            <div className="flex items-center justify-between">
              <Label htmlFor="password">Password</Label>
              <Link to={`/forgot-password${email ? `?email=${encodeURIComponent(email)}` : ""}`} className="text-xs text-primary hover:underline">Forgot password?</Link>
            </div>
            <PasswordInput id="password" autoComplete="current-password" value={password}
              onChange={(e) => setPassword(e.target.value)} required />
          </div>

          <Button type="submit" className="w-full" disabled={loading}>
            {loading ? "Signing in…" : "Sign in"}
          </Button>
        </form>

        <p className="text-sm text-muted-foreground mt-6 text-center">
          New organiser? <Link to="/onboarding" className="text-primary hover:underline">Create an account</Link>
        </p>
      </div>
    </div>
  );
};

export default AdminLogin;
