<?php

namespace Tests\Feature;

use App\Mail\AccountMail;
use App\Models\MessageLog;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Who can sign in to an organiser account, and who can change that. */
class TeamTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $acme;

    protected Tenant $globex;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::withoutScoping(function () {
            $this->acme = Tenant::create(['organization_name' => 'Acme', 'slug' => 'acme', 'email' => 'acme@x.com']);
            $this->globex = Tenant::create(['organization_name' => 'Globex', 'slug' => 'globex', 'email' => 'globex@x.com']);
        });

        $this->owner = User::create(['tenant_id' => $this->acme->id, 'name' => 'Owner', 'email' => 'owner@acme.com', 'password' => 'password123', 'role' => User::ROLE_ORGANIZER]);
    }

    protected function admin(): User
    {
        return User::create(['name' => 'Ops', 'email' => 'ops@x.com', 'password' => 'password123', 'role' => User::ROLE_SUPER_ADMIN]);
    }

    public function test_organiser_adds_door_staff_with_a_password_who_can_then_sign_in(): void
    {
        Sanctum::actingAs($this->owner);

        $this->postJson('/api/team', ['name' => 'Usher', 'email' => 'Usher@Acme.com', 'role' => 'staff', 'password' => 'gate-pass-1'])
            ->assertCreated()->assertJsonPath('role', 'staff')->assertJsonPath('pending', false);

        $res = $this->postJson('/api/auth/login', ['email' => 'usher@acme.com', 'password' => 'gate-pass-1'])->assertOk();
        $this->assertNotContains('tenant:manage', $res->json('user.abilities'));
        $this->assertSame($this->acme->uuid, $res->json('user.tenant.uuid'));
    }

    public function test_door_staff_cannot_reach_money_or_the_team(): void
    {
        $usher = User::create(['tenant_id' => $this->acme->id, 'name' => 'U', 'email' => 'u@acme.com', 'password' => 'password123', 'role' => User::ROLE_STAFF]);
        Sanctum::actingAs($usher);

        $this->getJson('/api/team')->assertForbidden();
        $this->postJson('/api/team', ['name' => 'X', 'email' => 'x@acme.com', 'role' => 'organizer', 'password' => 'password123'])->assertForbidden();
        $this->getJson('/api/wallet')->assertForbidden();
    }

    public function test_invite_without_password_emails_a_link_that_sets_it(): void
    {
        Mail::fake();
        Sanctum::actingAs($this->owner);

        $this->postJson('/api/team', ['name' => 'Co', 'email' => 'co@acme.com', 'role' => 'organizer'])
            ->assertCreated()->assertJsonPath('pending', true);

        $url = null;
        Mail::assertSent(AccountMail::class, function (AccountMail $m) use (&$url) {
            $url = $m->url;

            return $m->kind === 'invite' && $m->hasTo('co@acme.com');
        });
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('1', $q['invite']);

        // Not signed in: the person following the link.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth/login', ['email' => 'co@acme.com', 'password' => 'whatever1'])
            ->assertStatus(422)->assertJsonFragment(['email' => ["This account doesn't have a password yet. Use the link we emailed you, or tap \"Forgot password?\" to get a new one."]]);

        $this->postJson('/api/auth/reset-password', ['email' => 'co@acme.com', 'token' => $q['token'], 'invite' => true, 'password' => 'my-own-pass', 'password_confirmation' => 'my-own-pass'])
            ->assertOk();
        $this->postJson('/api/auth/login', ['email' => 'co@acme.com', 'password' => 'my-own-pass'])->assertOk();

        // A link works once.
        $this->postJson('/api/auth/reset-password', ['email' => 'co@acme.com', 'token' => $q['token'], 'invite' => true, 'password' => 'again-pass', 'password_confirmation' => 'again-pass'])
            ->assertStatus(422);
    }

    public function test_organiser_cannot_touch_another_organisers_people(): void
    {
        $theirs = User::create(['tenant_id' => $this->globex->id, 'name' => 'G', 'email' => 'g@globex.com', 'password' => 'password123', 'role' => User::ROLE_ORGANIZER]);
        Sanctum::actingAs($this->owner);

        $this->putJson("/api/team/{$theirs->id}", ['is_active' => false])->assertNotFound();
        $this->postJson("/api/team/{$theirs->id}/password", ['password' => 'hijacked1'])->assertNotFound();
        $this->assertTrue(Hash::check('password123', $theirs->fresh()->password));
        $this->assertCount(1, $this->getJson('/api/team')->assertOk()->json('data'));
    }

    public function test_the_last_organiser_cannot_be_removed_or_remove_themselves(): void
    {
        Sanctum::actingAs($this->owner);
        $this->putJson("/api/team/{$this->owner->id}", ['is_active' => false])->assertStatus(422);

        Sanctum::actingAs($this->admin());
        $this->putJson("/api/admin/team/{$this->owner->id}", ['role' => 'staff'])->assertStatus(422);
        $this->putJson("/api/admin/team/{$this->owner->id}", ['is_active' => false])->assertStatus(422);
        $this->assertTrue($this->owner->fresh()->is_active);
    }

    public function test_deactivated_member_is_signed_out_and_cannot_sign_in(): void
    {
        $usher = User::create(['tenant_id' => $this->acme->id, 'name' => 'U', 'email' => 'u@acme.com', 'password' => 'password123', 'role' => User::ROLE_STAFF]);
        $usher->createToken('web');
        Sanctum::actingAs($this->owner);

        $this->putJson("/api/team/{$usher->id}", ['is_active' => false])->assertOk()->assertJsonPath('is_active', false);
        $this->assertSame(0, $usher->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth/login', ['email' => 'u@acme.com', 'password' => 'password123'])->assertStatus(422);
    }

    public function test_admin_adds_an_organiser_login_to_an_account_with_nobody(): void
    {
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/admin/organisers?filter=no_users')->assertOk()->assertJsonPath('data.0.organization_name', 'Globex');

        $this->postJson("/api/admin/organisers/{$this->globex->id}/team", ['name' => 'Gina', 'email' => 'gina@globex.com', 'role' => 'organizer', 'password' => 'globex-pass'])
            ->assertCreated();

        $this->assertSame(0, count($this->getJson('/api/admin/organisers?filter=no_users')->json('data')));
        $this->assertSame('gina@globex.com', $this->getJson("/api/admin/organisers/{$this->globex->id}")->json('team.0.email'));
        // Logged on the organiser's account, so it shows in their activity.
        $this->assertSame('team_member_added', $this->getJson("/api/admin/organisers/{$this->globex->id}")->json('activity.0.action'));
    }

    public function test_admin_cannot_use_team_endpoints_on_platform_admins(): void
    {
        $other = User::create(['name' => 'Other ops', 'email' => 'ops2@x.com', 'password' => 'password123', 'role' => User::ROLE_SUPER_ADMIN]);
        Sanctum::actingAs($this->admin());

        $this->postJson("/api/admin/team/{$other->id}/password", ['password' => 'changed12'])->assertNotFound();
        $this->putJson("/api/admin/team/{$other->id}", ['role' => 'staff'])->assertNotFound();
    }

    public function test_forgot_password_does_not_reveal_accounts_and_keeps_the_link_out_of_the_log(): void
    {
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@x.com'])->assertOk()->json('message');
        $known = $this->postJson('/api/auth/forgot-password', ['email' => 'owner@acme.com'])->assertOk()->json('message');
        $this->assertSame(str_replace('nobody@x.com', 'owner@acme.com', $unknown), $known);

        $log = MessageLog::where('type', 'account')->where('to', 'owner@acme.com')->firstOrFail();
        $this->assertStringNotContainsString('token=', (string) $log->body);
        $this->assertSame($this->acme->id, $log->tenant_id);
    }
}
