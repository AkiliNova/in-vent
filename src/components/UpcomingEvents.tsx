"use client";

import { useEffect, useMemo, useState } from "react";
import { fetchPublicEvents, type PublicEvent } from "@/lib/api";
import { ArrowRight } from "lucide-react";
import { Link } from "react-router-dom";
import EventCard from "@/components/EventCard";

/**
 * The events themselves, which is what a visitor came for.
 *
 * Two deliberate choices. First, upcoming events and past ones are kept apart:
 * mixing them, as the old grid did, made a quiet week look like a dead site,
 * because a buyer cannot tell at a glance which of eight cards they can
 * actually act on. Second, the category chips carry real counts, so a chip
 * never leads to an empty page.
 */

const MAX_UPCOMING = 8;
const MAX_PAST = 4;

export default function UpcomingEvents() {
  const [upcoming, setUpcoming] = useState<PublicEvent[]>([]);
  const [past, setPast] = useState<PublicEvent[]>([]);
  const [loading, setLoading] = useState(true);
  const [category, setCategory] = useState("");

  useEffect(() => {
    let live = true;

    Promise.all([
      fetchPublicEvents().catch(() => [] as PublicEvent[]),
      fetchPublicEvents({ when: "past", per_page: String(MAX_PAST) }).catch(() => [] as PublicEvent[]),
    ])
      .then(([next, before]) => {
        if (!live) return;
        setUpcoming(next);
        setPast(before.slice(0, MAX_PAST));
      })
      .finally(() => live && setLoading(false));

    return () => { live = false; };
  }, []);

  /** Only categories that have something in them, largest first. */
  const categories = useMemo(() => {
    const counts = new Map<string, number>();
    for (const e of upcoming) {
      if (e.eventType) counts.set(e.eventType, (counts.get(e.eventType) ?? 0) + 1);
    }
    return [...counts.entries()].sort((a, b) => b[1] - a[1]);
  }, [upcoming]);

  const shown = useMemo(
    () => (category ? upcoming.filter((e) => e.eventType === category) : upcoming).slice(0, MAX_UPCOMING),
    [upcoming, category],
  );

  if (loading) {
    return (
      <section className="bg-[#07071a] py-20">
        <div className="container mx-auto px-6">
          <div className="grid grid-cols-2 gap-6 lg:grid-cols-4">
            {Array.from({ length: 4 }).map((_, i) => (
              <div key={i} className="h-72 animate-pulse rounded-2xl bg-white/5" />
            ))}
          </div>
        </div>
      </section>
    );
  }

  if (!upcoming.length && !past.length) return null;

  return (
    <section className="bg-[#07071a] py-20" aria-labelledby="events-heading">
      <div className="container mx-auto px-6">
        {upcoming.length > 0 ? (
          <>
            <div className="mb-8 flex flex-wrap items-end justify-between gap-4">
              <div>
                <span className="text-sm font-medium uppercase tracking-wider text-[#3ED2D1]">
                  {upcoming.length} on sale now
                </span>
                <h2 id="events-heading" className="mt-2 font-display text-3xl font-bold text-white md:text-4xl">
                  What's coming up
                </h2>
              </div>
              <Link to="/search-events" className="flex items-center gap-2 rounded-xl border border-white/15 px-4 py-2 text-sm font-medium text-white transition hover:bg-white/5">
                Browse all <ArrowRight className="h-4 w-4" />
              </Link>
            </div>

            {categories.length > 1 && (
              <div className="mb-8 flex flex-wrap gap-2">
                <button
                  onClick={() => setCategory("")}
                  aria-pressed={category === ""}
                  className={`rounded-full px-3.5 py-1.5 text-xs font-medium transition ${
                    category === "" ? "bg-white text-[#07071a]" : "border border-white/10 bg-white/5 text-white/70 hover:bg-white/10"
                  }`}
                >
                  All {upcoming.length}
                </button>
                {categories.map(([name, n]) => (
                  <button
                    key={name}
                    onClick={() => setCategory(name)}
                    aria-pressed={category === name}
                    className={`rounded-full px-3.5 py-1.5 text-xs font-medium transition ${
                      category === name ? "bg-white text-[#07071a]" : "border border-white/10 bg-white/5 text-white/70 hover:bg-white/10"
                    }`}
                  >
                    {name} {n}
                  </button>
                ))}
              </div>
            )}

            <div className="grid grid-cols-2 gap-4 sm:gap-6 lg:grid-cols-4">
              {shown.map((e, i) => (
                <EventCard key={e.id} event={e} priority={i < 4} />
              ))}
            </div>
          </>
        ) : (
          <div className="mb-8">
            <span className="text-sm font-medium uppercase tracking-wider text-white/40">Recently on Tikooh</span>
            <h2 id="events-heading" className="mt-2 font-display text-3xl font-bold text-white md:text-4xl">
              Nothing on sale right now
            </h2>
            <p className="mt-3 max-w-xl text-white/55">
              New events go up through the week. Here's what has just been through Tikooh — and if you're
              running the next one, <Link to="/onboarding" className="font-medium text-[#3ED2D1] hover:underline">list it in about five minutes</Link>.
            </p>
          </div>
        )}

        {/* Past events read as a track record, clearly marked so nobody tries
            to buy a ticket to something that has finished. */}
        {past.length > 0 && upcoming.length > 0 && (
          <div className="mt-16 border-t border-white/10 pt-10">
            <h3 className="mb-6 font-display text-xl font-bold text-white/80">Recently on Tikooh</h3>
            <div className="grid grid-cols-2 gap-4 sm:gap-6 lg:grid-cols-4">
              {past.map((e) => <EventCard key={e.id} event={e} />)}
            </div>
          </div>
        )}

        {past.length > 0 && upcoming.length === 0 && (
          <div className="grid grid-cols-2 gap-4 sm:gap-6 lg:grid-cols-4">
            {past.map((e, i) => <EventCard key={e.id} event={e} priority={i < 4} />)}
          </div>
        )}
      </div>
    </section>
  );
}
