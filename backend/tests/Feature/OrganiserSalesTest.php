<?php

namespace Tests\Feature;

use App\Models\Attendee;
use App\Models\Event;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WalletEntry;
use App\Support\PhoneSearch;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An organiser checking their own sales.
 *
 * The question this answers is the one asked at the gate: somebody says they
 * paid, and the only thing they can tell you is the number they paid from.
 */
class OrganiserSalesTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $acme;

    protected Tenant $rival;

    protected Event $gig;

    protected User $organiser;

    protected User $usher;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::withoutScoping(function () {
            $this->acme = Tenant::create(['organization_name' => 'Acme Live', 'slug' => 'acme', 'email' => 'a@acme.com']);
            $this->rival = Tenant::create(['organization_name' => 'Rival', 'slug' => 'rival', 'email' => 'r@rival.com']);

            $this->gig = Event::create(['tenant_id' => $this->acme->id, 'title' => 'Park & Chill', 'slug' => 'pc', 'start_date' => '2026-12-20 14:00:00', 'status' => 'published']);

            $this->organiser = User::create(['tenant_id' => $this->acme->id, 'name' => 'Trust', 'email' => 't@acme.com', 'password' => bcrypt('x'), 'role' => 'organizer']);
            $this->usher = User::create(['tenant_id' => $this->acme->id, 'name' => 'Gate', 'email' => 'g@acme.com', 'password' => bcrypt('x'), 'role' => 'staff']);
        });
    }

    /** A settled M-Pesa sale, phone stored in whatever shape is given. */
    protected function sale(string $phone, float $amount = 500, array $overrides = []): Order
    {
        return TenantContext::withoutScoping(function () use ($phone, $amount, $overrides) {
            $order = Order::create($overrides + [
                'tenant_id' => $this->acme->id,
                'event_id' => $this->gig->id,
                'reference' => 'TKH-'.strtoupper(bin2hex(random_bytes(4))),
                'buyer_name' => 'Benjamin',
                'buyer_email' => 'ben@example.com',
                'buyer_phone' => $phone,
                'subtotal' => $amount,
                'total' => $amount,
                'currency' => 'KES',
                'status' => 'paid',
                'provider' => 'kopokopo',
                'paid_at' => now(),
            ]);

            Payment::create([
                'order_id' => $order->id,
                'provider' => 'kopokopo',
                'provider_reference' => 'ULKGB67S7Q',
                'provider_account' => '824686',
                'amount' => $amount,
                'currency' => 'KES',
                'status' => 'completed',
                'confirmed_at' => now(),
            ]);

            WalletEntry::create(['tenant_id' => $this->acme->id, 'event_id' => $this->gig->id, 'order_id' => $order->id, 'type' => WalletEntry::SALE, 'amount' => $amount, 'currency' => 'KES', 'description' => 'Ticket sale']);
            WalletEntry::create(['tenant_id' => $this->acme->id, 'event_id' => $this->gig->id, 'order_id' => $order->id, 'type' => WalletEntry::PLATFORM_FEE, 'amount' => -($amount * 0.1), 'currency' => 'KES', 'description' => 'Platform fee']);

            return $order;
        });
    }

    // ── Finding somebody by the number they paid from ───────────────────────

    /**
     * The whole point. Production stores +254…, 07… and bare 7… in the same
     * column, so every one of these must find the same sale.
     */
    #[DataProvider('phoneShapes')]
    public function test_a_buyer_is_found_whatever_shape_the_number_is_in(string $stored, string $searched): void
    {
        $order = $this->sale($stored);

        Sanctum::actingAs($this->organiser);

        $this->getJson('/api/sales?q='.urlencode($searched))
            ->assertOk()
            ->assertJsonPath('orders.total', 1)
            ->assertJsonPath('orders.data.0.reference', $order->reference)
            ->assertJsonPath('orders.data.0.receipt', 'ULKGB67S7Q');
    }

    public static function phoneShapes(): array
    {
        return [
            'stored international, searched local' => ['+254712345678', '0712345678'],
            'stored local, searched international' => ['0712345678', '+254712345678'],
            'stored local, searched bare' => ['0712345678', '712345678'],
            'stored bare, searched local' => ['712345678', '0712345678'],
            'stored international, searched spaced' => ['+254712345678', '0712 345 678'],
            'stored local, searched with 254 prefix' => ['0712345678', '254712345678'],
        ];
    }

    public function test_a_different_number_is_not_a_match(): void
    {
        $this->sale('0712345678');

        Sanctum::actingAs($this->organiser);

        $this->getJson('/api/sales?q=0733999888')->assertOk()->assertJsonPath('orders.total', 0);
    }

    public function test_the_last_seven_digits_are_enough(): void
    {
        $this->sale('+254712345678');

        Sanctum::actingAs($this->organiser);

        // People at a gate often read out only the tail of their number.
        $this->getJson('/api/sales?q=2345678')->assertOk()->assertJsonPath('orders.total', 1);
    }

    public function test_a_number_that_differs_only_at_the_end_is_not_a_match(): void
    {
        $this->sale('0712345678');

        Sanctum::actingAs($this->organiser);

        // Shares nine of ten characters; still a different person.
        $this->getJson('/api/sales?q=0712345699')->assertOk()->assertJsonPath('orders.total', 0);
    }

    public function test_the_mpesa_code_off_the_buyers_sms_finds_the_sale(): void
    {
        $order = $this->sale('0712345678');

        Sanctum::actingAs($this->organiser);

        $this->getJson('/api/sales?q=ULKGB67S7Q')
            ->assertOk()
            ->assertJsonPath('orders.total', 1)
            ->assertJsonPath('orders.data.0.reference', $order->reference);
    }

    public function test_the_name_still_works(): void
    {
        $this->sale('0712345678');

        Sanctum::actingAs($this->organiser);

        $this->getJson('/api/sales?q=Benjamin')->assertOk()->assertJsonPath('orders.total', 1);
    }

    // ── What the organiser is allowed to see ────────────────────────────────

    public function test_an_organiser_never_sees_another_organisers_sales(): void
    {
        $this->sale('0712345678');

        $theirs = TenantContext::withoutScoping(fn () => Order::create([
            'tenant_id' => $this->rival->id,
            'event_id' => Event::create(['tenant_id' => $this->rival->id, 'title' => 'Theirs', 'slug' => 'theirs', 'start_date' => '2026-12-21', 'status' => 'published'])->id,
            'reference' => 'TKH-RIVAL',
            'buyer_name' => 'Benjamin',
            'buyer_email' => 'ben@example.com',
            'buyer_phone' => '0712345678',
            'subtotal' => 9000, 'total' => 9000, 'currency' => 'KES',
            'status' => 'paid', 'provider' => 'kopokopo', 'paid_at' => now(),
        ]));

        Sanctum::actingAs($this->organiser);

        // Same buyer, same number, two organisers: only one row comes back.
        $this->getJson('/api/sales?q=0712345678')
            ->assertOk()
            ->assertJsonPath('orders.total', 1)
            ->assertJsonMissing(['reference' => 'TKH-RIVAL']);

        // And it cannot be reached by name either.
        $this->getJson('/api/sales/TKH-RIVAL')->assertNotFound();

        $this->assertDatabaseHas('orders', ['id' => $theirs->id]);
    }

    public function test_door_staff_can_check_a_payment(): void
    {
        $this->sale('0712345678');

        Sanctum::actingAs($this->usher);

        $this->getJson('/api/sales?q=0712345678')->assertOk()->assertJsonPath('orders.total', 1);
    }

    public function test_the_raw_provider_callback_is_not_exposed_to_organisers(): void
    {
        $order = $this->sale('0712345678');

        Sanctum::actingAs($this->organiser);

        $body = $this->getJson('/api/sales/'.$order->reference)->assertOk()->json();

        $this->assertSame('ULKGB67S7Q', $body['attempts'][0]['receipt']);
        $this->assertArrayNotHasKey('raw_response', $body['attempts'][0]);
        // The till is the platform's business, not the organiser's.
        $this->assertArrayNotHasKey('provider_account', $body['attempts'][0]);
    }

    // ── Money, split honestly ───────────────────────────────────────────────

    public function test_cash_at_the_door_is_kept_apart_from_money_tikooh_holds(): void
    {
        // Two online sales and one taken in cash at the gate.
        $this->sale('0712345678', 500);
        $this->sale('0722000111', 1500);

        TenantContext::withoutScoping(fn () => Order::create([
            'tenant_id' => $this->acme->id,
            'event_id' => $this->gig->id,
            'reference' => 'TKH-DOOR1',
            'buyer_name' => 'Walk-in',
            'buyer_email' => 'door@tikooh.com',
            'subtotal' => 1000, 'total' => 1000, 'currency' => 'KES',
            'status' => 'paid', 'provider' => 'cash', 'paid_at' => now(),
            'metadata' => ['channel' => 'door', 'registered_by' => $this->organiser->id],
        ]));

        Sanctum::actingAs($this->organiser);

        $body = $this->getJson('/api/sales')->assertOk()->json('totals');

        // Online: 2,000 taken, 200 fee, 1,800 theirs.
        $this->assertEquals(2, $body['online']['orders']);
        $this->assertEquals(2000, $body['online']['amount']);
        $this->assertEquals(200, $body['platform_fees']);
        $this->assertEquals(1800, $body['net_from_tikooh']);

        // Cash: counted, but never mixed into the online figure and never charged.
        $this->assertEquals(1, $body['door']['orders']);
        $this->assertEquals(1000, $body['door']['amount']);
    }

    public function test_a_door_sale_says_it_was_cash_rather_than_showing_an_empty_receipt(): void
    {
        TenantContext::withoutScoping(fn () => Order::create([
            'tenant_id' => $this->acme->id,
            'event_id' => $this->gig->id,
            'reference' => 'TKH-DOOR2',
            'buyer_name' => 'Walk-in',
            'buyer_email' => 'door@tikooh.com',
            'subtotal' => 1000, 'total' => 1000, 'currency' => 'KES',
            'status' => 'paid', 'provider' => 'cash', 'paid_at' => now(),
            'metadata' => ['channel' => 'door'],
        ]));

        Sanctum::actingAs($this->organiser);

        $this->getJson('/api/sales')
            ->assertOk()
            ->assertJsonPath('orders.data.0.channel', 'door')
            ->assertJsonPath('orders.data.0.receipt', null)
            ->assertJsonPath('orders.data.0.fee_amount', 0);
    }

    public function test_a_failed_attempt_shows_why_and_is_counted_separately(): void
    {
        $order = TenantContext::withoutScoping(function () {
            $o = Order::create([
                'tenant_id' => $this->acme->id,
                'event_id' => $this->gig->id,
                'reference' => 'TKH-FAIL1',
                'buyer_name' => 'Hopeful',
                'buyer_email' => 'hope@example.com',
                'buyer_phone' => '0799888777',
                'subtotal' => 500, 'total' => 500, 'currency' => 'KES',
                'status' => 'failed', 'provider' => 'kopokopo',
            ]);

            Payment::create([
                'order_id' => $o->id, 'provider' => 'kopokopo', 'amount' => 500, 'currency' => 'KES',
                'status' => 'failed', 'failure_reason' => 'DS timeout user cannot be reached',
            ]);

            return $o;
        });

        Sanctum::actingAs($this->organiser);

        $this->getJson('/api/sales?q=0799888777')
            ->assertOk()
            ->assertJsonPath('orders.data.0.status', 'failed')
            ->assertJsonPath('orders.data.0.receipt', null)
            ->assertJsonPath('orders.data.0.failure_reason', 'DS timeout user cannot be reached')
            ->assertJsonPath('totals.failed.orders', 1);

        $this->assertSame('TKH-FAIL1', $order->reference);
    }

    // ── The guest list, also searchable by phone ────────────────────────────

    public function test_the_guest_list_can_be_searched_by_phone(): void
    {
        TenantContext::withoutScoping(fn () => Attendee::create([
            'tenant_id' => $this->acme->id,
            'event_id' => $this->gig->id,
            'first_name' => 'Wanjiru',
            'last_name' => 'Kamau',
            'email' => 'w@example.com',
            'phone' => '+254712345678',
            'status' => 'registered',
        ]));

        Sanctum::actingAs($this->organiser);

        // Typed the way somebody reads it off their own handset.
        $this->getJson("/api/events/{$this->gig->uuid}/attendees?search=0712345678")
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.first_name', 'Wanjiru');
    }

    // ── The helper ──────────────────────────────────────────────────────────

    public function test_the_needle_is_the_last_nine_digits_or_nothing(): void
    {
        $this->assertSame('712345678', PhoneSearch::needle('+254 712 345 678'));
        $this->assertSame('712345678', PhoneSearch::needle('0712345678'));
        $this->assertSame('712345678', PhoneSearch::needle('712345678'));
        // Too short to be worth matching on.
        $this->assertNull(PhoneSearch::needle('07'));
        $this->assertNull(PhoneSearch::needle('Benjamin'));
        $this->assertNull(PhoneSearch::needle(null));
        // A reference with digits in it is not a phone number.
        $this->assertNull(PhoneSearch::needle('TKH-26'));
    }
}
