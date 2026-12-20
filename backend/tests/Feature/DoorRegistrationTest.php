<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Tenant;
use App\Models\TicketTier;
use App\Models\User;
use App\Models\WalletEntry;
use App\Services\OrderService;
use App\Services\WalletService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DoorRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected Event $event;

    protected TicketTier $tier;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::withoutScoping(function () {
            $tenant = Tenant::create(['organization_name' => 'Acme', 'slug' => 'acme', 'email' => 'a@acme.com']);
            $this->event = Event::create(['tenant_id' => $tenant->id, 'title' => 'Gig', 'slug' => 'gig', 'start_date' => now()->addHour(), 'status' => 'published', 'is_public' => true]);
            $this->tier = TicketTier::create(['event_id' => $this->event->id, 'name' => 'GA', 'price' => 1000, 'capacity' => 5, 'is_active' => true]);
            Sanctum::actingAs(User::create(['tenant_id' => $tenant->id, 'name' => 'Door', 'email' => 'door@acme.com', 'password' => 'password123', 'role' => User::ROLE_STAFF]));
        });
    }

    protected function register(array $overrides = [])
    {
        return $this->postJson("/api/events/{$this->event->uuid}/registrations", $overrides + [
            'ticket_tier_id' => $this->tier->id, 'name' => 'Walk In', 'payment' => 'cash', 'phone' => '0712345678',
        ]);
    }

    public function test_a_phone_number_is_required_and_must_be_a_mobile(): void
    {
        $this->register(['phone' => null])->assertStatus(422)->assertJsonValidationErrors(['phone' => 'Enter the guest\'s phone number.']);
        $this->register(['phone' => '075824871'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->register(['phone' => '020 2222 333'])->assertStatus(422)->assertJsonFragment(['Please use a mobile number. We send your ticket by SMS.']);
        $this->register(['phone' => '+256 772 123 456'])->assertCreated();
    }

    public function test_a_complimentary_guest_gets_a_ticket_the_scanner_accepts(): void
    {
        $code = $this->register(['payment' => 'complimentary', 'email' => 'vip@x.com'])
            ->assertCreated()->assertJsonPath('total', '0.00')->json('tickets.0.code');

        $this->postJson("/api/events/{$this->event->uuid}/check-in/scan", ['code' => $code])->assertOk()->assertJsonPath('result', 'accepted');
        $this->assertSame(0, WalletEntry::withoutGlobalScope('tenant')->count());
    }

    public function test_door_cash_is_never_credited_but_the_platform_fee_is_charged(): void
    {
        config(['tikooh.platform_fee_percent' => 10, 'tikooh.fee_on_cash' => true]);

        $this->register()->assertCreated()
            ->assertJsonPath('total', '1000.00')
            // Said out loud at the door rather than turning up on the wallet
            // unannounced.
            ->assertJsonPath('platform_fee', 100);

        $this->assertSame(1, $this->tier->fresh()->sold);

        $entries = WalletEntry::withoutGlobalScope('tenant')->get();

        // The cash is in the organiser's hand, so crediting it would let them
        // withdraw it twice. The fee stands on its own.
        $this->assertCount(1, $entries);
        $this->assertSame(WalletEntry::PLATFORM_FEE, $entries[0]->type);
        $this->assertEquals(-100, $entries[0]->amount);
        $this->assertStringContainsString('cash sale', $entries[0]->description);
    }

    public function test_the_cash_fee_comes_out_of_what_the_organiser_can_withdraw(): void
    {
        config(['tikooh.platform_fee_percent' => 10, 'tikooh.fee_on_cash' => true]);

        // One online sale Tikooh holds the money for, one cash sale it does not.
        $online = TenantContext::withoutScoping(fn () => app(OrderService::class)->createPendingOrder(
            $this->event,
            [['ticket_tier_id' => $this->tier->id, 'quantity' => 1]],
            ['name' => 'Buyer', 'email' => 'b@x.com', 'phone' => '0712345679'],
        ));
        TenantContext::withoutScoping(fn () => app(OrderService::class)->markPaid($online, 'mpesa', ['receipt' => 'OK1']));

        $this->register()->assertCreated();

        // 1,000 held, less 100 on it, less 100 on the 1,000 taken at the door.
        $this->assertEquals(800.0, app(WalletService::class)->balance($this->event->tenant_id));
    }

    public function test_a_complimentary_ticket_is_still_free_of_charge(): void
    {
        config(['tikooh.platform_fee_percent' => 10, 'tikooh.fee_on_cash' => true]);

        $this->register(['payment' => 'complimentary'])->assertCreated()
            ->assertJsonPath('platform_fee', 0);

        $this->assertSame(0, WalletEntry::withoutGlobalScope('tenant')->count());
    }

    public function test_the_cash_fee_can_be_switched_off(): void
    {
        config(['tikooh.platform_fee_percent' => 10, 'tikooh.fee_on_cash' => false]);

        $this->register()->assertCreated()->assertJsonPath('platform_fee', 0);

        $this->assertSame(0, WalletEntry::withoutGlobalScope('tenant')->count());
    }

    public function test_walk_ins_without_an_email_can_still_be_registered(): void
    {
        $this->register()->assertCreated();
        $this->register(['name' => 'Second Guest'])->assertCreated();

        $this->getJson("/api/events/{$this->event->uuid}/registrations")
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('total', 2)
            ->assertJsonPath('summary.count', 2);

        // Paged, but the summary still covers every registration.
        $this->getJson("/api/events/{$this->event->uuid}/registrations?per_page=1")
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('summary.count', 2);
    }
}
