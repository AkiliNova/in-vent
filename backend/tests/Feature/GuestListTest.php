<?php

namespace Tests\Feature;

use App\Models\Attendee;
use App\Models\Badge;
use App\Models\Event;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The guest list eager-loads each attendee's latest badge. That relation is a
 * latestOfMany, so Eloquent self-joins a derived table carrying the same
 * attendee_id column: an unqualified column list there is ambiguous on MySQL
 * and the whole page 500s, while SQLite accepts it happily. These tests pin
 * the qualification so a driver difference cannot hide the breakage again.
 */
class GuestListTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected Event $event;

    protected Attendee $attendee;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::withoutScoping(function () {
            $tenant = Tenant::create([
                'organization_name' => 'Acme', 'slug' => 'acme', 'email' => 'acme@example.com',
            ]);

            $this->owner = User::create([
                'tenant_id' => $tenant->id, 'name' => 'Ada', 'email' => 'ada@acme.com',
                'password' => 'password123', 'role' => User::ROLE_ORGANIZER,
            ]);

            $this->event = Event::create([
                'tenant_id' => $tenant->id, 'title' => 'Summit', 'slug' => 'summit',
                'start_date' => now()->addWeek(), 'status' => 'published',
            ]);

            $this->attendee = Attendee::create([
                'tenant_id' => $tenant->id, 'event_id' => $this->event->id,
                'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => 'grace@example.com',
                'status' => 'registered', 'registered_at' => now(),
            ]);

            // Two badges, so latestOfMany actually has something to pick between.
            foreach (['printed', 'pending'] as $status) {
                Badge::create([
                    'event_id' => $this->event->id, 'attendee_id' => $this->attendee->id,
                    'status' => $status, 'qr_payload' => 'QR-'.$status,
                ]);
            }
        });
    }

    public function test_the_guest_list_loads_with_each_guests_latest_badge(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson("/api/events/{$this->event->uuid}/attendees")
            ->assertOk();

        $row = $response->json('data.0');

        $this->assertSame('grace@example.com', $row['email']);
        // The newest badge, not the first one.
        $this->assertSame('pending', $row['badge']['status']);
        $this->assertSame($this->attendee->id, $row['badge']['attendee_id']);
    }

    public function test_the_badge_columns_are_table_qualified(): void
    {
        DB::enableQueryLog();

        $this->actingAs($this->owner)
            ->getJson("/api/events/{$this->event->uuid}/attendees")
            ->assertOk();

        // Strip the driver's identifier quoting so this reads the same on
        // SQLite as on MySQL.
        $badgeQuery = collect(DB::getQueryLog())
            ->map(fn ($q) => str_replace(['`', '"'], '', $q['query']))
            ->first(fn ($sql) => str_starts_with($sql, 'select') && str_contains($sql, 'from badges'));

        $this->assertNotNull($badgeQuery, 'The guest list did not eager-load badges.');

        $selectList = substr($badgeQuery, 0, strpos($badgeQuery, ' from badges'));

        $this->assertStringContainsString('badges.attendee_id', $selectList);
        // A bare attendee_id here is what MySQL rejects as ambiguous.
        $this->assertDoesNotMatchRegularExpression(
            '/(select|,)\s*attendee_id/',
            $selectList,
            'Badge columns must be table-qualified or MySQL rejects the guest list.'
        );
    }
}
