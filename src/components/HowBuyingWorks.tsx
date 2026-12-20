import { Smartphone, MessageSquareText, ScanLine } from "lucide-react";

/**
 * What happens after you tap "Get tickets", said before you tap it.
 *
 * Every Kenyan competitor leaves this out, and the one that says anything —
 * Mookh, with a ten-minute hold notice — says it only once the buyer is
 * already on the ticket page. The doubt it answers is specific and local: an
 * M-Pesa prompt that times out, or a mistyped PIN, used to mean a lost basket.
 * It no longer does, so the page can promise it.
 */

const STEPS = [
  {
    icon: Smartphone,
    title: "Approve on your phone",
    body: "Enter your number and an M-Pesa prompt arrives in seconds. Nothing leaves your account until you type your PIN.",
  },
  {
    icon: MessageSquareText,
    title: "Your ticket arrives",
    body: "A QR ticket lands by SMS and email the moment payment clears. No app to install, no account to create.",
  },
  {
    icon: ScanLine,
    title: "Walk straight in",
    body: "Show the code at the gate. It scans in a second and works once, so nobody can copy it and go in ahead of you.",
  },
];

export default function HowBuyingWorks() {
  return (
    <section className="border-y border-white/10 bg-[#0a0a20] py-20" aria-labelledby="how-heading">
      <div className="container mx-auto px-6">
        <div className="mx-auto mb-12 max-w-2xl text-center">
          <h2 id="how-heading" className="font-display text-3xl font-bold text-white md:text-4xl">
            Buying takes about a minute
          </h2>
          <p className="mt-3 text-white/55">
            No booking fee at checkout. You pay exactly the price on the ticket.
          </p>
        </div>

        <ol className="grid gap-6 md:grid-cols-3">
          {STEPS.map((s, i) => (
            <li key={s.title} className="relative rounded-2xl border border-white/10 bg-white/[0.03] p-6">
              <span className="absolute right-5 top-5 font-display text-4xl font-bold text-white/[0.07]">{i + 1}</span>
              <div className="mb-4 flex h-11 w-11 items-center justify-center rounded-xl bg-[#3ED2D1]/15">
                <s.icon className="h-5 w-5 text-[#3ED2D1]" />
              </div>
              <h3 className="mb-2 font-display text-lg font-bold text-white">{s.title}</h3>
              <p className="text-sm leading-relaxed text-white/55">{s.body}</p>
            </li>
          ))}
        </ol>

        {/* The specific fear, named and answered. */}
        <p className="mx-auto mt-8 max-w-2xl rounded-2xl border border-[#F8D21F]/20 bg-[#F8D21F]/[0.06] px-5 py-4 text-center text-sm text-white/70">
          <strong className="font-semibold text-white">Prompt timed out? Wrong PIN?</strong>{" "}
          Your seats stay held for 20 minutes and you can try again without starting over.
        </p>
      </div>
    </section>
  );
}
