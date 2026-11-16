import { Navigate } from "react-router-dom";
import Navigation from "@/components/Navigation";
import TeamManager from "@/components/team/TeamManager";
import { useAuth } from "@/context/AuthContext";

/** Organisers add co-organisers and door staff (ushers) to their account. */
export default function Team() {
  const { user } = useAuth();
  if (user?.role === "super_admin") return <Navigate to="/admin/organisers" replace />;
  if (user && user.role !== "organizer") return <Navigate to="/scanner" replace />;

  return (
    <div className="min-h-screen bg-background">
      <Navigation />
      <main className="pt-24 pb-12 px-4 md:px-6">
        <div className="container mx-auto max-w-3xl space-y-5">
          <div>
            <h1 className="text-3xl font-bold text-foreground">Team</h1>
            <p className="text-muted-foreground">
              Give ushers their own login for the door, and add co-organisers. Everyone signs in with their own email.
            </p>
          </div>
          <div className="glass rounded-2xl pb-2">
            <TeamManager listPath="team" memberPath={(id) => `team/${id}`} selfId={user?.id} />
          </div>
        </div>
      </main>
    </div>
  );
}
