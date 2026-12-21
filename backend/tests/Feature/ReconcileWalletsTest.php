<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Tenant;
use App\Models\TicketTier;
use App\Models\WalletEntry;
use App\Services\OrderService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * The daily proof that the ledger still matches the orders and payouts behind
 * it. Each test breaks exactly one thing and expects the command to name it.
 */
class ReconcileWalletsTest extends TestCase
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
            $this->event = Event::create(['tenant_id' => $this->tenant->id, 'title' => 'Gig', 'slug' => 'gig', 'start_date' => now()->addWeek(), 'status' => 'published', 'is_public' => true]);
            $this->tier = TicketTier::create(['event_id' => $this->event->id, 'name' => 'GA', 'price' => 1000, 'capacity' => 50, 'is_active' => true]);
        });
    }

    protected function sale(string $provider = 'kopokopo'): Order
    {
        return TenantContext::withoutScoping(function () use ($provider) {
            $order = app(OrderService::class)->createPendingOrder(
                $this->event,
                [['ticket_tier_id' => $this->tier->id, 'quantity' => 1]],
                ['name' => 'Ada', 'email' => 'ada@example.com', 'phone' => '0712345678'],
            );

            return app(OrderService::class)->markPaid($order, $provider, ['receipt' => 'R'.$order->id]);
        });
    }

    protected function reconcile(array $options = []): string
    {
        $code = Artisan::call('tikooh:reconcile', $options);

        return Artisan::output()."\nEXIT:{$code}";
    }

    public function test_a_clean_ledger_balances(): void
    {
        $this->sale();
        $this->sale('cash');

        $out = $this->reconcile();

        $this->assertStringContainsString('Ledger balances', $out);
        $this->assertStringContainsString('EXIT:0', $out);
    }

    public function test_every_fee_records_the_rate_and_base_it_was_struck_on(): void
    {
        $order = $this->sale();

        $fee = WalletEntry::withoutGlobalScope('tenant')
            ->where('order_id', $order->id)->where('type', WalletEntry::PLATFORM_FEE)->firstOrFail();

        $this->assertSame('10.00', (string) $fee->fee_percent);
        $this->assertSame('1000.00', (string) $fee->fee_base);
        $this->assertSame('-100.00', (string) $fee->amount);
    }

    public function test_it_catches_a_fee_that_is_not_its_own_rate_times_its_own_base(): void
    {
        $order = $this->sale();

        // The rate and base still say 10% of 1000. The amount no longer agrees.
        WalletEntry::withoutGlobalScope('tenant')
            ->where('order_id', $order->id)
            ->where('type', WalletEntry::PLATFORM_FEE)
            ->update(['amount' => -250]);

        $out = $this->reconcile();

        $this->assertStringContainsString('Fee does not match its own rate', $out);
        $this->assertStringContainsString('10% of 1,000.00 is 100.00', $out);
        $this->assertStringContainsString('EXIT:1', $out);
    }

    public function test_it_catches_a_fee_with_no_rate_recorded(): void
    {
        $order = $this->sale();

        WalletEntry::withoutGlobalScope('tenant')
            ->where('order_id', $order->id)
            ->where('type', WalletEntry::PLATFORM_FEE)
            ->update(['fee_percent' => null, 'fee_base' => null]);

        $this->assertStringContainsString('Fee cannot be checked', $this->reconcile());
    }

    public function test_it_catches_door_cash_credited_to_the_wallet(): void
    {
        $order = $this->sale('cash');

        // The double credit the door flow exists to avoid.
        TenantContext::withoutScoping(fn () => WalletEntry::create([
            'tenant_id' => $this->tenant->id,
            'event_id' => $this->event->id,
            'order_id' => $order->id,
            'type' => WalletEntry::SALE,
            'amount' => 1000,
            'description' => 'Should not exist',
        ]));

        $out = $this->reconcile();

        $this->assertStringContainsString('Cash credited to the wallet', $out);
        $this->assertStringContainsString('1,000.00 at stake', $out);
    }

    public function test_it_catches_a_credit_for_an_order_that_is_no_longer_paid(): void
    {
        $order = $this->sale();

        TenantContext::withoutScoping(fn () => Order::whereKey($order->id)->update(['status' => 'cancelled']));

        $this->assertStringContainsString('Money credited for an order that was not paid', $this->reconcile());
    }

    public function test_it_catches_a_paid_order_that_never_reached_the_wallet(): void
    {
        $order = $this->sale();

        WalletEntry::withoutGlobalScope('tenant')->where('order_id', $order->id)->delete();

        $out = $this->reconcile();

        $this->assertStringContainsString('Paid order never credited', $out);
        $this->assertStringContainsString('Paid order never charged a fee', $out);
    }

    public function test_it_catches_a_payout_the_wallet_never_paid_for(): void
    {
        $this->sale();

        TenantContext::withoutScoping(fn () => Payout::create([
            'tenant_id' => $this->tenant->id,
            'gross_amount' => 500, 'platform_fee' => 0, 'net_amount' => 500,
            'currency' => 'KES', 'destination_type' => 'mpesa', 'destination_account' => '0712345678',
            'status' => 'paid',
        ]));

        $out = $this->reconcile();

        $this->assertStringContainsString('Payout with no wallet debit', $out);
        $this->assertStringContainsString('500.00 at stake', $out);
    }

    public function test_it_reports_an_organiser_who_owes_more_than_they_hold(): void
    {
        // Cash only: the fee is owed, but no online sale ever funded it.
        $this->sale('cash');

        $out = $this->reconcile();

        $this->assertStringContainsString('Organiser owes more than they hold', $out);
        $this->assertStringContainsString('Acme: -100.00', $out);
    }

    public function test_a_rate_change_is_noted_but_is_not_a_fault(): void
    {
        $this->sale();

        // Yesterday's fee stays as charged; today the organiser is on 7%.
        TenantContext::withoutScoping(fn () => Tenant::whereKey($this->tenant->id)->update(['platform_fee_percent' => 7]));

        $out = $this->reconcile();

        $this->assertStringContainsString('Note — Acme', $out);
        $this->assertStringContainsString('struck at 10% on KES 1,000.00', $out);
        $this->assertStringContainsString('now on 7%', $out);
        $this->assertStringContainsString('Difference KES 30.00', $out);
        // A rate change is a decision, not a broken ledger.
        $this->assertStringContainsString('EXIT:0', $out);
    }

    public function test_cash_can_be_charged_at_its_own_rate(): void
    {
        config(['tikooh.cash_fee_percent' => 5]);

        $online = $this->sale();
        $door = $this->sale('cash');

        $feeFor = fn (Order $o) => WalletEntry::withoutGlobalScope('tenant')
            ->where('order_id', $o->id)->where('type', WalletEntry::PLATFORM_FEE)->firstOrFail();

        $this->assertSame('10.00', (string) $feeFor($online)->fee_percent);
        $this->assertSame('-100.00', (string) $feeFor($online)->amount);
        $this->assertSame('5.00', (string) $feeFor($door)->fee_percent);
        $this->assertSame('-50.00', (string) $feeFor($door)->amount);

        $this->assertStringContainsString('EXIT:0', $this->reconcile());
    }
}
