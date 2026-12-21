<?php

namespace Tests\Feature;

use App\Models\Attendee;
use App\Models\Event;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\TicketTier;
use App\Models\User;
use App\Services\OrderService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Per-event analytics and the CSV exports behind them.
 *
 * The figures that matter here are the ones no single table holds: the fee is
 * in the ledger, the cash is in the order, and they must never be added up as
 * though Tikooh held both.
 */
class AdminAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: Tenant, 1: Event, 2: TicketTier} */
    protected function seedOrganiser(string $org, float $price = 1000): array
    {
        return TenantContext::withoutScoping(function () use ($org, $price) {
            $tenant = Tenant::create(['organization_name' => $org, 'slug' => str($org)->slug(), 'email' => str($org)->slug().'@x.com']);
            $event = Event::create(['tenant_id' => $tenant->id, 'title' => "{$org} Fest", 'slug' => str($org)->slug().'-fest', 'start_date' => now()->addWeek(), 'status' => 'published', 'is_public' => true, 'capacity' => 100]);
            $tier = TicketTier::create(['event_id' => $event->id, 'name' => 'GA', 'price' => $price, 'capacity' => 100, 'is_active' => true]);

            return [$tenant, $event, $tier];
        });
    }

    protected function sell(Event $event, TicketTier $tier, string $provider = 'kopokopo', int $qty = 1): Order
    {
        return TenantContext::withoutScoping(function () use ($event, $tier, $provider, $qty) {
            $order = app(OrderService::class)->createPendingOrder(
                $event,
                [['ticket_tier_id' => $tier->id, 'quantity' => $qty]],
                ['name' => 'Ada', 'email' => 'ada@example.com', 'phone' => '0712345678'],
            );

            return app(OrderService::class)->markPaid($order, $provider, ['receipt' => 'R'.$order->id]);
        });
    }

    protected function asAdmin(): void
    {
        Sanctum::actingAs(TenantContext::withoutScoping(fn () => User::create([
            'name' => 'Ops', 'email' => 'ops@tikooh.com', 'password' => 'password123', 'role' => User::ROLE_SUPER_ADMIN,
        ])));
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['tikooh.platform_fee_percent' => 10, 'tikooh.fee_on_cash' => true, 'tikooh.cash_fee_percent' => null]);
    }

    public function test_only_platform_staff_can_see_it(): void
    {
        Sanctum::actingAs(TenantContext::withoutScoping(fn () => User::create([
            'name' => 'Organiser', 'email' => 'o@acme.com', 'password' => 'password123', 'role' => User::ROLE_ORGANIZER,
        ])));

        $this->getJson('/api/admin/analytics')->assertForbidden();
    }

    public function test_it_keeps_door_cash_out_of_what_tikooh_holds(): void
    {
        [, $event, $tier] = $this->seedOrganiser('Acme');

        $this->sell($event, $tier);               // 1,000 online
        $this->sell($event, $tier, 'cash');       // 1,000 at the door

        $this->asAdmin();

        $this->getJson('/api/admin/analytics')
            ->assertOk()
            ->assertJsonPath('totals.gross', 2000)
            // Money Tikooh actually held, and so can pay out.
            ->assertJsonPath('totals.online', 1000)
            ->assertJsonPath('totals.cash', 1000)
            // 10% of both, because the door used Tikooh to register the guest.
            ->assertJsonPath('totals.fees', 200)
            ->assertJsonPath('totals.effective_rate', 10);
    }

    public function test_the_effective_rate_is_read_from_the_ledger_not_the_setting(): void
    {
        [$tenant, $event, $tier] = $this->seedOrganiser('Acme');

        $this->sell($event, $tier);

        // Yesterday's sale was charged at 10%. The rate moves today.
        TenantContext::withoutScoping(fn () => Tenant::whereKey($tenant->id)->update(['platform_fee_percent' => 7]));

        $this->asAdmin();

        // The headline setting now says 7%, but the money taken was 10%, and
        // that is what the screen must show.
        $this->getJson('/api/admin/analytics')
            ->assertOk()
            ->assertJsonPath('totals.fees', 100)
            ->assertJsonPath('totals.effective_rate', 10);
    }

    public function test_it_reports_each_event_with_the_figures_it_is_judged_on(): void
    {
        [, $acme, $acmeTier] = $this->seedOrganiser('Acme');
        [, $globex, $globexTier] = $this->seedOrganiser('Globex', 500);

        $this->sell($acme, $acmeTier, 'kopokopo', 2);
        $this->sell($acme, $acmeTier, 'cash');
        $this->sell($globex, $globexTier);

        // Checkout already registered the buyer. They turned up.
        TenantContext::withoutScoping(fn () => Attendee::where('event_id', $acme->id)
            ->update(['checked_in_at' => now()]));

        $this->asAdmin();

        $rows = collect($this->getJson('/api/admin/analytics')->assertOk()->json('events'))->keyBy('title');

        $this->assertEquals(3000.0, $rows['Acme Fest']['gross']);
        $this->assertEquals(2000.0, $rows['Acme Fest']['online']);
        $this->assertEquals(1000.0, $rows['Acme Fest']['cash']);
        $this->assertEquals(300.0, $rows['Acme Fest']['fees']);
        $this->assertEquals(3, $rows['Acme Fest']['tickets']);
        $this->assertEquals(100, $rows['Acme Fest']['capacity']);
        $this->assertEquals(3.0, $rows['Acme Fest']['sell_through']);
        $this->assertEquals(1, $rows['Acme Fest']['checked_in']);
        $this->assertEquals(100.0, $rows['Acme Fest']['check_in_rate']);

        $this->assertEquals(500.0, $rows['Globex Fest']['gross']);
        $this->assertEquals(0.0, $rows['Globex Fest']['cash']);
    }

    public function test_one_event_can_be_opened_on_its_own(): void
    {
        [, $event, $tier] = $this->seedOrganiser('Acme');

        $this->sell($event, $tier, 'kopokopo', 2);

        $this->asAdmin();

        $this->getJson("/api/admin/analytics/events/{$event->uuid}")
            ->assertOk()
            ->assertJsonPath('event.title', 'Acme Fest')
            ->assertJsonPath('money.gross', 2000)
            ->assertJsonPath('money.fees', 200)
            ->assertJsonPath('orders.paid', 1)
            ->assertJsonPath('tiers.0.tier', 'GA')
            ->assertJsonPath('tiers.0.sold', 2);
    }

    public function test_the_orders_export_carries_the_fee_that_was_actually_charged(): void
    {
        [$tenant, $event, $tier] = $this->seedOrganiser('Acme');

        $order = $this->sell($event, $tier);

        // The rate changes after the sale. The export must not follow it.
        TenantContext::withoutScoping(fn () => Tenant::whereKey($tenant->id)->update(['platform_fee_percent' => 7]));

        $this->asAdmin();

        $csv = $this->streamed('/api/admin/analytics/exports/orders');

        $this->assertStringContainsString('Reference,"Paid at",Status,Provider,Organiser', $csv);
        $this->assertStringContainsString($order->reference, $csv);
        // 100 charged at 10%, not 70 at today's 7%.
        $this->assertStringContainsString(',1000.00,100.00,10.00,KES', $csv);
    }

    public function test_the_ledger_export_shows_what_each_fee_was_struck_on(): void
    {
        [, $event, $tier] = $this->seedOrganiser('Acme');

        $this->sell($event, $tier, 'cash');

        $this->asAdmin();

        $csv = $this->streamed('/api/admin/analytics/exports/ledger');

        $this->assertStringContainsString('Payout,Type,Amount,"Fee rate %","Charged on"', $csv);
        $this->assertStringContainsString('platform_fee,-100.00,10.00,1000.00', $csv);
    }

    public function test_the_events_export_names_the_cash_apart(): void
    {
        [, $event, $tier] = $this->seedOrganiser('Acme');

        $this->sell($event, $tier, 'cash');

        $this->asAdmin();

        $csv = $this->streamed('/api/admin/analytics/exports/events');

        $this->assertStringContainsString('Gross,Online,"Cash at door"', $csv);
        $this->assertStringContainsString('"Acme Fest",Acme,', $csv);
    }

    public function test_it_refuses_an_export_it_does_not_have(): void
    {
        $this->asAdmin();

        $this->get('/api/admin/analytics/exports/everything')->assertNotFound();
    }

    /** Reads a streamed download into a string. */
    protected function streamed(string $url): string
    {
        $response = $this->get($url);
        $response->assertOk();

        ob_start();
        $response->sendContent();

        return ob_get_clean();
    }
}
