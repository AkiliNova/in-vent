<?php

namespace Tests\Feature;

use App\Mail\OrganiserRecap;
use App\Models\Event;
use App\Models\OrganiserFeedback;
use App\Models\Tenant;
use App\Models\TicketTier;
use App\Models\User;
use App\Services\OrderService;
use App\Support\EventRecap;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The post-event email to organisers: their numbers, and the one question the
 * platform had never asked the people paying it 10%.
 */
class OrganiserRecapTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected Event $event;

    protected TicketTier $tier;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tikooh.platform_fee_percent' => 10]);

        TenantContext::withoutScoping(function () {
            $this->tenant = Tenant::create([
                'organization_name' => 'Acme Events', 'slug' => 'acme',
                'email' => 'promoter@acme.com', 'contact_person' => 'Ada Lovelace',
            ]);

            $this->event = Event::create([
                'tenant_id' => $this->tenant->id, 'title' => 'Summit', 'slug' => 'summit',
                'start_date' => now()->subDays(2), 'end_date' => now()->subDays(2)->addHours(6),
                'status' => 'ended', 'is_public' => true,
            ]);

            $this->tier = TicketTier::create([
                'event_id' => $this->event->id, 'name' => 'General',
                'price' => 1000, 'capacity' => 10, 'is_active' => true,
            ]);
        });
    }

    protected function sell(int $quantity = 2): void
    {
        TenantContext::withoutScoping(function () use ($quantity) {
            $orders = app(OrderService::class);
            $order = $orders->createPendingOrder(
                $this->event,
                [['ticket_tier_id' => $this->tier->id, 'quantity' => $quantity]],
                ['name' => 'Buyer One', 'email' => 'buyer@example.com', 'phone' => '0712345678'],
            );
            $orders->markPaid($order, 'mpesa', ['receipt' => 'ABC123']);
        });
    }

    public function test_the_organiser_gets_their_numbers_once_the_event_is_over(): void
    {
        Mail::fake();
        $this->sell(2);

        Artisan::call('tikooh:organiser-recap');

        Mail::assertSent(OrganiserRecap::class, function ($mail) {
            return $mail->hasTo('promoter@acme.com')
                && $mail->recap['tickets'] === 2
                // KES 2,000 collected, 10% to the platform, the rest theirs.
                && (float) $mail->recap['gross'] === 2000.0
                && (float) $mail->recap['fees'] === 200.0
                && (float) $mail->recap['net'] === 1800.0;
        });

        // Asked once, and the row records that we asked. (The buyer's ticket
        // confirmation is also in the fake, so count this mailable alone.)
        Artisan::call('tikooh:organiser-recap');
        Mail::assertSent(OrganiserRecap::class, 1);

        $row = TenantContext::withoutScoping(fn () => OrganiserFeedback::withoutGlobalScope('tenant')->firstOrFail());
        $this->assertNotNull($row->asked_at);
        $this->assertNull($row->score);
        $this->assertSame(2, $row->snapshot['tickets']);
    }

    public function test_an_event_that_is_still_to_come_is_left_alone(): void
    {
        Mail::fake();

        TenantContext::withoutScoping(fn () => $this->event->update([
            'start_date' => now()->addWeek(), 'end_date' => now()->addWeek()->addHours(4), 'status' => 'published',
        ]));

        Artisan::call('tikooh:organiser-recap');

        Mail::assertNothingSent();
    }

    public function test_imported_history_does_not_trigger_a_year_of_back_dated_emails(): void
    {
        Mail::fake();

        TenantContext::withoutScoping(fn () => $this->event->update(['legacy_id' => 'firestore-abc']));

        Artisan::call('tikooh:organiser-recap');

        Mail::assertNothingSent();
    }

    public function test_the_email_tells_a_quiet_organiser_something_useful_instead_of_a_row_of_zeros(): void
    {
        $feedback = TenantContext::withoutScoping(fn () => OrganiserFeedback::create([
            'tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'asked_at' => now(),
        ]));

        $recap = EventRecap::for($this->event);
        $html = TenantContext::withoutScoping(
            fn () => (new OrganiserRecap($feedback->load('tenant', 'event'), $recap))->render()
        );

        $this->assertSame(0, $recap['tickets']);
        $this->assertStringContainsString("didn't sell any tickets", $html);
        $this->assertStringContainsString('Set up another event', $html);
        // No point showing a wallet figure of nothing.
        $this->assertStringNotContainsString('Yours from this event', $html);
    }

    public function test_the_email_names_the_money_left_on_the_table(): void
    {
        $this->sell(2);

        // One buyer gave up at the prompt: a third of the demand for this event.
        TenantContext::withoutScoping(function () {
            $orders = app(OrderService::class);
            $lost = $orders->createPendingOrder(
                $this->event,
                [['ticket_tier_id' => $this->tier->id, 'quantity' => 1]],
                ['name' => 'Gone Away', 'email' => 'gone@example.com', 'phone' => '0700000000'],
            );
            $lost->update(['provider' => 'mpesa', 'payment_attempts' => (int) config('tikooh.max_payment_attempts')]);
            $orders->recordAttemptFailure($lost, 'mpesa', ['failure_reason' => 'No response from user.']);
        });

        $feedback = TenantContext::withoutScoping(fn () => OrganiserFeedback::create([
            'tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'asked_at' => now(),
        ]));

        $recap = EventRecap::for($this->event);
        $html = TenantContext::withoutScoping(
            fn () => (new OrganiserRecap($feedback->load('tenant', 'event'), $recap))->render()
        );

        $this->assertSame(50.0, $recap['conversion'], 'one paid order, one lost');
        $this->assertSame(1000.0, $recap['lost_value']);
        $this->assertStringContainsString('KES 1,000 of tickets were started and never paid for', $html);
    }

    public function test_one_tap_records_the_score_and_the_comment_box_follows(): void
    {
        $feedback = TenantContext::withoutScoping(fn () => OrganiserFeedback::create([
            'tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'asked_at' => now(),
        ]));

        $url = OrganiserRecap::scoreUrl($feedback, 5);
        $path = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);

        $this->get($path)->assertOk()->assertSee('5 out of 5');

        $row = TenantContext::withoutScoping(fn () => $feedback->fresh());
        $this->assertSame(5, $row->score);
        $this->assertNotNull($row->answered_at);
        $this->assertSame('promoter', $row->sentiment());

        $this->post($path, ['comment' => 'The scanner saved us at the gate.'])->assertOk()->assertSee('Got it');

        $this->assertSame(
            'The scanner saved us at the gate.',
            TenantContext::withoutScoping(fn () => $feedback->fresh()->comment),
        );
    }

    public function test_an_unhappy_organiser_reaches_a_human_the_same_day(): void
    {
        config(['services.telegram.bot_token' => 'tok', 'services.telegram.chat_id' => '-100']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $feedback = TenantContext::withoutScoping(fn () => OrganiserFeedback::create([
            'tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'asked_at' => now(),
        ]));

        $url = OrganiserRecap::scoreUrl($feedback, 2);
        $this->get(parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY))->assertOk();

        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.telegram.org')
            && str_contains($r['text'], 'rated Tikooh 2/5')
            && str_contains($r['text'], 'Acme Events'));
    }

    public function test_a_tampered_score_link_is_refused(): void
    {
        $feedback = TenantContext::withoutScoping(fn () => OrganiserFeedback::create([
            'tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'asked_at' => now(),
        ]));

        $url = OrganiserRecap::scoreUrl($feedback, 5);
        $tampered = str_replace('/5?', '/1?', parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY));

        $this->get($tampered)->assertForbidden();
        $this->assertNull(TenantContext::withoutScoping(fn () => $feedback->fresh()->score));
    }

    public function test_the_admin_sees_every_verdict_with_an_average(): void
    {
        TenantContext::withoutScoping(function () {
            $other = Tenant::create(['organization_name' => 'Globex', 'slug' => 'globex', 'email' => 'g@globex.com']);
            $event = Event::create([
                'tenant_id' => $other->id, 'title' => 'Expo', 'slug' => 'expo',
                'start_date' => now()->subWeek(), 'status' => 'ended',
            ]);

            OrganiserFeedback::create([
                'tenant_id' => $this->tenant->id, 'event_id' => $this->event->id,
                'score' => 5, 'comment' => 'Loved it', 'asked_at' => now(), 'answered_at' => now(),
            ]);
            OrganiserFeedback::create([
                'tenant_id' => $other->id, 'event_id' => $event->id,
                'score' => 2, 'asked_at' => now(), 'answered_at' => now(),
            ]);

            Sanctum::actingAs(User::create([
                'name' => 'Ops', 'email' => 'ops@tikooh.com', 'password' => 'password123',
                'role' => User::ROLE_SUPER_ADMIN,
            ]));
        });

        $body = $this->getJson('/api/admin/organiser-feedback')->assertOk()->json();

        $this->assertSame(2, $body['summary']['answered']);
        $this->assertEquals(3.5, $body['summary']['average']);
        $this->assertSame(1, $body['summary']['promoters']);
        $this->assertSame(1, $body['summary']['detractors']);
        $this->assertCount(2, $body['feedback']['data']);
        $this->assertContains('Acme Events', array_column($body['feedback']['data'], 'organiser'));
    }

    public function test_organisers_cannot_read_everyone_elses_feedback(): void
    {
        Sanctum::actingAs(TenantContext::withoutScoping(fn () => User::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Org', 'email' => 'org@acme.com',
            'password' => 'password123', 'role' => User::ROLE_ORGANIZER,
        ])));

        $this->getJson('/api/admin/organiser-feedback')->assertForbidden();
    }
}
