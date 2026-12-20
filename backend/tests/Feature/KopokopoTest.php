<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\IntegrationCredential;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketTier;
use App\Models\User;
use App\Models\WalletEntry;
use App\Services\OrderService;
use App\Services\Payments\KopokopoGateway;
use App\Services\Payments\PaymentMethods;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KopokopoTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected Event $event;

    protected TicketTier $tier;

    protected const API_KEY = 'test-api-key';

    protected const REQUEST_ID = '247b1bd8-f5a0-4b71-a898-f62f67b8ae1c';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.kopokopo.client_id' => null,
            'services.kopokopo.client_secret' => null,
            'services.kopokopo.api_key' => null,
            'services.kopokopo.till_number' => null,
            'services.kopokopo.sandbox' => true,
        ]);

        TenantContext::withoutScoping(function () {
            $this->tenant = Tenant::create(['organization_name' => 'Acme', 'slug' => 'acme', 'email' => 'a@acme.com']);

            $this->event = Event::create([
                'tenant_id' => $this->tenant->id, 'title' => 'Summit', 'slug' => 'summit',
                'start_date' => now()->addWeek(), 'status' => 'published', 'is_public' => true,
            ]);

            $this->tier = TicketTier::create([
                'event_id' => $this->event->id, 'name' => 'General',
                'price' => 1000, 'capacity' => 10, 'is_active' => true,
            ]);
        });
    }

    /** Credentials for the tenant, plus the admin switch, unless told otherwise. */
    protected function enableKopokopo(bool $on = true): void
    {
        TenantContext::withoutScoping(function () use ($on) {
            IntegrationCredential::updateOrCreate(
                ['tenant_id' => $this->tenant->id, 'provider' => 'kopokopo'],
                [
                    'credentials' => [
                        'client_id' => 'id', 'client_secret' => 'secret',
                        'api_key' => self::API_KEY, 'till_number' => 'K123456',
                    ],
                    'is_active' => true, 'is_sandbox' => true,
                ]
            );

            $this->tenant->update(['settings' => ['payments' => ['kopokopo' => $on]]]);
            $this->tenant->refresh();
        });
    }

    protected function order(): Order
    {
        return TenantContext::withoutScoping(fn () => app(OrderService::class)->createPendingOrder(
            $this->event,
            [['ticket_tier_id' => $this->tier->id, 'quantity' => 1]],
            ['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'phone' => '0712345678']
        ));
    }

    protected function resultPayload(string $status = 'Success', ?string $reference = null): array
    {
        return [
            'data' => [
                'id' => self::REQUEST_ID,
                'type' => 'incoming_payment',
                'attributes' => [
                    'status' => $status,
                    'event' => [
                        'type' => 'Incoming Payment Request',
                        'resource' => $status === 'Success' ? [
                            'reference' => 'OJJ1MPU40Z',
                            'amount' => '1000.0',
                            'currency' => 'KES',
                            'sender_phone_number' => '+254712345678',
                            'status' => 'Received',
                        ] : null,
                        'errors' => $status === 'Success' ? null : ['The initiator information is invalid.'],
                    ],
                    'metadata' => ['reference' => $reference],
                ],
            ],
        ];
    }

    protected function postWebhook(array $payload, ?string $key = self::API_KEY): \Illuminate\Testing\TestResponse
    {
        $body = json_encode($payload);

        return $this->call(
            'POST',
            '/api/webhooks/kopokopo',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_KOPOKOPO_SIGNATURE' => hash_hmac('sha256', $body, (string) $key)],
            $body
        );
    }

    public function test_kopokopo_is_only_offered_once_an_admin_switches_it_on(): void
    {
        $this->assertSame([], PaymentMethods::forTenant($this->tenant->id));

        // Credentials alone are not enough — the organiser stays off Kopo Kopo.
        $this->enableKopokopo(false);
        $this->assertFalse(KopokopoGateway::availableFor($this->tenant->id));

        $this->enableKopokopo();
        $this->assertTrue(KopokopoGateway::availableFor($this->tenant->id));
        $this->assertSame(['kopokopo'], PaymentMethods::forTenant($this->tenant->id));
    }

    public function test_checkout_refuses_kopokopo_for_an_organiser_who_is_not_switched_on(): void
    {
        $order = $this->order();

        $this->postJson("/api/public/orders/{$order->reference}/pay/kopokopo", ['phone' => '0712345678'])
            ->assertStatus(422);
    }

    public function test_stk_push_stores_the_payment_request_from_the_location_header(): void
    {
        $this->enableKopokopo();

        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/api/v2/incoming_payments' => Http::response('', 201, [
                'Location' => 'https://sandbox.kopokopo.com/api/v2/incoming_payments/'.self::REQUEST_ID,
            ]),
        ]);

        $order = $this->order();

        $this->postJson("/api/public/orders/{$order->reference}/pay/kopokopo", ['phone' => '0712345678'])
            ->assertOk()
            ->assertJson(['payment_request_id' => self::REQUEST_ID]);

        $order->refresh();
        $this->assertSame('kopokopo', $order->provider);
        $this->assertSame(self::REQUEST_ID, $order->provider_reference);

        // The buyer's number and our own reference reach Kopo Kopo.
        Http::assertSent(function ($request) use ($order) {
            if (! str_contains($request->url(), 'incoming_payments')) {
                return true;
            }

            return $request['till_number'] === 'K123456'
                && $request['subscriber']['phone_number'] === '+254712345678'
                && $request['amount']['value'] === 1000
                && $request['metadata']['reference'] === $order->reference
                && $request['_links']['callback_url'] === route('webhooks.kopokopo');
        });
    }

    public function test_a_signed_result_issues_tickets_only_after_re_reading_the_payment(): void
    {
        $this->enableKopokopo();
        $order = $this->order();
        TenantContext::withoutScoping(fn () => $order->update(['provider' => 'kopokopo', 'provider_reference' => self::REQUEST_ID]));

        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/api/v2/incoming_payments/*' => Http::response($this->resultPayload('Success', $order->reference)),
        ]);

        $this->postWebhook($this->resultPayload('Success', $order->reference))->assertOk();

        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(1, TenantContext::withoutScoping(fn () => Ticket::withoutGlobalScope('tenant')->count()));

        // Marked paid on what Kopo Kopo told us when asked, not on the body.
        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v2/incoming_payments/'.self::REQUEST_ID));
    }

    public function test_a_forged_result_issues_nothing(): void
    {
        $this->enableKopokopo();
        $order = $this->order();
        TenantContext::withoutScoping(fn () => $order->update(['provider' => 'kopokopo', 'provider_reference' => self::REQUEST_ID]));

        Http::fake(['*' => Http::response(['should' => 'never be called'], 500)]);

        $this->postWebhook($this->resultPayload('Success', $order->reference), 'wrong-key')->assertOk();

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(0, TenantContext::withoutScoping(fn () => Ticket::withoutGlobalScope('tenant')->count()));
        Http::assertNothingSent();
    }

    public function test_a_failed_payment_keeps_the_seats_so_the_buyer_can_try_again(): void
    {
        $this->enableKopokopo();
        $order = $this->order();
        TenantContext::withoutScoping(fn () => $order->update(['provider' => 'kopokopo', 'provider_reference' => self::REQUEST_ID]));

        $this->assertSame(1, $this->tier->fresh()->reserved);

        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/api/v2/incoming_payments/*' => Http::response($this->resultPayload('Failed', $order->reference)),
        ]);

        $this->postWebhook($this->resultPayload('Failed', $order->reference))->assertOk();

        $fresh = TenantContext::withoutScoping(fn () => $order->fresh());

        // The sale is not over: an ignored prompt is the commonest failure
        // there is, and the buyer still holds their seats to try again.
        $this->assertSame('pending', $fresh->status);
        $this->assertTrue($fresh->isPayable());
        $this->assertSame(1, $this->tier->fresh()->reserved);
        $this->assertSame(0, $this->tier->fresh()->sold);

        // The reason is kept, and the dead attempt is no longer pollable.
        $this->assertNotNull($fresh->last_failure_reason);
        $this->assertNull($fresh->provider_reference);
        $this->assertSame('failed', TenantContext::withoutScoping(
            fn () => $order->payments()->latest('id')->first()->status
        ));
    }

    public function test_the_seats_are_released_once_the_attempts_run_out(): void
    {
        $this->enableKopokopo();
        $order = $this->order();

        TenantContext::withoutScoping(fn () => $order->update([
            'provider' => 'kopokopo',
            'provider_reference' => self::REQUEST_ID,
            // One prompt short of the limit, so this failure is the last.
            'payment_attempts' => (int) config('tikooh.max_payment_attempts'),
        ]));

        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/api/v2/incoming_payments/*' => Http::response($this->resultPayload('Failed', $order->reference)),
        ]);

        $this->postWebhook($this->resultPayload('Failed', $order->reference))->assertOk();

        $this->assertSame('failed', TenantContext::withoutScoping(fn () => $order->fresh()->status));
        $this->assertSame(0, $this->tier->fresh()->reserved);
        $this->assertSame(0, $this->tier->fresh()->sold);
    }

    public function test_a_sale_into_their_own_till_stays_out_of_the_platform_wallet(): void
    {
        $this->enableKopokopo();

        TenantContext::withoutScoping(function () {
            $order = app(OrderService::class)->createPendingOrder(
                $this->event,
                [['ticket_tier_id' => $this->tier->id, 'quantity' => 1]],
                ['name' => 'Ada', 'email' => 'ada@example.com', 'phone' => '0712345678']
            );

            app(OrderService::class)->markPaid($order, 'kopokopo', ['receipt' => 'OJJ1MPU40Z']);

            // The buyer paid the organiser, not the platform: nothing to hold,
            // and no fee to take from money that never arrived.
            $this->assertSame(0, WalletEntry::withoutGlobalScope('tenant')->where('order_id', $order->id)->count());
            // The ticket is still issued, and the payment still recorded.
            $this->assertSame('paid', $order->fresh()->status);
            $this->assertSame(1, Ticket::withoutGlobalScope('tenant')->count());
        });
    }

    public function test_a_sale_through_the_platform_application_is_credited_as_usual(): void
    {
        // No tenant credentials — this organiser rides the platform's till.
        config([
            'services.kopokopo.client_id' => 'platform-id',
            'services.kopokopo.client_secret' => 'platform-secret',
            'services.kopokopo.api_key' => self::API_KEY,
            'services.kopokopo.till_number' => 'K000111',
        ]);

        TenantContext::withoutScoping(function () {
            $this->tenant->update(['settings' => ['payments' => ['kopokopo' => true]], 'platform_fee_percent' => 10]);

            $this->assertTrue(KopokopoGateway::availableFor($this->tenant->id));

            $order = app(OrderService::class)->createPendingOrder(
                $this->event,
                [['ticket_tier_id' => $this->tier->id, 'quantity' => 1]],
                ['name' => 'Ada', 'email' => 'ada@example.com', 'phone' => '0712345678']
            );

            app(OrderService::class)->markPaid($order, 'kopokopo', ['receipt' => 'OJJ1MPU40Z']);

            $entries = WalletEntry::withoutGlobalScope('tenant')->where('order_id', $order->id)->pluck('amount', 'type');
            $this->assertSame(1000.0, (float) $entries[WalletEntry::SALE]);
            $this->assertSame(-100.0, (float) $entries[WalletEntry::PLATFORM_FEE]);
        });
    }

    public function test_an_admin_can_switch_kopokopo_on_and_store_the_till_credentials(): void
    {
        $admin = TenantContext::withoutScoping(fn () => User::create([
            'name' => 'Root', 'email' => 'root@tikooh.com', 'password' => bcrypt('secret'),
            'role' => 'super_admin', 'is_active' => true,
        ]));

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/admin/organisers/{$this->tenant->id}/payments", [
                'enabled' => true,
                'sandbox' => true,
                'till_number' => 'K999000',
                'client_id' => 'cid',
                'client_secret' => 'csecret',
                'api_key' => 'akey',
            ])
            ->assertOk()
            ->assertJsonPath('kopokopo.enabled', true)
            ->assertJsonPath('kopokopo.configured', true)
            ->assertJsonPath('kopokopo.till_number', 'K999000')
            ->assertJsonPath('kopokopo.source', 'own')
            // Never echoed back to the browser.
            ->assertJsonMissing(['client_secret' => 'csecret']);

        $row = TenantContext::withoutScoping(fn () => IntegrationCredential::where('tenant_id', $this->tenant->id)
            ->where('provider', 'kopokopo')->firstOrFail());

        $this->assertSame('csecret', $row->get('client_secret'));
        // Encrypted at rest: the raw column is not the plain secret.
        $this->assertStringNotContainsString('csecret', (string) $row->getRawOriginal('credentials'));
    }

    public function test_an_organiser_cannot_change_their_own_payment_rail(): void
    {
        $organiser = TenantContext::withoutScoping(fn () => User::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Owner', 'email' => 'owner@acme.com',
            'password' => bcrypt('secret'), 'role' => 'organizer', 'is_active' => true,
        ]));

        $this->actingAs($organiser, 'sanctum')
            ->putJson("/api/admin/organisers/{$this->tenant->id}/payments", ['enabled' => true])
            ->assertStatus(403);
    }
}
