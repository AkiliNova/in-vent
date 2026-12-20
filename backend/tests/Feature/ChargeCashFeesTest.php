<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\TicketTier;
use App\Models\WalletEntry;
use App\Services\OrderService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Charging the fee on cash sales taken before the fee applied to them. This
 * reduces what an organiser can withdraw, so it reports by default and only
 * writes when told to.
 */
class ChargeCashFeesTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected Event $event;

    protected TicketTier $tier;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tikooh.platform_fee_percent' => 10, 'tikooh.fee_on_cash' => true]);

        TenantContext::withoutScoping(function () {
            $this->tenant = Tenant::create(['organization_name' => 'Acme', 'slug' => 'acme', 'email' => 'a@acme.com']);
            $this->event = Event::create(['tenant_id' => $this->tenant->id, 'title' => 'Gig', 'slug' => 'gig', 'start_date' => now()->addWeek(), 'status' => 'published', 'is_public' => true]);
            $this->tier = TicketTier::create(['event_id' => $this->event->id, 'name' => 'GA', 'price' => 1000, 'capacity' => 50, 'is_active' => true]);
        });
    }

    /** A cash sale from before the rule, with its fee entry removed. */
    protected function oldCashSale(string $phone = '0712345678'): Order
    {
        return TenantContext::withoutScoping(function () use ($phone) {
            $order = app(OrderService::class)->createPendingOrder(
                $this->event,
                [['ticket_tier_id' => $this->tier->id, 'quantity' => 1]],
                ['name' => 'Walk In', 'email' => $phone.'@door.tikooh.com', 'phone' => $phone],
            );
            $order = app(OrderService::class)->markPaid($order, 'cash', ['reference' => 'door-'.$order->reference]);

            WalletEntry::withoutGlobalScope('tenant')->where('order_id', $order->id)->delete();

            return $order;
        });
    }

    public function test_it_reports_without_writing_anything(): void
    {
        $this->oldCashSale();

        Artisan::call('tikooh:charge-cash-fees');
        $out = Artisan::output();

        $this->assertStringContainsString('Acme', $out);
        $this->assertStringContainsString('Dry run', $out);
        $this->assertSame(0, WalletEntry::withoutGlobalScope('tenant')->count(), 'a report writes no money');
    }

    public function test_apply_charges_each_cash_sale_once(): void
    {
        $this->oldCashSale('0712345678');
        $this->oldCashSale('0712345679');

        Artisan::call('tikooh:charge-cash-fees', ['--apply' => true]);

        $entries = WalletEntry::withoutGlobalScope('tenant')->get();
        $this->assertCount(2, $entries);
        $this->assertEquals(-200, $entries->sum('amount'));
        $this->assertTrue($entries->every(fn ($e) => $e->type === WalletEntry::PLATFORM_FEE));

        // Run it twice and nobody is charged twice.
        Artisan::call('tikooh:charge-cash-fees', ['--apply' => true]);
        $this->assertSame(2, WalletEntry::withoutGlobalScope('tenant')->count());
        $this->assertEquals(-200, WalletEntry::withoutGlobalScope('tenant')->sum('amount'));
    }

    public function test_a_cash_sale_already_charged_is_left_alone(): void
    {
        // Taken after the rule came in, so creditSale already charged it.
        TenantContext::withoutScoping(function () {
            $order = app(OrderService::class)->createPendingOrder(
                $this->event,
                [['ticket_tier_id' => $this->tier->id, 'quantity' => 1]],
                ['name' => 'Walk In', 'email' => 'w@door.tikooh.com', 'phone' => '0712345670'],
            );
            app(OrderService::class)->markPaid($order, 'cash', ['reference' => 'door-x']);
        });

        $this->assertSame(1, WalletEntry::withoutGlobalScope('tenant')->count());

        Artisan::call('tikooh:charge-cash-fees', ['--apply' => true]);
        $this->assertStringContainsString('No uncharged cash sales', Artisan::output());
        $this->assertSame(1, WalletEntry::withoutGlobalScope('tenant')->count());
    }

    public function test_it_leaves_online_and_complimentary_sales_alone(): void
    {
        TenantContext::withoutScoping(function () {
            $online = app(OrderService::class)->createPendingOrder(
                $this->event,
                [['ticket_tier_id' => $this->tier->id, 'quantity' => 1]],
                ['name' => 'Buyer', 'email' => 'b@x.com', 'phone' => '0712345671'],
            );
            app(OrderService::class)->markPaid($online, 'mpesa', ['receipt' => 'OK1']);

            $comp = app(OrderService::class)->createPendingOrder(
                $this->event,
                [['ticket_tier_id' => $this->tier->id, 'quantity' => 1]],
                ['name' => 'VIP', 'email' => 'v@x.com', 'phone' => '0712345672'],
            );
            $comp->update(['discount_amount' => $comp->subtotal, 'total' => 0]);
            app(OrderService::class)->markPaid($comp, 'complimentary', ['reference' => 'comp-1']);
        });

        $before = WalletEntry::withoutGlobalScope('tenant')->sum('amount');

        Artisan::call('tikooh:charge-cash-fees', ['--apply' => true]);

        $this->assertEquals($before, WalletEntry::withoutGlobalScope('tenant')->sum('amount'));
    }

    public function test_since_narrows_the_window(): void
    {
        $old = $this->oldCashSale('0712345678');
        TenantContext::withoutScoping(fn () => $old->update(['paid_at' => now()->subMonth()]));
        $this->oldCashSale('0712345679');

        Artisan::call('tikooh:charge-cash-fees', ['--apply' => true, '--since' => now()->subWeek()->toDateString()]);

        $charged = WalletEntry::withoutGlobalScope('tenant')->pluck('order_id');
        $this->assertCount(1, $charged);
        $this->assertNotContains($old->id, $charged->all());
    }

    public function test_it_does_nothing_while_the_rule_is_switched_off(): void
    {
        config(['tikooh.fee_on_cash' => false]);
        $this->oldCashSale();

        Artisan::call('tikooh:charge-cash-fees', ['--apply' => true]);

        $this->assertStringContainsString('fee_on_cash is off', Artisan::output());
        $this->assertSame(0, WalletEntry::withoutGlobalScope('tenant')->count());
    }

    public function test_it_warns_when_a_fee_is_more_than_the_organiser_holds(): void
    {
        // Nothing sold online, so there is no balance for the fee to come out
        // of: the charge is a debt rather than a deduction.
        $this->oldCashSale();

        Artisan::call('tikooh:charge-cash-fees');

        $this->assertStringContainsString('Goes negative', Artisan::output());
    }
}
