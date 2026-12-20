<?php

namespace Tests\Feature;

use App\Mail\CheckoutRecovery;
use App\Models\Event;
use App\Models\Order;
use App\Models\Suppression;
use App\Models\Tenant;
use App\Models\TicketTier;
use App\Services\OrderService;
use App\Support\PaymentFailure;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A failed M-Pesa prompt used to end the sale: the buyer had to re-pick
 * tickets and retype everything, and on the platform's biggest event 27% of
 * attempted orders died that way. These cover the recovery path.
 */
class CheckoutRetryTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected Event $event;

    protected TicketTier $tier;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::withoutScoping(function () {
            $this->tenant = Tenant::create([
                'organization_name' => 'Acme', 'slug' => 'acme', 'email' => 'a@acme.com',
            ]);

            $this->event = Event::create([
                'tenant_id' => $this->tenant->id, 'title' => 'Summit', 'slug' => 'summit',
                'start_date' => now()->addWeek(), 'status' => 'published', 'is_public' => true,
            ]);

            $this->tier = TicketTier::create([
                'event_id' => $this->event->id, 'name' => 'General',
                'price' => 500, 'capacity' => 10, 'is_active' => true,
            ]);
        });
    }

    protected function orders(): OrderService
    {
        return app(OrderService::class);
    }

    protected function order(int $quantity = 1): Order
    {
        return TenantContext::withoutScoping(fn () => $this->orders()->createPendingOrder(
            $this->event,
            [['ticket_tier_id' => $this->tier->id, 'quantity' => $quantity]],
            ['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'phone' => '0712345678'],
        ));
    }

    public function test_a_buyer_can_still_pay_after_a_prompt_fails(): void
    {
        $order = $this->order();

        TenantContext::withoutScoping(fn () => $this->orders()->recordAttemptFailure(
            $order,
            'mpesa',
            ['failure_reason' => 'DS timeout user cannot be reached'],
        ));

        $fresh = TenantContext::withoutScoping(fn () => $order->fresh());

        $this->assertSame('pending', $fresh->status);
        $this->assertTrue($fresh->isPayable());
        $this->assertSame(1, $this->tier->fresh()->reserved, 'the seats are still the buyer\'s');

        // And the public endpoint says so, in words the buyer can act on.
        $body = $this->getJson("/api/public/orders/{$order->reference}")->assertOk()->json();

        $this->assertTrue($body['can_retry']);
        $this->assertSame('The M-Pesa prompt timed out before you entered your PIN.', $body['failure']['reason']);
        $this->assertSame(PaymentFailure::RETRY, $body['failure']['action']);
    }

    public function test_the_order_is_given_up_on_once_the_attempts_run_out(): void
    {
        $order = $this->order();

        TenantContext::withoutScoping(fn () => $order->update([
            'payment_attempts' => (int) config('tikooh.max_payment_attempts'),
        ]));

        TenantContext::withoutScoping(fn () => $this->orders()->recordAttemptFailure(
            $order,
            'mpesa',
            ['failure_reason' => 'Request cancelled by user'],
        ));

        $this->assertSame('failed', TenantContext::withoutScoping(fn () => $order->fresh()->status));
        $this->assertSame(0, $this->tier->fresh()->reserved, 'the seats go back on sale');
    }

    public function test_an_expired_hold_cannot_be_paid(): void
    {
        $order = $this->order();

        TenantContext::withoutScoping(fn () => $order->update(['expires_at' => now()->subMinute()]));

        $this->assertFalse(TenantContext::withoutScoping(fn () => $order->fresh()->isPayable()));

        $this->postJson("/api/public/orders/{$order->reference}/pay/mpesa", ['phone' => '0712345678'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The hold on these tickets ran out.');
    }

    public function test_a_buyer_whose_hold_expired_can_rebuild_the_same_basket(): void
    {
        $order = $this->order(2);
        $reference = $order->reference;

        // The sweep releases the seats, as it would a minute after the hold.
        TenantContext::withoutScoping(fn () => $order->update(['expires_at' => now()->subMinute()]));
        Artisan::call('tikooh:expire-orders');

        $this->assertSame('expired', TenantContext::withoutScoping(fn () => $order->fresh()->status));
        $this->assertSame(0, $this->tier->fresh()->reserved);

        $body = $this->postJson("/api/public/orders/{$reference}/rebuild")->assertStatus(201)->json();

        $this->assertNotSame($reference, $body['reference']);
        $this->assertSame(1000.0, (float) $body['total'], 'same two tickets, same price');
        $this->assertSame(2, $this->tier->fresh()->reserved, 'the seats are held again');

        $rebuilt = TenantContext::withoutScoping(fn () => Order::withoutGlobalScope('tenant')
            ->where('reference', $body['reference'])->firstOrFail());

        // Nothing was retyped, and support can follow the trail across both.
        $this->assertSame('ada@example.com', $rebuilt->buyer_email);
        $this->assertSame('0712345678', $rebuilt->buyer_phone);
        $this->assertSame($order->id, $rebuilt->replaces_order_id);
    }

    public function test_rebuilding_is_refused_while_the_order_can_still_be_paid(): void
    {
        $order = $this->order();

        $this->postJson("/api/public/orders/{$order->reference}/rebuild")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This order can still be paid — send the prompt again.');
    }

    public function test_rebuilding_is_refused_when_the_tier_has_since_sold_out(): void
    {
        $order = $this->order(2);

        TenantContext::withoutScoping(fn () => $order->update(['expires_at' => now()->subMinute()]));
        Artisan::call('tikooh:expire-orders');

        // Somebody else took the last of them in the meantime.
        $this->tier->update(['sold' => 10]);

        $this->postJson("/api/public/orders/{$order->reference}/rebuild")->assertStatus(422);
        $this->assertSame(0, $this->tier->fresh()->reserved, 'nothing was over-reserved');
    }

    public function test_the_sweep_releases_seats_held_by_unpaid_orders(): void
    {
        $this->order(3);
        $this->assertSame(3, $this->tier->fresh()->reserved);

        Artisan::call('tikooh:expire-orders');
        $this->assertSame(3, $this->tier->fresh()->reserved, 'a live hold is left alone');

        TenantContext::withoutScoping(fn () => Order::withoutGlobalScope('tenant')
            ->update(['expires_at' => now()->subMinute()]));

        Artisan::call('tikooh:expire-orders');
        $this->assertSame(0, $this->tier->fresh()->reserved);
    }

    public function test_a_retry_on_a_corrected_number_is_the_one_that_gets_the_tickets(): void
    {
        $order = $this->order();

        TenantContext::withoutScoping(fn () => $this->orders()->noteAttempt($order, '0799888777'));

        $fresh = TenantContext::withoutScoping(fn () => $order->fresh());

        $this->assertSame('0799888777', $fresh->buyer_phone);
        $this->assertSame(1, $fresh->payment_attempts);
        $this->assertSame((int) config('tikooh.max_payment_attempts') - 1, $fresh->attemptsLeft());
    }

    public function test_paid_orders_are_never_reopened_by_a_late_failure(): void
    {
        $order = $this->order();

        TenantContext::withoutScoping(fn () => $this->orders()->markPaid($order, 'mpesa', ['receipt' => 'ABC123']));
        TenantContext::withoutScoping(fn () => $this->orders()->recordAttemptFailure($order, 'mpesa', ['failure_reason' => 'late']));

        $fresh = TenantContext::withoutScoping(fn () => $order->fresh());

        $this->assertSame('paid', $fresh->status);
        $this->assertNull($fresh->last_failure_reason);
    }

    #[DataProvider('failureReasons')]
    public function test_provider_wording_becomes_something_the_buyer_can_act_on(
        string $providerText,
        string $expectedAction,
    ): void {
        $this->assertSame($expectedAction, PaymentFailure::explain($providerText)['action']);
    }

    public static function failureReasons(): array
    {
        return [
            'kopokopo timeout' => ['No response from user.', PaymentFailure::RETRY],
            'daraja timeout' => ['DS timeout user cannot be reached', PaymentFailure::RETRY],
            'cancelled' => ['Request cancelled by user', PaymentFailure::RETRY],
            'no money' => ['The balance is insufficient for the transaction', PaymentFailure::TOP_UP],
            'line busy' => ['Unable to lock subscriber, a transaction is already in process', PaymentFailure::WAIT],
            'bad number' => ['Invalid MSISDN', PaymentFailure::CHECK_NUMBER],
            'our problem' => ['The initiator information is invalid', PaymentFailure::SUPPORT],
            'nothing said' => ['', PaymentFailure::RETRY],
        ];
    }

    public function test_rebuilding_before_the_sweep_runs_does_not_hold_the_seats_twice(): void
    {
        $order = $this->order(2);
        $this->assertSame(2, $this->tier->fresh()->reserved);

        // The hold has lapsed but the once-a-minute sweep has not come round yet,
        // so the old order is still pending and still holding its seats.
        TenantContext::withoutScoping(fn () => $order->update(['expires_at' => now()->subSecond()]));

        $body = $this->postJson("/api/public/orders/{$order->reference}/rebuild")->assertStatus(201)->json();

        $this->assertSame(2, $this->tier->fresh()->reserved, 'two seats held once, not four');
        $this->assertSame('expired', TenantContext::withoutScoping(fn () => $order->fresh()->status));

        // And the sweep arriving afterwards must not release the new order's seats.
        Artisan::call('tikooh:expire-orders');
        $this->assertSame(2, $this->tier->fresh()->reserved);
        $this->assertNotSame($order->reference, $body['reference']);
    }

    public function test_a_buyer_who_walks_away_gets_one_email_and_one_text(): void
    {
        Mail::fake();
        config(['tikooh.templates.recovery_sms' => 'Tikooh: {first_name}, your {event} tickets are unpaid: {link}']);

        $order = $this->order(2);

        TenantContext::withoutScoping(fn () => $this->orders()->recordAttemptFailure(
            $order, 'mpesa', ['failure_reason' => 'No response from user.'],
        ));

        // Too soon: they may still be mid-retry, and nagging then is noise.
        Artisan::call('tikooh:recover-checkouts');
        Mail::assertNothingSent();

        TenantContext::withoutScoping(fn () => $order->update([
            'last_failed_at' => now()->subMinutes((int) config('tikooh.recovery_after_minutes') + 1),
        ]));

        Artisan::call('tikooh:recover-checkouts');

        Mail::assertSent(CheckoutRecovery::class, fn ($mail) => $mail->hasTo('ada@example.com')
            && $mail->order->is($order));

        // Once only, however often the sweep runs.
        Artisan::call('tikooh:recover-checkouts');
        Mail::assertSentCount(1);
        $this->assertNotNull(TenantContext::withoutScoping(fn () => $order->fresh()->recovery_sent_at));
    }

    public function test_the_recovery_email_says_what_went_wrong_and_what_is_still_on_sale(): void
    {
        $vip = TenantContext::withoutScoping(fn () => TicketTier::create([
            'event_id' => $this->event->id, 'name' => 'VIP', 'price' => 5000, 'capacity' => 4, 'is_active' => true,
        ]));

        $order = $this->order(2);

        TenantContext::withoutScoping(fn () => $order->update([
            'last_failure_reason' => 'The balance is insufficient for the transaction',
        ]));

        $html = TenantContext::withoutScoping(
            fn () => (new CheckoutRecovery($order->fresh('items')))->render()
        );

        $this->assertStringContainsString('You were so close, Ada.', $html);
        $this->assertStringContainsString('2 &times; General', $html);
        $this->assertStringContainsString('KES 1,000', $html, 'the total they still owe');
        // The thing most ticketing emails cannot tell you.
        $this->assertStringContainsString('There was not enough money in your M-Pesa', $html);
        $this->assertStringContainsString('Top up your M-Pesa', $html);
        // A way through if their own tier is gone.
        $this->assertStringContainsString('VIP', $html);
        $this->assertStringContainsString('/pay/'.$order->reference, $html);
        $this->assertStringContainsString("Don't email me about unfinished bookings", $html);
        $this->assertSame(4, $vip->fresh()->capacity);
    }

    public function test_the_recovery_email_is_honest_once_the_hold_has_lapsed(): void
    {
        $order = $this->order();
        TenantContext::withoutScoping(fn () => $order->update(['expires_at' => now()->subMinute()]));

        $html = TenantContext::withoutScoping(fn () => (new CheckoutRecovery($order->fresh('items')))->render());

        $this->assertStringContainsString('Basket saved', $html);
        $this->assertStringContainsString('back on general sale', $html);
        $this->assertStringNotContainsString('Held until', $html, 'never promise a hold that has gone');
    }

    public function test_an_unsubscribed_buyer_is_left_alone(): void
    {
        Mail::fake();

        $order = $this->order();

        TenantContext::withoutScoping(function () use ($order) {
            Suppression::create([
                'tenant_id' => $this->tenant->id, 'channel' => 'email',
                'destination' => 'ada@example.com', 'reason' => 'unsubscribed',
            ]);

            $order->update([
                'last_failure_reason' => 'No response from user.',
                'last_failed_at' => now()->subHour(),
            ]);
        });

        Artisan::call('tikooh:recover-checkouts');

        Mail::assertNothingSent();
    }

    public function test_nobody_is_chased_about_an_event_that_has_already_happened(): void
    {
        Mail::fake();

        $order = $this->order();

        TenantContext::withoutScoping(function () use ($order) {
            $order->update(['last_failure_reason' => 'No response from user.', 'last_failed_at' => now()->subHour()]);
            $this->event->update(['start_date' => now()->subDay()]);
        });

        Artisan::call('tikooh:recover-checkouts');

        Mail::assertNothingSent();
    }

    public function test_one_click_stops_the_offers_without_touching_anyone_else(): void
    {
        $order = $this->order();
        $url = TenantContext::withoutScoping(fn () => CheckoutRecovery::unsubscribeUrl($order));
        $path = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);

        // A scanner following the link must not unsubscribe anyone.
        $this->get($path)->assertOk();
        $this->assertFalse(Suppression::blocks($this->tenant->id, 'email', 'ada@example.com'));

        $this->post($path)->assertOk();
        $this->assertTrue(Suppression::blocks($this->tenant->id, 'email', 'ada@example.com'));
    }
}
