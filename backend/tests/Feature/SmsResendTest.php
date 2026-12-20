<?php

namespace Tests\Feature;

use App\Models\MessageLog;
use App\Models\Suppression;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Sms\ResendFailed;
use App\Support\SmsFailure;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Resending SMS that failed.
 *
 * The case this was built for: the SMS account runs out of credit part-way
 * through an evening and every ticket confirmation after that point is dropped.
 * Topping up does not resend them, so they have to be sent again — exactly once
 * each, and never to somebody who might already have got the message.
 */
class SmsResendTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $acme;

    protected User $admin;

    /** Whether the faked provider accepts what we hand it this run. */
    protected bool $providerAccepts = true;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.sms.provider' => 'advanta',
            'services.advanta' => [
                'api_key' => 'k',
                'partner_id' => 'p',
                'shortcode' => 'TIKOOH',
                'endpoint' => 'https://quicksms.advantasms.com/api/services/sendmessage/',
            ],
        ]);

        TenantContext::withoutScoping(function () {
            $this->acme = Tenant::create(['organization_name' => 'Acme Live', 'slug' => 'acme', 'email' => 'a@acme.com']);
            $this->admin = User::create(['tenant_id' => null, 'name' => 'Ops', 'email' => 'ops@tikooh.com', 'password' => bcrypt('x'), 'role' => 'super_admin']);
        });

        $this->acceptEverySend();
    }

    /**
     * Advanta, faked once for the whole case.
     *
     * Repeated Http::fake() calls stack and the first match wins, so a test
     * that wants a refusal flips the flag rather than re-faking.
     */
    protected function acceptEverySend(): void
    {
        Http::fake([
            'quicksms.advantasms.com/*' => fn ($request) => Http::response(['responses' => [
                $this->providerAccepts
                    ? ['response-code' => 200, 'response-description' => 'Success', 'mobile' => $request['mobile'], 'messageid' => 'MSG'.$request['mobile']]
                    : ['response-code' => 1002, 'response-description' => 'Low bulk credits', 'mobile' => $request['mobile']],
            ]]),
        ]);
    }

    protected function failure(string $error, array $overrides = []): MessageLog
    {
        return TenantContext::withoutScoping(fn () => MessageLog::create($overrides + [
            'tenant_id' => $this->acme->id,
            'channel' => 'sms',
            'type' => 'ticket_confirmation',
            'to' => '254712345678',
            'body' => 'Your ticket for Park & Chill is confirmed.',
            'status' => 'failed',
            'error' => $error,
            'provider' => 'advanta',
            'created_at' => now(),
        ]));
    }

    protected function resend(): ResendFailed
    {
        return app(ResendFailed::class);
    }

    protected function since(): Carbon
    {
        return now()->subDay();
    }

    // ── What may be resent ──────────────────────────────────────────────────

    public function test_a_message_dropped_for_want_of_credit_goes_out_again(): void
    {
        $dropped = $this->failure('Low bulk credits');

        $result = $this->resend()->run($this->since(), autoOnly: true);

        $this->assertSame(1, $result['candidates']);
        $this->assertSame(1, $result['sent']);

        Http::assertSentCount(1);

        // The original is marked so it can never be resent a second time,
        // and the new row points back at it.
        $this->assertNotNull($dropped->fresh()->resent_at);

        $retry = TenantContext::withoutScoping(fn () => MessageLog::where('retry_of_id', $dropped->id)->first());
        $this->assertNotNull($retry);
        $this->assertSame('sent', $retry->status);
        $this->assertSame('254712345678', $retry->to);
        $this->assertSame('ticket_confirmation', $retry->type);
    }

    public function test_the_same_failure_is_never_sent_twice(): void
    {
        $this->failure('Low bulk credits');

        $this->assertSame(1, $this->resend()->run($this->since(), autoOnly: true)['sent']);

        // Second run, same window: nothing left to do.
        $again = $this->resend()->run($this->since(), autoOnly: true);

        $this->assertSame(0, $again['candidates']);
        Http::assertSentCount(1);
    }

    public function test_a_retry_that_fails_again_is_not_itself_retried(): void
    {
        $this->providerAccepts = false;

        $this->failure('Low bulk credits');

        $first = $this->resend()->run($this->since(), autoOnly: true);
        $this->assertSame(1, $first['failed']);

        // The retry row is itself a failure for want of credit — the very thing
        // this sweep picks up — but it carries retry_of_id, so it is passed
        // over: one extra go per message, never a loop.
        $retry = TenantContext::withoutScoping(fn () => MessageLog::whereNotNull('retry_of_id')->first());
        $this->assertNotNull($retry, 'the retry row should be linked to the failure it replaces');
        $this->assertSame('failed', $retry->status);
        $this->assertNull($retry->resent_at);

        $second = $this->resend()->run($this->since(), autoOnly: true);
        $this->assertSame(0, $second['candidates']);
        Http::assertSentCount(1);
    }

    public function test_an_opted_out_recipient_is_never_texted_again(): void
    {
        $this->failure('Recipient opted out');

        $result = $this->resend()->run($this->since(), autoOnly: false);

        $this->assertSame(1, $result['candidates']);
        $this->assertSame(0, $result['sent']);
        $this->assertSame(1, $result['skipped']);
        Http::assertNothingSent();
    }

    public function test_a_number_that_cannot_be_texted_is_left_alone(): void
    {
        $this->failure('Invalid mobile number');

        $this->assertSame(0, $this->resend()->run($this->since(), autoOnly: false)['sent']);
        Http::assertNothingSent();
    }

    public function test_a_timed_out_send_waits_for_a_person_to_decide(): void
    {
        $this->failure('Delivery failed');

        // Unattended: left alone, because it may already have arrived.
        $auto = $this->resend()->run($this->since(), autoOnly: true);
        $this->assertSame(1, $auto['skipped']);
        $this->assertSame(0, $auto['sent']);
        Http::assertNothingSent();

        // An admin who ticks the box gets it sent.
        $manual = $this->resend()->run($this->since(), autoOnly: false);
        $this->assertSame(1, $manual['sent']);
        Http::assertSentCount(1);
    }

    public function test_an_opt_out_recorded_after_the_failure_still_blocks_the_resend(): void
    {
        $this->failure('Low bulk credits');
        Suppression::create(['tenant_id' => $this->acme->id, 'channel' => 'sms', 'destination' => '254712345678', 'reason' => 'stop']);

        $result = $this->resend()->run($this->since(), autoOnly: true);

        // We tried, the client refused: nothing reached the provider.
        $this->assertSame(0, $result['sent']);
        Http::assertNothingSent();
    }

    public function test_failures_outside_the_window_are_not_touched(): void
    {
        $this->failure('Low bulk credits', ['created_at' => now()->subDays(4)]);

        $this->assertSame(0, $this->resend()->run(now()->startOfDay())['candidates']);
        Http::assertNothingSent();
    }

    public function test_emails_and_successful_sms_are_never_picked_up(): void
    {
        $this->failure('Low bulk credits', ['channel' => 'email', 'status' => 'failed']);
        $this->failure('', ['status' => 'sent', 'error' => null]);

        $this->assertSame(0, $this->resend()->run($this->since(), autoOnly: false)['candidates']);
        Http::assertNothingSent();
    }

    public function test_the_run_is_capped_however_many_have_piled_up(): void
    {
        foreach (range(1, 5) as $i) {
            $this->failure('Low bulk credits', ['to' => '25471234567'.$i]);
        }

        $result = $this->resend()->run($this->since(), autoOnly: true, limit: 2);

        $this->assertSame(2, $result['candidates']);
        $this->assertSame(2, $result['sent']);
        Http::assertSentCount(2);
    }

    // ── The preview the button is built on ──────────────────────────────────

    public function test_the_preview_groups_what_is_waiting_by_cause(): void
    {
        $this->failure('Low bulk credits');
        $this->failure('Low bulk credits', ['to' => '254712345679']);
        $this->failure('Invalid mobile number', ['to' => '254700000000']);
        $this->failure('Delivery failed', ['to' => '254711111111']);

        $pending = $this->resend()->pending($this->since());

        $this->assertSame(4, $pending['total']);
        // Everything but the bad number.
        $this->assertSame(3, $pending['resendable']);
        // Only the two credit failures are safe without asking.
        $this->assertSame(2, $pending['auto']);
        $this->assertSame('SMS account had no credit', $pending['reasons'][0]['label']);
        $this->assertSame(2, $pending['reasons'][0]['count']);
    }

    // ── The admin screen ────────────────────────────────────────────────────

    public function test_an_admin_sees_what_is_waiting_and_can_send_it(): void
    {
        $this->failure('Low bulk credits');
        $this->failure('Invalid mobile number', ['to' => '254700000000']);

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/messages/failed-sms')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('auto', 1)
            ->assertJsonPath('resendable', 1);

        $this->postJson('/api/admin/messages/resend-failed-sms')
            ->assertOk()
            ->assertJsonPath('sent', 1)
            ->assertJsonPath('skipped', 1);

        Http::assertSentCount(1);

        // Texting real people leaves a trace.
        $this->assertDatabaseHas('activity_logs', ['action' => 'sms.resend_failed']);
    }

    public function test_an_organiser_cannot_resend_the_platforms_sms(): void
    {
        $organiser = TenantContext::withoutScoping(fn () => User::create([
            'tenant_id' => $this->acme->id, 'name' => 'Org', 'email' => 'o@acme.com', 'password' => bcrypt('x'), 'role' => 'organiser',
        ]));

        $this->failure('Low bulk credits');

        Sanctum::actingAs($organiser);

        $this->getJson('/api/admin/messages/failed-sms')->assertForbidden();
        $this->postJson('/api/admin/messages/resend-failed-sms')->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_the_admin_can_reach_back_a_few_days_but_no_further(): void
    {
        $this->failure('Low bulk credits', ['created_at' => now()->subDays(2)]);

        Sanctum::actingAs($this->admin);

        // Today only: yesterday's failure is out of scope.
        $this->postJson('/api/admin/messages/resend-failed-sms')->assertOk()->assertJsonPath('candidates', 0);

        $this->postJson('/api/admin/messages/resend-failed-sms', ['days' => 3])->assertOk()->assertJsonPath('sent', 1);

        // A fortnight is not on offer.
        $this->postJson('/api/admin/messages/resend-failed-sms', ['days' => 14])->assertStatus(422);
    }

    // ── The classifier ──────────────────────────────────────────────────────

    #[DataProvider('errors')]
    public function test_provider_wording_maps_to_a_decision(?string $error, string $class, bool $auto, bool $resendable): void
    {
        $verdict = SmsFailure::classify($error);

        $this->assertSame($class, $verdict['class'], 'classifying: '.var_export($error, true));
        $this->assertSame($auto, $verdict['auto']);
        $this->assertSame($resendable, $verdict['resendable']);
    }

    public static function errors(): array
    {
        return [
            // Advanta
            'low credit' => ['Low bulk credits', SmsFailure::NO_CREDIT, true, true],
            'bad number' => ['Invalid mobile number', SmsFailure::PERMANENT, false, false],
            'network' => ['Network not allowed', SmsFailure::PERMANENT, false, false],
            'advanta retry' => ['Internal Error. Try again', SmsFailure::REJECTED, true, true],
            // Africa's Talking
            'at balance' => ['InsufficientBalance', SmsFailure::NO_CREDIT, true, true],
            'at blacklist' => ['UserInBlacklist', SmsFailure::PERMANENT, false, false],
            'at bad number' => ['InvalidPhoneNumber', SmsFailure::PERMANENT, false, false],
            // Ours
            'opted out' => ['Recipient opted out', SmsFailure::PERMANENT, false, false],
            'timeout' => ['Delivery failed', SmsFailure::UNKNOWN, false, true],
            'nothing recorded' => [null, SmsFailure::UNKNOWN, false, true],
        ];
    }
}
