<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\TicketTier;
use App\Support\PaymentFailure;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

/**
 * "You were so close" — the email a buyer gets when their payment failed and
 * they did not come back.
 *
 * These buyers are the warmest the platform has: they chose their tickets,
 * typed their details and reached for their PIN. The one thing Tikooh can say
 * that most ticketing sites cannot is *why* it failed, because the provider's
 * reason is recorded — so this does not just nag, it tells them what to fix.
 */
class CheckoutRecovery extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order) {}

    public function envelope(): Envelope
    {
        $first = $this->firstName();

        return new Envelope(
            subject: $first === 'there'
                ? 'You were so close — '.$this->order->event->title
                : "{$first}, you were so close — ".$this->order->event->title,
        );
    }

    public function content(): Content
    {
        $event = $this->order->event;
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        // Told honestly: once the hold lapses the seats really are back on
        // sale, and saying otherwise would be a promise Tikooh cannot keep.
        $heldUntil = $this->order->expires_at && $this->order->expires_at->isFuture()
            ? $this->order->expires_at->copy()->timezone($event->timezone ?: config('app.timezone'))
            : null;

        $failure = $this->order->last_failure_reason
            ? PaymentFailure::explain($this->order->last_failure_reason)
            : null;

        return new Content(
            view: 'mail.checkout-recovery',
            with: [
                'order' => $this->order,
                'event' => $event,
                'firstName' => $this->firstName(),
                'items' => $this->order->items,
                'heldUntil' => $heldUntil,
                'failure' => $failure ? $failure['reason'] : null,
                'advice' => $failure ? PaymentFailure::advice($failure['action']) : null,
                'starts' => $event->start_date->copy()->timezone($event->timezone ?: config('app.timezone')),
                'where' => $event->venue?->name ?? $event->location_name ?? 'Venue to be announced',
                'payUrl' => $frontend.'/pay/'.urlencode($this->order->reference),
                'eventUrl' => $frontend.'/e/'.$event->uuid,
                'alsoAvailable' => $this->alsoAvailable(),
                'unsubscribeUrl' => self::unsubscribeUrl($this->order),
            ],
        );
    }

    /**
     * Other tiers still on sale, dearest first.
     *
     * Someone who hesitated at the cheap tier is not an obvious upsell, but
     * someone whose cheap tier is nearly gone has a reason to move up — and if
     * their own tier sold out while they were away, this is the only thing
     * stopping the email being a dead end.
     */
    protected function alsoAvailable(): array
    {
        $chosen = $this->order->items->pluck('ticket_tier_id')->all();

        return TicketTier::withoutGlobalScope('tenant')
            ->where('event_id', $this->order->event_id)
            ->whereNotIn('id', $chosen)
            ->where('is_active', true)
            ->where('price', '>', 0)
            ->get()
            ->filter(fn (TicketTier $tier) => $tier->isOnSale() && $tier->remaining() > 0)
            ->sortByDesc('price')
            ->take(3)
            ->values()
            ->all();
    }

    protected function firstName(): string
    {
        return trim(explode(' ', (string) $this->order->buyer_name)[0]) ?: 'there';
    }

    /**
     * Signed per order and relative, like the campaign footer: the address is
     * never in the link, so it cannot be edited to unsubscribe someone else.
     */
    public static function unsubscribeUrl(Order $order): string
    {
        return rtrim((string) config('app.url'), '/')
            .URL::signedRoute('offers.unsubscribe', ['order' => $order->id], absolute: false);
    }
}
