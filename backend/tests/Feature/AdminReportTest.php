<?php

namespace Tests\Feature;

use App\Models\Attendee;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Tenant;
use App\Models\TicketTier;
use App\Models\User;
use App\Services\OrderService;
use App\Services\WalletService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The reports an organiser is shown across a table, and the platform figures
 * that must not travel with them.
 */
class AdminReportTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected Event $event;

    protected TicketTier $tier;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tikooh.platform_fee_percent' => 10, 'tikooh.fee_on_cash' => true, 'tikooh.cash_fee_percent' => null]);

        TenantContext::withoutScoping(function () {
            $this->tenant = Tenant::create(['organization_name' => 'Acme', 'slug' => 'acme', 'email' => 'a@acme.com']);
            $this->event = Event::create([
                'tenant_id' => $this->tenant->id, 'title' => 'Acme Fest', 'slug' => 'acme-fest',
                'start_date' => now()->addWeek(), 'status' => 'published', 'is_public' => true, 'capacity' => 100,
            ]);
            $this->tier = TicketTier::create([
                'event_id' => $this->event->id, 'name' => 'GA', 'price' => 1000, 'capacity' => 100, 'is_active' => true,
            ]);
        });
    }

    protected function sell(string $provider = 'kopokopo', int $qty = 1, string $phone = '0712345678')
    {
        return TenantContext::withoutScoping(function () use ($provider, $qty, $phone) {
            $order = app(OrderService::class)->createPendingOrder(
                $this->event,
                [['ticket_tier_id' => $this->tier->id, 'quantity' => $qty]],
                ['name' => 'Ada Lovelace', 'email' => $phone.'@example.com', 'phone' => $phone],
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

    public function test_only_platform_staff_can_open_reports(): void
    {
        Sanctum::actingAs(TenantContext::withoutScoping(fn () => User::create([
            'name' => 'Organiser', 'email' => 'o@acme.com', 'password' => 'password123', 'role' => User::ROLE_ORGANIZER,
        ])));

        $this->getJson('/api/admin/reports')->assertForbidden();
        $this->getJson('/api/admin/reports/summary')->assertForbidden();
    }

    public function test_the_nav_lists_every_report_and_what_it_can_be_narrowed_to(): void
    {
        $this->sell();
        $this->asAdmin();

        $body = $this->getJson('/api/admin/reports')->assertOk()->json();

        $keys = array_column($body['reports'], 'key');

        foreach (['summary', 'sales', 'conversion', 'payments', 'settlement', 'payouts', 'ledger', 'attendees', 'turnout', 'buyers', 'organisers'] as $expected) {
            $this->assertContains($expected, $keys);
        }

        $this->assertSame('Acme Fest', $body['events'][0]['title']);
        $this->assertSame('Acme', $body['organisers'][0]['name']);
    }

    public function test_an_organisers_nav_hides_the_reports_that_are_about_the_platform(): void
    {
        $this->asAdmin();

        $keys = array_column($this->getJson('/api/admin/reports?audience=organiser')->assertOk()->json('reports'), 'key');

        $this->assertNotContains('organisers', $keys);
        $this->assertNotContains('ledger', $keys);
        $this->assertContains('summary', $keys);
        $this->assertContains('settlement', $keys);
    }

    public function test_an_organisers_copy_is_built_without_what_tikooh_earned(): void
    {
        $this->sell();
        $this->asAdmin();

        $internal = $this->getJson("/api/admin/reports/summary?event_id={$this->event->id}")->assertOk()->json();
        $shared = $this->getJson("/api/admin/reports/summary?event_id={$this->event->id}&audience=organiser")
            ->assertOk()->json();

        $this->assertContains('Tikooh earned', array_column($internal['tiles'], 'label'));

        // Not hidden by the front end — never sent. A field that was never in
        // the payload cannot be read out of a network tab.
        $this->assertNotContains('Tikooh earned', array_column($shared['tiles'], 'label'));
        $this->assertStringNotContainsStringIgnoringCase('tikooh earned', json_encode($shared['tiles']));
        $this->assertSame('organiser', $shared['audience']);
    }

    public function test_an_internal_report_is_refused_to_an_organiser_audience(): void
    {
        $this->asAdmin();

        $this->getJson('/api/admin/reports/organisers?audience=organiser')->assertForbidden();
        $this->getJson('/api/admin/reports/ledger?audience=organiser')->assertForbidden();
        $this->getJson('/api/admin/reports/organisers')->assertOk();
    }

    public function test_the_settlement_names_the_fee_but_an_organiser_never_sees_the_rate_table(): void
    {
        $this->sell();
        $this->sell('cash');
        $this->asAdmin();

        $internal = $this->getJson("/api/admin/reports/settlement?event_id={$this->event->id}")->assertOk()->json();
        $shared = $this->getJson("/api/admin/reports/settlement?event_id={$this->event->id}&audience=organiser")
            ->assertOk()->json();

        $titles = fn ($body) => array_column($body['sections'], 'title');

        $this->assertContains('What the fee was struck at', $titles($internal));
        $this->assertNotContains('What the fee was struck at', $titles($shared));

        // The statement still balances for them: the deduction is named.
        $statement = collect($shared['sections'])->firstWhere('kind', 'statement');
        $lines = array_column($statement['rows'], 'line');

        $this->assertContains('Service fee', $lines);
        $this->assertContains('Cash you already hold, removed', $lines);
    }

    public function test_the_statement_keeps_door_cash_out_of_what_can_be_paid_out(): void
    {
        $this->sell();          // 1,000 online
        $this->sell('cash');    // 1,000 at the door

        $this->asAdmin();

        $this->getJson("/api/admin/reports/settlement?event_id={$this->event->id}")
            ->assertOk()
            ->assertJsonPath('tiles.0.value', 2000)   // gross
            ->assertJsonPath('tiles.1.value', 1000);  // collected by Tikooh

        // Online 1,000 less 200 of fees on both sales.
        $this->assertEquals(800, TenantContext::withoutScoping(
            fn () => app(WalletService::class)->balance($this->tenant->id)
        ));
    }

    public function test_a_report_that_needs_an_event_says_so_rather_than_guessing(): void
    {
        $this->asAdmin();

        $this->getJson('/api/admin/reports/attendees')
            ->assertOk()
            ->assertJsonPath('needs_event', true)
            ->assertJsonPath('tiles', []);

        $this->getJson("/api/admin/reports/attendees?event_id={$this->event->id}")
            ->assertOk()
            ->assertJsonPath('needs_event', false);
    }

    public function test_the_attendee_register_shows_who_arrived(): void
    {
        $this->sell();
        $this->asAdmin();

        TenantContext::withoutScoping(fn () => Attendee::where('event_id', $this->event->id)
            ->update(['checked_in_at' => now()]));

        $body = $this->getJson("/api/admin/reports/attendees?event_id={$this->event->id}")->assertOk()->json();

        $this->assertEquals(1, $body['tiles'][0]['value']);   // on the list
        $this->assertEquals(1, $body['tiles'][1]['value']);   // arrived

        $register = collect($body['sections'])->firstWhere('title', 'The register');

        $this->assertSame('Ada Lovelace', $register['rows'][0]['name']);
        $this->assertSame('Yes', $register['rows'][0]['arrived']);
    }

    public function test_turnout_says_plainly_when_the_door_never_scanned_anyone(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->sell('cash', 1, '07123456'.str_pad((string) $i, 2, '0', STR_PAD_LEFT));
        }

        $this->asAdmin();

        $body = $this->getJson("/api/admin/reports/turnout?event_id={$this->event->id}")->assertOk()->json();

        $notes = collect($body['sections'])->firstWhere('kind', 'notes');

        $this->assertStringContainsString('Nothing was ever scanned', $notes['notes'][0]);
        $this->assertEquals(25, collect($body['tiles'])->firstWhere('label', 'No-shows')['value']);
    }

    public function test_turnout_buckets_arrivals_by_the_hour(): void
    {
        $this->sell();

        TenantContext::withoutScoping(function () {
            $attendee = Attendee::where('event_id', $this->event->id)->first();
            $attendee->update(['checked_in_at' => now()]);

            CheckIn::create([
                'event_id' => $this->event->id, 'attendee_id' => $attendee->id,
                'result' => 'accepted', 'method' => 'qr', 'direction' => 'in',
                'scanned_at' => now(),
            ]);
        });

        $this->asAdmin();

        $body = $this->getJson("/api/admin/reports/turnout?event_id={$this->event->id}")->assertOk()->json();

        $arrivals = collect($body['sections'])->firstWhere('title', 'Arrivals by the hour');

        $this->assertSame(1, $arrivals['rows'][0]['arrivals']);
        $this->assertEquals(1, collect($body['tiles'])->firstWhere('label', 'Scans accepted')['value']);
    }

    public function test_payments_lists_what_arrived_and_how(): void
    {
        $order = $this->sell();
        $this->sell('cash');

        $this->asAdmin();

        $body = $this->getJson("/api/admin/reports/payments?event_id={$this->event->id}")->assertOk()->json();

        $this->assertEquals(2000, $body['tiles'][0]['value']);
        $this->assertEquals(1000, $body['tiles'][1]['value']);  // through Tikooh
        $this->assertEquals(1000, $body['tiles'][2]['value']);  // cash

        $channels = collect($body['sections'])->firstWhere('title', 'How the money arrived');
        $this->assertContains('Cash at the door', array_column($channels['rows'], 'method'));

        $received = collect($body['sections'])->firstWhere('title', 'Payments received');
        $this->assertContains($order->reference, array_column($received['rows'], 'reference'));
    }

    public function test_a_report_exports_as_a_csv_with_its_heading(): void
    {
        $this->sell();
        $this->asAdmin();

        $response = $this->get("/api/admin/reports/summary/export?event_id={$this->event->id}");
        $response->assertOk();

        ob_start();
        $response->sendContent();
        $csv = ob_get_clean();

        $this->assertStringContainsString('Event summary', $csv);
        $this->assertStringContainsString('Acme Fest', $csv);
        $this->assertStringContainsString('Tickets sold', $csv);
        $this->assertStringContainsString('What sold', $csv);
    }

    public function test_an_export_for_an_organiser_leaves_the_platform_figures_out(): void
    {
        $this->sell();
        $this->asAdmin();

        $response = $this->get("/api/admin/reports/summary/export?event_id={$this->event->id}&audience=organiser");
        $response->assertOk();

        ob_start();
        $response->sendContent();
        $csv = ob_get_clean();

        $this->assertStringContainsString('Gross sales', $csv);
        $this->assertStringNotContainsStringIgnoringCase('Tikooh earned', $csv);
    }

    public function test_it_refuses_a_report_it_does_not_have(): void
    {
        $this->asAdmin();

        $this->getJson('/api/admin/reports/everything')->assertNotFound();
    }
}
