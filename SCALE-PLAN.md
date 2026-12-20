# Tikooh — scale plan to KES 1M platform revenue

**Written:** 20 Dec 2026, from live production data.

**Status:** §2 (checkout retry) and §4.1 (conversion view) are **built and tested,
not deployed.** Everything else is still a recommendation. See
[Built so far](#built-so-far) for exactly what changed.

---

## 1. What the numbers actually say

Pulled from production today, not estimated:

| | |
|---|---|
| Lifetime GMV (paid orders) | **KES 189,050** across 286 orders |
| Lifetime platform fees (10%) | **KES 18,855** |
| Average order | **KES 663** |
| Organisers on the platform | 16 |
| Organisers who have ever sold a ticket | **3** |
| Events | 22 |

Two facts dominate everything below.

**One event is the business.** PARK & CHILL 7th Edition (5 Dec 2026) did
**KES 183,000 — 97% of all revenue Tikooh has ever processed.** The platform has
not proven it can pull in good revenue repeatably. It has proven that *one
organiser running one good event* pulls in good revenue, and that the rails
carry the money correctly when they do. That is real and worth building on, but
the risk profile is a single customer, not a platform.

**Checkout loses about a quarter of paying intent.** On that same event:

```
paid    172 orders   KES 183,000
failed   64 orders   KES  73,000     ← 27% of attempts, 29% of value
```

Those 64 failures were spread evenly across every trading hour (8am–7pm), not
clustered in a spike — so this is not an outage. It is the ordinary M-Pesa STK
failure rate landing on a checkout that cannot recover from it. **KES 73,000 of
demand walked away from a single event.**

### What that means for the target

Taking "a million" as **KES 1M in platform revenue**, at the current 10% fee
that is **KES 10M GMV** — roughly 53x lifetime to date.

| Reading of "a million" | GMV needed | Multiple | Verdict |
|---|---|---|---|
| KES 1M GMV | 1M | 5x | One good event a quarter. Near-automatic. |
| **KES 1M platform fees** | **10M** | **53x** | **The real target. Reachable.** |
| USD 1M GMV | ~129M | 680x | Not a 2027 target. |

KES 10M GMV at a KES 663 average order is **~15,000 paid orders across 2027 —
about 1,250 a month.** Decomposed on the supply side: **~30 organisers actively
selling, each running ~4 events a year at ~KES 85,000 average.** So the headline
number is 53x, but the operational ask is **10x on selling organisers (3 → 30)**
and holding event economics roughly where they already are.

**Load implication: the infrastructure is not the constraint.** PARK & CHILL's
peak was ~20 orders/hour. A ten-times-bigger event is ~3 orders a minute. The
current box (4 cores, 5 GB, MySQL-backed queue and cache) absorbs 50x that
without being touched. Do not spend 2027 on infrastructure.

The constraints are, in order: **checkout conversion, money safety, organiser
supply.** Admin visibility is what lets you see all three.

---

## 2. Priority 1 — Stop losing buyers at the PIN prompt

*Highest return in the system. Days of work, not weeks.*

### The defect

A failed STK push is terminal. `CheckoutController::pendingOrder()` rejects any
order that is not `pending`:

```php
abort_if($order->status !== 'pending', 422, 'This order is no longer awaiting payment.');
```

So when a buyer mistypes a PIN, ignores the prompt, or Safaricom times out, their
order dies. The payment-response page offers "Try again" — which is a link back
to the **event page**. They must re-pick tickets, re-enter name, email and phone,
and create a brand new order. Most people do not.

### The fix

1. **Retry in place.** Allow a new payment attempt on a `failed` order while its
   held seats are still valid: keep the order `pending` on a *failed attempt*
   rather than moving it to `failed`, cap attempts (3–4), and track them as
   `payments` rows. The order only becomes terminal when its reservation expires.
2. **Retry on the response page**, not a link away — "Didn't get the prompt?
   Send it again" with the phone number pre-filled and editable, since a wrong
   number is a common cause.
3. **Say what went wrong.** The provider's reason is now captured (`failure_reason`,
   shipped today). Surface it in plain words: *"You cancelled the request"*,
   *"No response — we'll send it again"*, *"Not enough M-Pesa balance"*. Each one
   has a different right next step for the buyer.
4. **Recover the abandoned.** A buyer who leaves a reserved order has given you
   their phone number. One SMS 10 minutes later with a pay link is the cheapest
   revenue on the platform. The SMS stack, suppression list and templates all
   already exist.

### Worth

Recovering a third of lost attempts on PARK & CHILL alone is **+KES 24,000 on a
KES 183,000 event — a 13% revenue uplift with no new customers, no new
organisers and no new events.** That multiplier applies to every event in 2027.
At KES 10M GMV it is worth roughly **KES 1.3M of GMV, or KES 130,000 of fee
revenue, for one week of work.**

---

## 3. Priority 2 — Money safety

*Not growth. The things that end the company if they go wrong.*

### 3.1 There is no database backup. Fix this first.

The server runs backup jobs for other apps on the same box
(`/root/agitech-db-backup.sh` on two schedules). **There is no equivalent for
Tikooh.** Every order, ticket, wallet balance and payout record — the complete
record of money owed to organisers — exists in exactly one place, on a 52%-full
disk shared with ~25 other applications.

A ledger you cannot restore is not a ledger. Nightly `mysqldump`, retained 14
days, copied **off this machine**, with a restore actually rehearsed once. This
is an hour of work and it is the most important hour in this document.

### 3.2 Pending orders leak inventory

`OrderService::expire()` releases reserved seats, but **nothing calls it on a
schedule** — there is not a single `expired` order in production, and
`orders.expires_at` is written but never acted on. Today failures are caught
because Kopo Kopo and Daraja do send callbacks. The order that never gets a
callback sits `pending` forever, holding `ticket_tiers.reserved` against a
capacity that is now permanently short.

Invisible at 286 orders. At 15,000 orders with events that actually sell out,
this quietly blocks sales you will never know you lost. Add a scheduled sweep
expiring pending orders past `expires_at`.

### 3.3 Nothing proves the ledger balances

Four systems hold money state — `orders`, `payments`, `wallet_entries`,
`payouts` — and nothing checks them against each other or against the provider.
`orders.fee_amount` is always 0 while the real fee lives as a negative
`wallet_entries` row; that divergence was found by accident yesterday, and it is
the kind of thing that should be caught by a check, not by someone noticing a
zero on a screen.

Build a daily reconciliation that asserts, and alerts to the existing Telegram
channel when it fails:

- every paid order has a `payments` row with a provider receipt
- `sum(wallet_entries)` equals paid GMV minus fees minus paid-out payouts
- every provider receipt seen in a callback maps to exactly one order
- no `mpesa_c2b_transactions` row is unmatched for more than an hour
  *(the endpoint for this exists; nothing watches it)*

### 3.4 There is no refund path

`OrderService::markFailed()` accepts a `refunded` status, but **nothing in the
app can initiate a refund.** The only reversals handled are ones the provider
tells you about. When an organiser cancels an event — and at 30 organisers, one
will — there is no way to return money to 200 buyers, no way to claw back the
platform fee, and no way to reverse the wallet credit. That becomes a manual
M-Pesa session and a spreadsheet, under time pressure, on live money.

Build it before you need it: admin-initiated refund, full or partial, that
reverses the wallet entries, reverses the fee, records the attempt, and tells
the buyer. Gate it behind the audit log in §4.3.

---

## 4. Priority 3 — The 360 admin view

The admin already has more than I expected: platform overview with GMV, fees,
orders and daily series; organiser list and detail with orders, payouts,
campaigns, messages and activity; the new platform-wide payments ledger; the
payout queue; message logs; settings; team management. The gaps below are what
stands between that and 360.

Ordered by what you would actually miss.

### 4.1 Conversion and funnel — *the gap that cost KES 73,000*

Nothing anywhere shows attempts versus completions. The admin sees paid GMV and
is blind to the demand that failed. Needed:

- attempts → reserved → prompted → paid, per event and platform-wide
- failure reasons grouped and counted, now that they are captured
- conversion per event, with the worst performers surfaced, not buried
- **an alert when a live event's failure rate crosses a threshold** — PARK & CHILL
  should have pinged Telegram by noon on 5 December, not been found on 20 December

### 4.2 Events

There is no platform-wide event view at all. The admin cannot list every event,
see sell-through against capacity, spot an event that published with broken
ticket tiers or no payment method configured, or step in before the organiser
notices. For a platform whose revenue is event-shaped, this is the biggest
structural hole in the admin surface.

### 4.3 Audit trail

`ActivityLog` is written from eleven places but has no platform-wide screen —
only a per-organiser section. And the admin's own powerful actions are not all
logged: approving payouts, changing an organiser's fee rate, resetting a team
member's password, reading a payment's raw provider payload. Before you add
refunds and impersonation, **every privileged admin action needs to be logged
with actor, target, before and after.** You cannot run a payments business where
the people with the most power leave the least trace.

### 4.4 Unit economics per organiser

SMS costs real money through Advanta and Africa's Talking. Campaign sends, ticket
emails and badge generation all have a cost. Nothing attributes any of it to an
organiser, so **you cannot tell which organisers are profitable.** At 30
organisers on a 10% fee, some will send more SMS than they generate in fees.
Needed: cost per organiser against fees earned, and a per-organiser margin.

### 4.5 Buyers as customers

Orders are tracked; buyers are not. The same phone number buying across three
events is three unrelated rows. That hides the single most important number for
a ticketing marketplace — **repeat purchase rate** — and forecloses the cheapest
growth channel you have: marketing a new event to people who already bought one.
At 15,000 orders a year this is a real asset being thrown away.

### 4.6 Operational health in the UI

`tikooh:health` watches queue depth, failed jobs and disk, and reports to
Telegram. The admin UI shows none of it. One system-health panel — queue depth,
failed jobs, last successful callback per provider, reconciliation status — means
support does not need a Telegram scroll to answer "is it us?"

### 4.7 Support view-as-organiser

`TenantContext::actingAs()` already exists. Expose it as an audited, read-only
"view as organiser" so support can see exactly what an organiser is complaining
about. Read-only, logged, and visibly banded in the UI so nobody forgets they are
in it.

---

## 5. Priority 4 — Organiser supply

The target decomposes to **3 selling organisers → 30**. That is 10x on supply,
and it is a product problem before it is a sales problem.

- **13 of 16 organisers have never sold a ticket.** Nobody knows why, because
  nothing measures where they stopped. Instrument the organiser funnel —
  signed up → event created → tiers priced → payment configured → published →
  first sale — and you will find the drop-off. That is the cheapest 10x
  available, because these organisers already chose Tikooh.
- **Self-serve payment setup.** Kopo Kopo onboarding currently needs an admin to
  flip a setting and a credential row to be created by hand. At 30 organisers
  that is a bottleneck with your name on it.
- **Make the first event impossible to get wrong.** Templates, sane defaults, and
  a pre-publish check that refuses to publish an event with no payment method or
  an unpriced tier.

---

## 6. What not to do

Say no to these in 2027, so the year goes into the four priorities above.

| Tempting | Why not |
|---|---|
| Redis for queue/cache/sessions | MySQL-backed handles 50x current peak. Redis is installed but inactive and unauthenticated — leave it that way until queue depth or lock contention actually shows up. |
| Horizon, multiple workers, autoscaling | One worker is idle. Revisit when jobs wait more than a minute. |
| Microservices, k8s, a rewrite | 70 models and 225 endpoints on one tidy Laravel app is a strength at this size, not debt. |
| Read replicas, sharding | At 22 events and tens of MB of data this is fantasy work. |
| A second payment provider | Three gateways (M-Pesa, Kopo Kopo, Pesapal) already exist and only one is carrying load. Fix conversion on the one that works. |
| A mobile app | The PWA is built. Nothing in the data says installs are the constraint. |

**Trigger to revisit:** sustained queue wait over 60s, p95 API latency over 800ms,
database over 20 GB, or a single event above 500 orders/hour. None are close.
The one piece of infrastructure work that *is* justified early is leaving this
shared 5 GB box for a dedicated one — not for capacity, but because 25 unrelated
applications are one noisy neighbour away from your checkout.

---

## 7. Sequence

**Weeks 1–2 — stop the bleeding**
1. Database backup, off-machine, restore rehearsed *(hours — do it first)*
2. Checkout retry in place + plain-language failure reasons
3. Pending-order expiry sweep
4. Failure-rate alert on live events

**Weeks 3–6 — see everything**
5. Conversion and funnel view, platform-wide and per event
6. Platform-wide events view
7. Admin audit log, covering admin actions
8. Daily reconciliation with Telegram alerting

**Weeks 7–12 — make it safe to grow**
9. Refunds, admin-initiated, audited
10. Abandoned-checkout SMS recovery
11. Buyer identity and repeat-purchase metric
12. Per-organiser cost and margin
13. View-as-organiser, audited

**Q2 2027 onward — supply**
14. Organiser activation funnel and its instrumentation
15. Self-serve payment setup
16. Pre-publish checks and event templates
17. Dedicated server

**Checkpoint, end Q1 2027:** if checkout conversion is not above 90% and selling
organisers are not above 8, the 2027 target is not reachable on the current
trajectory and the plan should change rather than continue.

---

## 8. Two open questions

**Whose till is 824686?** It is configured both as the platform till in
`platform_settings` and on tenant 18's `integration_credentials` row. Because
that row has a till but no client keys, `collectsDirectly()` returns false, so
Tikooh credits the organiser's wallet and takes a 10% fee. If 824686 is actually
the *organiser's* own till, the platform is charging a fee on money it never
received and owes a wallet balance against cash it does not hold. This needs an
answer before any more organisers are put on Kopo Kopo.

**Is the fee staying at 10%?** Every projection here assumes it. At KES 10M GMV,
each point of fee is KES 100,000 of revenue, so the pricing decision is worth as
much as several of the engineering items.

---

## Built so far

Written 20 Dec 2026. **Tested, not deployed** — 161 backend tests pass, the SPA
builds clean, and nothing has been pushed to the server or to GitHub.

### Checkout survives a failed payment (§2)

A failed M-Pesa prompt is no longer the end of the order.

- `orders` gained `payment_attempts`, `last_failure_reason`, `last_failed_at`,
  `recovery_sent_at` and `replaces_order_id`.
- **Attempts are counted when a prompt is sent**, not when one fails — the
  commonest failure of all produces no callback at all, so counting failures
  would have let an abandoned order hold its seats forever.
- `OrderService::recordAttemptFailure()` replaces `markFailed()` on every
  ordinary failure path (Kopo Kopo, Daraja, Pesapal). It records the attempt
  and the provider's reason, clears `provider_reference` so the dead attempt
  stops being polled, and **leaves the order pending with its seats held.** The
  order only goes terminal when the hold runs out or the attempts are used up;
  `markFailed()` now serves only genuinely final outcomes, such as a reversal.
- `CheckoutController::pendingOrder()` became `payableOrder()`, which admits a
  pending, unexpired order with attempts left and otherwise returns a 422 saying
  which of those it failed.
- The phone on a retry is optional: omitted, the order's own number is used;
  supplied, it replaces it, because a mistyped number is a common cause and the
  ticket SMS must go to the number that actually paid.
- `App\Support\PaymentFailure` translates provider wording into one of five
  buyer-facing outcomes with advice for each, so "DS timeout user cannot be
  reached" and "No response from user." become the same sentence.
- `POST public/orders/{ref}/rebuild` restarts the same basket under a new
  reference once a hold has lapsed, re-reserving stock exactly as any other
  buyer would and refusing if a tier has since sold out. The new order points
  back at the old one through `replaces_order_id`.
- Front end: a shared `RetryNotice` on the event page, the Pesapal return page
  and the new `/pay/{reference}` page — reason, advice, a live countdown on the
  hold, tries remaining, and one button that sends the prompt again.

### The inventory leak is closed (§3.2)

`tikooh:expire-orders` runs every minute and releases seats held by orders past
`expires_at`. The column was written from day one and nothing had ever acted on
it; production has never had a single `expired` order.

### Buyers who walk away get one text (§2)

`tikooh:recover-checkouts` runs every five minutes and texts a buyer once, about
twelve minutes after a failed attempt, with a link straight back to their order.
It claims each row before sending so a second run cannot double-text, respects
the suppression list, and skips events that have already started. The wording is
an admin-editable template.

### Conversion is visible, and it shouts (§4.1)

- `GET admin/payments/conversion` returns the funnel (started → prompted → paid
  → lost), the conversion rate, **the value of the demand that walked away**,
  failures grouped by translated cause, and the ten events losing the most
  money. Free and cash orders are excluded so they cannot flatter the number.
- A "Where checkouts are lost" panel on the admin Payments screen, with 7/30/90
  day ranges.
- `tikooh:conversion-watch` runs hourly and sends Telegram the event, the
  organiser, the percentage, the money not collected and the top three causes
  whenever an event loses more than 25% of at least 12 settled orders in a day.
  **PARK & CHILL would have triggered this before lunch on 5 December.**

### Two bugs found while building it

- The retry on the event page would have sent the *masked* phone hint
  (`•••678`) to M-Pesa as a real number.
- Rebuilding during the one-minute window before the sweep ran would have held
  the same seats twice, because the lapsed order was still pending. `rebuild()`
  now releases the old hold first. There is a regression test, and it was
  confirmed to fail (4 seats held instead of 2) with the fix backed out.

### Not done from this plan

The database backup (§3.1) is still the most important hour of work here and is
untouched, as are reconciliation (§3.3), refunds (§3.4), the events view (§4.2),
the audit log (§4.3), per-organiser margin (§4.4), buyer identity (§4.5), health
in the UI (§4.6), view-as-organiser (§4.7) and all of §5.

---

## Built so far, part two

Still **tested, not deployed** — 177 backend tests pass, SPA builds clean.

Prompted by a Mookh "You Were So Close!" recovery email the founder received,
which does by email what Tikooh was only doing by SMS.

### The recovery email

`App\Mail\CheckoutRecovery` + `mail/checkout-recovery.blade.php`, sent by the
same sweep as the SMS, once per order, claimed before sending.

What it borrows from Mookh: the "you were so close" framing, the basket restated
line by line, a stated hold deadline, one personalised link, other tiers as a
way through, and a gifting line.

What it does better:

- **It says why the payment failed.** Mookh cannot — it doesn't keep the reason.
  Tikooh now does, so the email reads "There was not enough money in your M-Pesa
  … Top up your M-Pesa, then send the prompt again."
- **It does not lie about the hold.** Mookh's email claims a spot held until
  "Mon 21 Dec, 0:00 pm" — a time that does not exist. Tikooh states a real hold
  only while one is genuinely live, and otherwise says the basket is saved and
  tickets are back on general sale. A hold we cannot honour is worse than none.
- **Its footer is consistent.** Mookh's says both "you started a ticket
  purchase" and "you bought a ticket to" in the same email.
- Its own unsubscribe, signed per order, separate from ticket emails, with the
  GET-shows-a-button pattern so mail scanners can't unsubscribe anyone.

**Deliberately not copied: the discount.** Mookh drops the price from KES 4,500
to KES 3,500 to win the buyer back. That trains buyers to abandon checkout, and
it takes the cut out of the organiser's margin, not Mookh's. Tikooh's failures
are overwhelmingly timeouts and mistyped PINs, not price objections — fix the
prompt, don't discount the ticket. Worth revisiting only with evidence.

### Organiser recap and survey

Two jobs in one email, sent the morning after an event ends, once per event.

- **The recap** (`App\Support\EventRecap`): what they keep, headlined — gross,
  the platform fee, and the net — plus tickets, orders, average order, turnout,
  capacity sold, best tier and checkout success. Where checkout lost real money
  it names the figure and says what has since changed.
- **The survey**: "How did Tikooh do?", 1–5, each a one-tap signed link. The
  landing page asks for an optional comment, with the prompt wording changed by
  the score. **A 1 or 2 pings the ops chat the same day** — at 30 organisers,
  churn warnings need a human, not a dashboard.
- An organiser who sold nothing gets a different email: no row of zeros, just an
  honest "this one didn't sell, we'd like to know what got in the way."
- Imported legacy events are excluded, or the first run would send a year of
  back-dated emails.
- Admin screen at `/admin/feedback` (Platform → Organiser feedback): average
  score, happy / lukewarm / unhappy counts, every comment, and each event's
  numbers *as they stood when asked*.

The point: thirteen of sixteen organisers have never sold a ticket and nobody
has ever asked one of them why.

---

## Built so far, part three — resending SMS that failed

**The case this exists for.** The SMS account runs dry part-way through an
evening. Every text after that point is dropped, ticket confirmations included,
and topping up does nothing for the ones already gone. Until now there was no
way to send them again: the failures sat in the message log as a record of
something nobody could act on.

**The distinction that drives it** is not "did it fail" but *do we know it was
never delivered*. `App\Support\SmsFailure` sorts each provider error into:

| Class | Example wording | Resend on a timer? | Admin may resend? |
|---|---|---|---|
| `no_credit` | "Low bulk credits", "InsufficientBalance" | yes | yes |
| `rejected` | "Internal Error. Try again", "RiskHold" | yes | yes |
| `unknown` | "Delivery failed", timeout, nothing recorded | **no** | yes, with a warning |
| `permanent` | opted out, invalid number, bad API key | no | **no** |

`unknown` is the careful case: the HTTP call threw, so the message may well have
arrived, and resending texts somebody twice. That decision belongs to a person
with their eyes open, never to a cron job.

Advanta writes sentences, Africa's Talking writes camelCase codes, so each phrase
is matched against both the error text and a letters-only copy of it.

**What was built**

- `App\Services\Sms\ResendFailed` — one place for the rules. Claims each row
  with a conditional `resent_at` update *before* sending, so two admins pressing
  the button at once cannot double-text anyone; links the new log row back with
  `retry_of_id`, and skips any row that already carries one, so a failure gets
  one extra go and never loops. Capped at 500 a run.
- `GET admin/messages/failed-sms` — the preview the button is built on: what is
  waiting, grouped by cause, so the admin knows what pressing it will do.
- `POST admin/messages/resend-failed-sms` — super_admin, throttled 6/min,
  recorded in `activity_logs` as `sms.resend_failed`. Defaults to today in
  Nairobi time and to the safe classes only; `include_unknown` and `days` (0–7)
  are opt-in.
- `tikooh:retry-failed-sms`, hourly, `autoOnly: true` — so a top-up clears the
  backlog without anyone pressing anything, and tells ops on Telegram when it
  does.
- Migration `2026_12_20_120000_add_resend_to_message_logs`: `resent_at`,
  `retry_of_id`, and an index on `(channel, status, created_at)`.
- The panel on `/admin/messages`, which stays hidden when there is nothing to
  resend.

24 tests in `SmsResendTest`; 201 in the suite.

**Still not done:** the database backup (§3.1). It remains the highest-value
hour of work in this document.
