import { Link } from "react-router-dom";
import { MapPin } from "lucide-react";
import EventImg from "@/components/EventImg";
import type { PublicEvent } from "@/lib/api";

/**
 * One event, as a buyer needs to judge it: when, where, from how much, and
 * whether it is about to go. The research on this industry is blunt about the
 * common failure — the things a person decides on are kept back until they
 * have already invested effort — so the card carries the venue and the price
 * rather than only a title and a pretty picture.
 */

/**
 * "Tonight" beats a date a reader has to convert — but only while it is still
 * something you can go to. An event that has already finished gets its date,
 * because "Tonight" above a card marked Ended reads as a mistake.
 */
export function whenLabel(startDate: string, isPast = false): { text: string; urgent: boolean } {
  const date = new Date(startDate);
  const now = new Date();
  const midnight = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
  const days = Math.round((midnight(date) - midnight(now)) / 86_400_000);

  const onTheDay = days === 0;

  if (isPast) {
    return {
      text: onTheDay
        ? `Today, ${date.toLocaleTimeString("en-KE", { hour: "numeric", minute: "2-digit" })}`
        : date.toLocaleDateString("en-KE", { day: "numeric", month: "short", year: "numeric" }),
      urgent: false,
    };
  }

  if (days < -1) {
    return { text: date.toLocaleDateString("en-KE", { day: "numeric", month: "short", year: "numeric" }), urgent: false };
  }
  if (days === -1) return { text: "Yesterday", urgent: false };
  if (onTheDay) return { text: date.getHours() >= 17 ? "Tonight" : "Today", urgent: true };
  if (days === 1) return { text: "Tomorrow", urgent: true };
  if (days <= 6) return { text: date.toLocaleDateString("en-KE", { weekday: "long" }), urgent: false };
  return { text: date.toLocaleDateString("en-KE", { day: "numeric", month: "short" }), urgent: false };
}

/** Said only when it is true and worth knowing. */
function scarcity(e: PublicEvent): string | null {
  if (e.isPast) return null;
  if (e.isSoldOut) return "Sold out";
  if (e.remaining === null || e.capacity === null) return null;
  if (e.remaining <= 20) return `${e.remaining} left`;
  if (e.remaining / e.capacity <= 0.15) return "Almost gone";
  return null;
}

export default function EventCard({ event, priority = false }: { event: PublicEvent; priority?: boolean }) {
  const when = whenLabel(event.startDate, event.isPast);
  const left = scarcity(event);
  const price = event.isFree ? "Free" : event.price > 0 ? `from KES ${event.price.toLocaleString("en-KE")}` : "";

  return (
    <Link
      to={event.link}
      className="group flex flex-col overflow-hidden rounded-2xl border border-white/10 bg-white/[0.03] transition-colors hover:border-white/25 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#3ED2D1]"
    >
      <div className="relative aspect-[4/3] overflow-hidden">
        <EventImg
          src={event.image}
          alt=""
          title={event.title}
          loading={priority ? "eager" : "lazy"}
          className={`h-full w-full object-cover transition-transform duration-500 group-hover:scale-105 ${event.isPast ? "opacity-60 saturate-50" : ""}`}
          placeholderClassName="h-full w-full"
        />
        <div className="absolute inset-x-0 bottom-0 h-20 bg-gradient-to-t from-black/70 to-transparent" />

        <div className="absolute inset-x-3 top-3 flex items-start justify-between gap-2">
          <span
            className={`rounded-full px-2.5 py-1 text-[11px] font-semibold backdrop-blur ${
              event.isPast
                ? "bg-black/50 text-white/70"
                : when.urgent
                  ? "bg-[#F32B81] text-white"
                  : "bg-black/55 text-white"
            }`}
          >
            {when.text}
          </span>
          {left && (
            <span
              className={`rounded-full px-2.5 py-1 text-[11px] font-semibold backdrop-blur ${
                event.isSoldOut ? "bg-black/60 text-white/70" : "bg-[#F8D21F] text-[#07071a]"
              }`}
            >
              {left}
            </span>
          )}
        </div>
      </div>

      <div className="flex flex-1 flex-col gap-1.5 p-4">
        <h3 className="line-clamp-2 font-display text-base font-bold leading-snug text-white">{event.title}</h3>

        {/* Where it is: the question a title never answers. */}
        {(event.venue || event.city) && (
          <p className="flex items-start gap-1.5 text-xs text-white/55">
            <MapPin className="mt-px h-3.5 w-3.5 shrink-0" />
            <span className="line-clamp-1">{event.venue || event.city}</span>
          </p>
        )}

        <div className="mt-auto flex items-baseline justify-between pt-2">
          <span className={`text-sm font-semibold ${event.isFree ? "text-[#3ED2D1]" : "text-white"}`}>{price}</span>
          {event.isPast ? (
            <span className="text-[11px] text-white/40">Ended</span>
          ) : (
            <span className="text-[11px] font-medium text-[#3ED2D1] opacity-0 transition-opacity group-hover:opacity-100">
              Get tickets →
            </span>
          )}
        </div>
      </div>
    </Link>
  );
}
