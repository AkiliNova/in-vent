import { Link } from "react-router-dom";
import { ArrowRight, Wallet, ScanLine, Megaphone, BarChart3 } from "lucide-react";

/**
 * The pitch to organisers, kept to one band.
 *
 * It used to run to three full sections plus a pricing table, a fee calculator
 * and an FAQ, on a page whose visitors are overwhelmingly people trying to buy
 * a ticket tonight. Rates are deliberately not quoted here: they belong on the
 * pricing page, where they can be kept correct in one place.
 */

const POINTS = [
  { icon: Wallet, title: "Paid to M-Pesa", body: "Withdraw to your phone within 24 hours. Every shilling itemised: sale, fee, withdrawal." },
  { icon: ScanLine, title: "Run the door", body: "Scan QR tickets with any phone, sell at the gate, and watch the check-in count live." },
  { icon: Megaphone, title: "Fill the next one", body: "Email and SMS everyone who came before, including guest lists from before Tikooh." },
  { icon: BarChart3, title: "See it as it happens", body: "Sales by day and by ticket type, and who has walked in, while the doors are open." },
];

export default function OrganiserBand() {
  return (
    <section className="bg-[#07071a] py-20" aria-labelledby="organiser-heading">
      <div className="container mx-auto px-6">
        <div className="overflow-hidden rounded-[28px] border border-white/10 bg-gradient-to-br from-white/[0.06] to-transparent">
          <div className="grid gap-10 p-8 md:p-12 lg:grid-cols-[1fr_1.1fr] lg:items-center">
            <div>
              <span className="text-sm font-medium uppercase tracking-wider text-[#F32B81]">For organisers</span>
              <h2 id="organiser-heading" className="mt-3 font-display text-3xl font-bold leading-tight text-white md:text-4xl">
                Put your event on sale tonight
              </h2>
              <p className="mt-4 max-w-md leading-relaxed text-white/60">
                Add a cover, your ticket types and prices, and share the link. Free events cost nothing
                to run, and there are no monthly fees or setup costs.
              </p>

              <div className="mt-7 flex flex-wrap items-center gap-3">
                <Link
                  to="/onboarding"
                  className="inline-flex items-center gap-2 rounded-xl bg-[#F32B81] px-6 py-3 text-sm font-semibold text-white shadow-lg shadow-[#F32B81]/25 transition hover:bg-[#E02575]"
                >
                  Create your event <ArrowRight className="h-4 w-4" />
                </Link>
                <Link
                  to="/help"
                  className="rounded-xl border border-white/15 px-6 py-3 text-sm font-medium text-white transition hover:bg-white/5"
                >
                  How it works
                </Link>
              </div>
            </div>

            <ul className="grid gap-4 sm:grid-cols-2">
              {POINTS.map((p) => (
                <li key={p.title} className="rounded-2xl border border-white/10 bg-[#07071a]/60 p-5">
                  <div className="mb-3 flex h-10 w-10 items-center justify-center rounded-lg bg-[#F32B81]/15">
                    <p.icon className="h-4 w-4 text-[#F32B81]" />
                  </div>
                  <h3 className="mb-1.5 font-display text-base font-bold text-white">{p.title}</h3>
                  <p className="text-xs leading-relaxed text-white/50">{p.body}</p>
                </li>
              ))}
            </ul>
          </div>
        </div>
      </div>
    </section>
  );
}
