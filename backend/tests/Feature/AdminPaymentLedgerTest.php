<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\TicketTier;
use App\Models\User;
use App\Services\OrderService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The platform payments screen: every payment, every reference, and the
 * provider's own reason when one did not land.
 */
class AdminPaymentLedgerTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: Tenant, 1: Event, 2: TicketTier} */
    protected function seedOrganiser(string $org, float $price = 1000): array
    {
        return TenantContext::withoutScoping(function () use ($org, $price) {
            $tenant = Tenant::create(['organization_name' => $org, 'slug' => str($org)->slug(), 'email' => str($org)->slug().'@x.com']);
            $event = Event::create(['tenant_id' => $tenant->id, 'title' => "{$org} Fest", 'slug' => str($org)->slug().'-fest', 'start_date' => now()->addWeek(), 'status' => 'published', 'is_public' => true]);
            $tier = TicketTier::create(['event_id' => $event->id, 'name' => 'GA', 'price' => $price, 'capacity' => 20, 'is_active' => true]);

            return [$tenant, $event, $tier];
        });
    }

    protected function order(Event $event, TicketTier $tier, array $buyer = []): Order
    {
        return TenantContext::withoutScoping(fn () => app(OrderService::class)->createPendingOrder(
            $event,
            [['ticket_tier_id' => $tier->id, 'quantity' => 1]],
            $buyer + ['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'phone' => '0712345678'],
        ));
    }

    protected function asAdmin(): void
    {
        Sanctum::actingAs(TenantContext::withoutScoping(fn () => User::create([
            'name' => 'Ops', 'email' => 'ops@tikooh.com', 'password' => 'password123', 'role' => User::ROLE_SUPER_ADMIN,
        ])));
    }

    public function test_it_lists_payments_from_every_organiser_with_their_references(): void
    {
        config(['tikooh.platform_fee_percent' => 10]);

        [, $acmeEvent, $acmeTier] = $this->seedOrganiser('Acme');
        [, $globexEvent, $globexTier] = $this->seedOrganiser('Globex', 500);

        $paid = $this->order($acmeEvent, $acmeTier);
        TenantContext::withoutScoping(fn () => app(OrderService::class)->markPaid($paid, 'kopokopo', [
            'receipt' => 'OJJ1MPU40Z', 'till' => 'K123456', 'raw' => ['data' => ['id' => 'req-1']],
        ]));

        $failed = $this->order($globexEvent, $globexTier);
        TenantContext::withoutScoping(fn () => app(OrderService::class)->markFailed($failed, 'kopokopo', [
            'failure_reason' => 'No response from user.',
        ]));

        $this->asAdmin();

        $res = $this->getJson('/api/admin/payments')->assertOk();

        $rows = collect($res->json('orders.data'));
        $this->assertCount(2, $rows, 'both organisers’ payments are listed');

        $settled = $rows->firstWhere('reference', $paid->reference);
        $this->assertSame('paid', $settled['status']);
        $this->assertSame('OJJ1MPU40Z', $settled['receipt'], 'the M-Pesa receipt is shown');
        $this->assertSame('Acme', $settled['organiser']['name']);
        $this->assertNull($settled['failure_reason']);

        $turnedDown = $rows->firstWhere('reference', $failed->reference);
        $this->assertSame('failed', $turnedDown['status']);
        $this->assertSame('No response from user.', $turnedDown['failure_reason'], 'the provider’s reason is kept');

        // The fee is a negative wallet entry, not a column on the order: read it
        // from the wrong place and this screen reports zero fees on every sale.
        $this->assertEquals(100, $res->json('totals.fees'));
        $this->assertEquals(100, $settled['fee_amount']);

        $res->assertJsonPath('totals.paid_count', 1);
        $res->assertJsonPath('totals.failed_count', 1);
        $this->assertEquals(1000, $res->json('totals.collected'));
    }

    public function test_the_search_box_finds_an_order_by_its_mpesa_receipt(): void
    {
        [, $event, $tier] = $this->seedOrganiser('Acme');

        $order = $this->order($event, $tier);
        TenantContext::withoutScoping(fn () => app(OrderService::class)->markPaid($order, 'mpesa', ['receipt' => 'ULKGB67S7Q']));

        $other = $this->order($event, $tier, ['email' => 'other@example.com']);
        TenantContext::withoutScoping(fn () => app(OrderService::class)->markPaid($other, 'mpesa', ['receipt' => 'ZZZZZZZZZZ']));

        $this->asAdmin();

        $res = $this->getJson('/api/admin/payments?q=ULKGB67S7Q')->assertOk();

        $this->assertCount(1, $res->json('orders.data'));
        $this->assertSame($order->reference, $res->json('orders.data.0.reference'));
    }

    public function test_the_detail_shows_every_attempt_and_what_the_provider_sent(): void
    {
        [, $event, $tier] = $this->seedOrganiser('Acme');

        $order = $this->order($event, $tier);

        TenantContext::withoutScoping(function () use ($order) {
            app(OrderService::class)->markFailed($order, 'kopokopo', [
                'failure_reason' => 'No response from user.',
                'raw' => ['data' => ['attributes' => ['status' => 'Failed']]],
            ]);
            app(OrderService::class)->reinstate($order);
            app(OrderService::class)->markPaid($order->fresh(), 'kopokopo', [
                'receipt' => 'OJJ1MPU40Z', 'till' => 'K123456',
            ]);
        });

        $this->asAdmin();

        $res = $this->getJson('/api/admin/payments/'.$order->reference)->assertOk();

        $this->assertCount(2, $res->json('attempts'), 'the failed attempt is kept alongside the settled one');

        $attempts = collect($res->json('attempts'));
        $this->assertSame('No response from user.', $attempts->firstWhere('status', 'failed')['failure_reason']);
        $this->assertNotNull($attempts->firstWhere('status', 'failed')['raw_response'], 'the raw body is available to support');
        $this->assertSame('OJJ1MPU40Z', $attempts->firstWhere('status', 'completed')['provider_reference']);

        $res->assertJsonPath('order.status', 'paid');
        $this->assertNotEmpty($res->json('order.tickets'));
    }

    public function test_an_order_can_be_found_by_the_providers_own_reference(): void
    {
        [, $event, $tier] = $this->seedOrganiser('Acme');

        $order = $this->order($event, $tier);
        TenantContext::withoutScoping(fn () => $order->update(['provider' => 'kopokopo', 'provider_reference' => 'req-abc-123']));

        $this->asAdmin();

        $this->getJson('/api/admin/payments/req-abc-123')
            ->assertOk()
            ->assertJsonPath('order.reference', $order->reference);
    }

    public function test_organisers_cannot_read_the_platform_ledger(): void
    {
        [$tenant, $event, $tier] = $this->seedOrganiser('Acme');
        $this->order($event, $tier);

        Sanctum::actingAs(TenantContext::withoutScoping(fn () => User::create([
            'name' => 'Owner', 'email' => 'owner@acme.com', 'password' => 'password123',
            'role' => User::ROLE_ORGANIZER, 'tenant_id' => $tenant->id,
        ])));

        $this->getJson('/api/admin/payments')->assertForbidden();
    }

    /**
     * Regression: the payment-response page polls a public route, but a buyer
     * signed in as another organiser used to get a 500 there — the tenant scope
     * followed refresh() and emptied the event relation.
     */
    public function test_a_buyer_signed_in_as_another_organiser_can_still_poll_their_order(): void
    {
        [, $event, $tier] = $this->seedOrganiser('Acme');
        [$other] = $this->seedOrganiser('Globex');

        $order = $this->order($event, $tier);
        TenantContext::withoutScoping(fn () => $order->update(['provider' => 'manual', 'provider_reference' => 'pending-ref']));

        Sanctum::actingAs(TenantContext::withoutScoping(fn () => User::create([
            'name' => 'Rival', 'email' => 'rival@globex.com', 'password' => 'password123',
            'role' => User::ROLE_ORGANIZER, 'tenant_id' => $other->id,
        ])));

        $this->getJson('/api/public/orders/'.$order->reference)
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('event.title', 'Acme Fest');
    }

    public function test_the_conversion_view_shows_what_checkout_is_losing_and_why(): void
    {
        [, $event, $tier] = $this->seedOrganiser('Acme', 500);
        $orders = app(OrderService::class);

        // Two buyers paid.
        foreach (range(1, 2) as $i) {
            $paid = $this->order($event, $tier);
            TenantContext::withoutScoping(fn () => $orders->markPaid($paid, 'mpesa', ['receipt' => "OK{$i}"]));
        }

        // Three gave up: two ignored the prompt, one had no money.
        $reasons = [
            'No response from user.',
            'DS timeout user cannot be reached',
            'The balance is insufficient for the transaction',
        ];

        foreach ($reasons as $reason) {
            $lost = $this->order($event, $tier);
            TenantContext::withoutScoping(function () use ($orders, $lost, $reason) {
                $lost->update(['provider' => 'mpesa', 'payment_attempts' => (int) config('tikooh.max_payment_attempts')]);
                $orders->recordAttemptFailure($lost, 'mpesa', ['failure_reason' => $reason]);
            });
        }

        $this->asAdmin();

        $body = $this->getJson('/api/admin/payments/conversion')->assertOk()->json();

        $this->assertSame(5, $body['funnel']['started']);
        $this->assertSame(2, $body['funnel']['paid']);
        $this->assertSame(3, $body['funnel']['lost']);
        $this->assertEquals(40, $body['funnel']['rate']);
        $this->assertEquals(1000, $body['funnel']['collected']);
        $this->assertEquals(1500, $body['funnel']['lost_value'], 'the demand that walked away');

        // The two timeouts are one cause, counted together; the empty wallet is its own.
        $reasons = collect($body['reasons']);
        $this->assertSame(2, $reasons->firstWhere('reason', 'The M-Pesa prompt timed out before you entered your PIN.')['orders']);
        $this->assertSame('top_up', $reasons->firstWhere('action', 'top_up')['action']);

        $worst = $body['worst_events'][0];
        $this->assertSame($event->id, $worst['event_id']);
        $this->assertEquals(40, $worst['rate']);
        $this->assertEquals(1500, $worst['lost_value']);
    }

    public function test_free_tickets_do_not_flatter_the_conversion_rate(): void
    {
        [, $event] = $this->seedOrganiser('Acme');
        $free = TenantContext::withoutScoping(fn () => TicketTier::create([
            'event_id' => $event->id, 'name' => 'Free', 'price' => 0, 'capacity' => 50, 'is_active' => true,
        ]));

        // Free orders are marked paid without ever meeting a provider.
        $this->order($event, $free);
        $this->order($event, $free);

        $this->asAdmin();

        $this->getJson('/api/admin/payments/conversion')
            ->assertOk()
            ->assertJsonPath('funnel.started', 0)
            ->assertJsonPath('funnel.rate', null);
    }

    public function test_organisers_cannot_see_the_conversion_view(): void
    {
        [$tenant] = $this->seedOrganiser('Acme');

        Sanctum::actingAs(TenantContext::withoutScoping(fn () => User::create([
            'tenant_id' => $tenant->id, 'name' => 'Org', 'email' => 'org@acme.com',
            'password' => 'password123', 'role' => User::ROLE_ORGANIZER,
        ])));

        $this->getJson('/api/admin/payments/conversion')->assertForbidden();
    }

    public function test_ops_are_told_while_an_event_is_still_losing_buyers(): void
    {
        config(['services.telegram.bot_token' => 'tok', 'services.telegram.chat_id' => '-100']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        [, $event, $tier] = $this->seedOrganiser('Acme', 500);
        $orders = app(OrderService::class);

        // Four paid, eight lost: a third of the demand, well past the threshold.
        foreach (range(1, 4) as $i) {
            $paid = $this->order($event, $tier);
            TenantContext::withoutScoping(fn () => $orders->markPaid($paid, 'mpesa', ['receipt' => "OK{$i}"]));
        }

        foreach (range(1, 8) as $i) {
            $lost = $this->order($event, $tier);
            TenantContext::withoutScoping(function () use ($orders, $lost) {
                $lost->update(['provider' => 'mpesa', 'payment_attempts' => (int) config('tikooh.max_payment_attempts')]);
                $orders->recordAttemptFailure($lost, 'mpesa', ['failure_reason' => 'No response from user.']);
            });
        }

        Artisan::call('tikooh:conversion-watch');

        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.telegram.org')
            && str_contains($r['text'], 'Checkout is losing buyers')
            && str_contains($r['text'], 'Acme Fest')
            && str_contains($r['text'], '67% of attempts failed')
            && str_contains($r['text'], '4,000 not collected')
            && str_contains($r['text'], 'timed out before you entered your PIN'));
    }

    public function test_a_quiet_event_does_not_wake_anyone(): void
    {
        config(['services.telegram.bot_token' => 'tok', 'services.telegram.chat_id' => '-100']);
        Http::fake();

        [, $event, $tier] = $this->seedOrganiser('Acme', 500);
        $orders = app(OrderService::class);

        // One failure out of two is a terrible rate on far too little evidence.
        $paid = $this->order($event, $tier);
        TenantContext::withoutScoping(fn () => $orders->markPaid($paid, 'mpesa', ['receipt' => 'OK']));

        $lost = $this->order($event, $tier);
        TenantContext::withoutScoping(function () use ($orders, $lost) {
            $lost->update(['provider' => 'mpesa', 'payment_attempts' => (int) config('tikooh.max_payment_attempts')]);
            $orders->recordAttemptFailure($lost, 'mpesa', ['failure_reason' => 'No response from user.']);
        });

        Artisan::call('tikooh:conversion-watch');

        Http::assertNothingSent();
    }

    // ── Switching the page to one event ─────────────────────────────────────

    public function test_the_event_picker_offers_events_that_were_paid_for_and_events_that_only_tried(): void
    {
        [, $acmeEvent, $acmeTier] = $this->seedOrganiser('Acme');
        [, $luckEvent, $luckTier] = $this->seedOrganiser('Hardluck', 500);
        $this->seedOrganiser('Quiet');

        $paid = $this->order($acmeEvent, $acmeTier);
        $lost = $this->order($luckEvent, $luckTier);
        TenantContext::withoutScoping(function () use ($paid, $lost) {
            app(OrderService::class)->markPaid($paid, 'kopokopo', ['receipt' => 'ABC123']);
            app(OrderService::class)->markFailed($lost, 'kopokopo', ['failure_reason' => 'No response from user.']);
        });

        $this->asAdmin();

        $body = collect($this->getJson('/api/admin/payments/events')->assertOk()->json('events'))
            ->keyBy('title');

        // Quiet Fest has no orders at all, so there is nothing to look at.
        $this->assertCount(2, $body);
        $this->assertSame('Acme', $body['Acme Fest']['organiser']);
        $this->assertEquals(1000, $body['Acme Fest']['gross']);

        // An event that took nothing still belongs here: it is the row ops most
        // needs. The count is every attempt; the gross is only what was paid.
        $this->assertEquals(0, $body['Hardluck Fest']['gross']);
        $this->assertSame(1, $body['Hardluck Fest']['orders_count']);
    }

    public function test_switching_to_an_event_narrows_the_rows_and_the_totals(): void
    {
        config(['tikooh.platform_fee_percent' => 10]);

        [, $acmeEvent, $acmeTier] = $this->seedOrganiser('Acme');
        [, $globexEvent, $globexTier] = $this->seedOrganiser('Globex', 500);

        $mine = $this->order($acmeEvent, $acmeTier);
        $theirs = $this->order($globexEvent, $globexTier);
        TenantContext::withoutScoping(function () use ($mine, $theirs) {
            app(OrderService::class)->markPaid($mine, 'kopokopo', ['receipt' => 'MINE1']);
            app(OrderService::class)->markPaid($theirs, 'kopokopo', ['receipt' => 'THEIRS1']);
        });

        $this->asAdmin();

        // Everything: both sales.
        $this->getJson('/api/admin/payments')->assertOk()->assertJsonPath('orders.total', 2);

        // Narrowed: one sale, and the money follows the filter rather than
        // staying on the all-events figure.
        $this->getJson("/api/admin/payments?event_id={$acmeEvent->id}")
            ->assertOk()
            ->assertJsonPath('orders.total', 1)
            ->assertJsonPath('orders.data.0.receipt', 'MINE1')
            ->assertJsonPath('totals.collected', 1000)
            ->assertJsonMissing(['receipt' => 'THEIRS1']);
    }

    public function test_the_event_picker_is_not_for_organisers(): void
    {
        [$tenant] = $this->seedOrganiser('Acme');

        Sanctum::actingAs(TenantContext::withoutScoping(fn () => User::create([
            'tenant_id' => $tenant->id, 'name' => 'Org', 'email' => 'o@acme.com', 'password' => 'password123', 'role' => 'organizer',
        ])));

        $this->getJson('/api/admin/payments/events')->assertForbidden();
    }
}
