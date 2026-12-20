<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Order extends Model
{
    use BelongsToTenant, HasFactory, HasUuid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'fee_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'metadata' => 'array',
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_failed_at' => 'datetime',
            'recovery_sent_at' => 'datetime',
            'payment_attempts' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            if (empty($order->reference)) {
                $order->reference = 'TKH-'.now()->format('ymd').'-'.strtoupper(Str::random(8));
            }

            if (empty($order->pay_code)) {
                $order->pay_code = static::newPayCode();
            }
        });
    }

    /**
     * Seven characters a buyer can read off a screen and type into the M-Pesa
     * menu as the paybill account number — no 0/O or 1/I to confuse.
     */
    public static function newPayCode(): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

        do {
            $code = 'T';
            for ($i = 0; $i < 6; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (static::withoutGlobalScope('tenant')->where('pay_code', $code)->exists());

        return $code;
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    /** The reserved seats are no longer held. */
    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Prompts this buyer may still send before the order is given up on. */
    public function attemptsLeft(): int
    {
        return max(0, (int) config('tikooh.max_payment_attempts') - (int) $this->payment_attempts);
    }

    /**
     * Whether another payment can be started on this order.
     *
     * A failed M-Pesa prompt is not the end of the sale: the seats are still
     * held and the buyer's details are still here, so until the hold runs out
     * or they have used up their attempts, they can simply try again.
     */
    public function isPayable(): bool
    {
        return $this->status === 'pending'
            && ! $this->hasExpired()
            && $this->attemptsLeft() > 0;
    }

    /** Why this order cannot be paid, for the buyer. */
    public function unpayableReason(): ?string
    {
        return match (true) {
            $this->isPayable() => null,
            $this->isPaid() => 'This order is already paid.',
            $this->status !== 'pending' => 'This order is no longer awaiting payment.',
            $this->hasExpired() => 'The hold on these tickets ran out.',
            default => 'You have used up the payment attempts for this order.',
        };
    }

    /** The order this one was rebuilt from, once a hold had expired. */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'replaces_order_id');
    }

    public function totalQuantity(): int
    {
        return (int) $this->items()->sum('quantity');
    }
}
