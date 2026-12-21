<?php

use App\Jobs\SendCampaign;
use App\Mail\CheckoutRecovery;
use App\Mail\OrganiserRecap;
use App\Models\BlogPost;
use App\Models\Campaign;
use App\Models\Event;
use App\Models\MessageLog;
use App\Models\Order;
use App\Models\OrganiserFeedback;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Suppression;
use App\Models\Tenant;
use App\Models\TicketTier;
use App\Models\User;
use App\Services\Notify\Telegram;
use App\Services\OrderService;
use App\Services\Payments\KopokopoGateway;
use App\Services\Payments\MpesaGateway;
use App\Services\Sms\AdvantaSmsClient;
use App\Services\Sms\ResendFailed;
use App\Services\Sms\Sms;
use App\Support\EventCover;
use App\Support\EventRecap;
use App\Support\LogRedactor;
use App\Support\PaymentFailure;
use App\Support\ServerReport;
use App\Support\TenantContext;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Points the paybill's C2B notifications at this app. Dry run unless
 * --confirm: registering replaces whatever URL the shortcode reports to now,
 * so a wrong APP_URL silently stops live payment notifications.
 */
Artisan::command('tikooh:register-c2b {--confirm}', function () {
    $token = config('services.mpesa.c2b_token');

    if (! $token) {
        $this->error('Set MPESA_C2B_TOKEN first (e.g. php -r "echo bin2hex(random_bytes(16));").');

        return 1;
    }

    $confirm = route('webhooks.daraja.c2b.confirm', ['token' => $token]);
    $validate = route('webhooks.daraja.c2b.validate', ['token' => $token]);

    $this->line(sprintf(
        'This will replace the registered C2B URLs for shortcode %s (%s) with:',
        config('services.mpesa.shortcode'),
        config('services.mpesa.sandbox') ? 'sandbox' : 'production'
    ));
    $this->line('  confirm:  '.preg_replace('#/c2b/[^/]+/#', '/c2b/<token>/', $confirm));
    $this->line('  validate: '.preg_replace('#/c2b/[^/]+/#', '/c2b/<token>/', $validate));

    if (! $this->option('confirm')) {
        $this->warn('Dry run. Re-run with --confirm to register.');

        return 1;
    }

    $result = (new MpesaGateway)->registerC2bUrls($confirm, $validate);
    $this->line(json_encode($result, JSON_PRETTY_PRINT));

    return ($result['ResponseCode'] ?? null) === '0' ? 0 : 1;
})->purpose('Register the C2B confirmation/validation URLs with Safaricom');

/*
 * Subscribes this app to a Kopo Kopo till's payment webhooks. STK results
 * already arrive on the per-request callback, so this is only needed to hear
 * about payments made straight to the till. Dry run unless --confirm.
 */
Artisan::command('tikooh:kopokopo-webhooks {--tenant= : Organiser id, for their own till} {--till=} {--confirm}', function () {
    $tenant = $this->option('tenant') ? (int) $this->option('tenant') : null;
    $gateway = new KopokopoGateway($tenant);

    if (! $gateway->isConfigured()) {
        $this->error('Kopo Kopo is not configured'.($tenant ? " for organiser {$tenant}" : '').'.');

        return 1;
    }

    $url = route('webhooks.kopokopo');
    $events = ['buygoods_transaction_received', 'buygoods_transaction_reversed'];

    $this->line(sprintf('Subscribing %s (%s) to:', $this->option('till') ?: 'the configured till', $gateway->isSandbox() ? 'sandbox' : 'production'));
    foreach ($events as $event) {
        $this->line("  {$event} → {$url}");
    }

    if (! str_starts_with($url, 'https://')) {
        $this->error('Kopo Kopo only accepts HTTPS webhook URLs. Check APP_URL.');

        return 1;
    }

    if (! $this->option('confirm')) {
        $this->warn('Dry run. Re-run with --confirm to subscribe.');

        return 1;
    }

    $failed = 0;

    foreach ($events as $event) {
        $result = $gateway->subscribeWebhook($event, $url, $this->option('till'));
        $this->line($event.': '.json_encode($result));
        $failed += $result['ok'] ? 0 : 1;
    }

    return $failed === 0 ? 0 : 1;
})->purpose('Subscribe to a Kopo Kopo till\'s payment webhooks');

/*
 * Proves the Kopo Kopo keys work before a real buyer relies on them: asks for
 * an access token and reports what is configured. Reads nothing, sends no money.
 */
Artisan::command('tikooh:kopokopo-check {--tenant= : Check one organiser\'s own till instead of the platform application}', function () {
    $tenant = $this->option('tenant') ? (int) $this->option('tenant') : null;
    $result = (new KopokopoGateway($tenant))->checkCredentials();

    $this->line('Environment: '.$result['environment']);
    $this->line('Till:        '.($result['till'] ?: 'NOT SET — checkout cannot push without it'));
    $this->line('API key:     '.($result['has_api_key'] ? 'set' : 'MISSING — payment results would be rejected'));

    if (! $result['ok']) {
        $this->error('Authentication failed: '.$result['error']);

        return 1;
    }

    $this->info('Authenticated. Kopo Kopo accepted the client ID and secret.');

    return $result['till'] && $result['has_api_key'] ? 0 : 1;
})->purpose('Check the Kopo Kopo credentials and report what is configured');

/*
 * B2C refuses to run after Safaricom rejects the initiator (2001/8006),
 * because retrying with a wrong password re-locks it. Clear only after the
 * operator password has been reset on the M-Pesa Org portal and updated in .env.
 */
Artisan::command('tikooh:b2c-unlock {--confirm}', function () {
    $lock = MpesaGateway::initiatorLock();

    if (! $lock) {
        $this->info('B2C is not locked.');

        return 0;
    }

    $this->line('Locked: '.json_encode($lock));

    if (! $this->option('confirm')) {
        $this->warn('Re-run with --confirm once the initiator password is fixed.');

        return 1;
    }

    MpesaGateway::clearInitiatorLock();
    $this->info('B2C unlocked.');

    return 0;
})->purpose('Clear the B2C initiator lock after fixing the password');

/*
 * Nudges the ops chat about withdrawal requests: once when one is close to
 * its due time (time to move money from the paybill to B2C), and once if it
 * passes the due time unpaid.
 */
Artisan::command('tikooh:payout-reminders', function () {
    $window = now()->addHours((int) config('tikooh.payout_reminder_hours'));

    TenantContext::withoutScoping(function () use ($window) {
        $line = fn (Payout $p) => '• #'.$p->id.' '.Telegram::e($p->tenant?->organization_name)
            .' — KES '.number_format((float) $p->net_amount)
            .' (due '.$p->due_at->timezone('Africa/Nairobi')->format('D H:i').')';

        $soon = Payout::with('tenant:id,organization_name')
            ->where('status', 'requested')->whereNull('reminded_at')
            ->where('due_at', '>', now())->where('due_at', '<=', $window)->get();

        if ($soon->isNotEmpty()) {
            Telegram::send(
                "⏰ <b>Merchants waiting — payouts due soon</b>\nTotal KES ".number_format((float) $soon->sum('net_amount'))."\n"
                .$soon->map($line)->implode("\n")
                ."\nMove the money from the paybill to B2C, then approve."
            );
            Payout::whereKey($soon->modelKeys())->update(['reminded_at' => now()]);
        }

        $late = Payout::with('tenant:id,organization_name')
            ->whereIn('status', ['requested', 'processing'])->whereNull('overdue_notified_at')
            ->where('due_at', '<=', now())->get();

        if ($late->isNotEmpty()) {
            Telegram::send(
                "🚨 <b>OVERDUE payouts</b> — merchants were promised this money\n"
                .$late->map($line)->implode("\n")
            );
            Payout::whereKey($late->modelKeys())->update(['overdue_notified_at' => now()]);
        }

        $this->info("reminded {$soon->count()}, overdue {$late->count()}");
    });
})->purpose('Telegram reminders for withdrawal requests nearing or past their due time');

/* Server health: stuck queue, new failed jobs, low disk. Alerts dedupe for an hour. */
Artisan::command('tikooh:health', function () {
    $problems = [];

    $oldest = DB::table('jobs')->whereNull('reserved_at')->min('available_at');
    if ($oldest && now()->timestamp - $oldest > 600) {
        $problems[] = 'Queue stuck: a job has waited '.round((now()->timestamp - $oldest) / 60).' min. Is tikooh-queue running?';
    }

    $failed = DB::table('failed_jobs')->count();
    $seen = (int) Cache::get('health:failed_jobs', $failed);
    if ($failed > $seen) {
        $problems[] = ($failed - $seen).' new failed job(s). Run: php artisan queue:failed';
    }
    Cache::forever('health:failed_jobs', $failed);

    // aaPanel (portal.sendtrack.co.ke) silently stayed down for days once.
    // This runs as www-data, so it can only report, not restart (that needs root).
    if (is_dir('/www/server/panel') && trim((string) @shell_exec('pgrep -f "panel/BT-Panel"')) === '') {
        $problems[] = 'aaPanel is down (portal.sendtrack.co.ke gives 502). Fix: ssh sendtrack && /etc/init.d/bt start';
    }

    $free = @disk_free_space(base_path());
    $total = @disk_total_space(base_path());
    if ($free && $total && $free / $total < 0.10) {
        $problems[] = 'Disk almost full: '.round(100 * $free / $total).'% free.';
    }

    foreach ($problems as $p) {
        Telegram::send('🩺 <b>Tikooh server</b>: '.Telegram::e($p), dedupeKey: 'health:'.$p, dedupeMinutes: 60);
    }

    $this->info($problems ? implode("\n", $problems) : 'healthy');
})->purpose('Check queue, failed jobs and disk; alert Telegram on problems');

Artisan::command('tikooh:telegram-test', function () {
    if (! Telegram::enabled()) {
        $this->error('Set TELEGRAM_BOT_TOKEN and TELEGRAM_CHAT_ID first.');

        return 1;
    }

    $ok = Telegram::send('👋 Tikooh alerts are connected ('.config('app.url').').');
    $ok ? $this->info('Sent.') : $this->error('Telegram refused it — check the token, and that the bot is in the chat.');

    return $ok ? 0 : 1;
})->purpose('Send a test message to the ops Telegram chat');

/* Promotes an existing account to platform admin (approves payouts). */
Artisan::command('tikooh:make-admin {email}', function (string $email) {
    $user = User::where('email', $email)->first();

    if (! $user) {
        $this->error('No account with that email. Sign up on the site first, then run this.');

        return 1;
    }

    $user->update(['role' => User::ROLE_SUPER_ADMIN]);
    $user->tokens()->delete(); // abilities are baked into tokens; force a fresh login
    $this->info("{$email} is now a platform admin. Sign in again.");

    return 0;
})->purpose('Make an existing user a platform admin');

Schedule::command('tikooh:payout-reminders')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('tikooh:health')->everyFiveMinutes()->withoutOverlapping();

/*
 * Imports events from the old Firestore project (public read) as Tikooh
 * events, so the platform's real history shows as past events. Re-runnable:
 * matches on the Firestore document id kept in `legacy_id`. Drafts skipped.
 *
 *   php artisan tikooh:import-legacy-events            # dry run
 *   php artisan tikooh:import-legacy-events --apply
 */
Artisan::command('tikooh:import-legacy-events {--project=in-vent-app} {--file= : runQuery JSON saved elsewhere (Google blocks some server IPs)} {--apply}', function () {
    if ($file = $this->option('file')) {
        $rows = json_decode((string) file_get_contents($file), true);
    } else {
        $res = Http::timeout(30)->post(
            'https://firestore.googleapis.com/v1/projects/'.$this->option('project').'/databases/(default)/documents:runQuery',
            ['structuredQuery' => ['from' => [['collectionId' => 'events', 'allDescendants' => true]], 'limit' => 1000]]
        );

        if (! $res->successful()) {
            $this->error("Firestore answered HTTP {$res->status()}. Fetch it from another machine and pass --file.");

            return 1;
        }

        $rows = $res->json();
    }

    $value = function ($f) use (&$value) {
        if (! is_array($f)) {
            return null;
        }
        $k = array_key_first($f);
        $x = $f[$k];

        return match ($k) {
            'arrayValue' => array_map($value, $x['values'] ?? []),
            'mapValue' => array_map($value, $x['fields'] ?? []),
            'integerValue' => (int) $x,
            'doubleValue' => (float) $x,
            'nullValue' => null,
            default => $x,
        };
    };

    $apply = (bool) $this->option('apply');
    $count = 0;

    TenantContext::withoutScoping(function () use ($rows, $value, $apply, &$count) {
        foreach ($rows ?? [] as $row) {
            if (empty($row['document'])) {
                continue;
            }

            preg_match('#tenants/([^/]+)/events/([^/]+)$#', $row['document']['name'], $m);
            [, $legacyTenant, $legacyEvent] = $m;
            $f = array_map($value, $row['document']['fields'] ?? []);

            if (($f['status'] ?? 'draft') !== 'published' || empty($f['title']) || empty($f['startDate'])) {
                $this->line("skip  {$legacyEvent} ".($f['title'] ?? '').' ('.($f['status'] ?? 'no status').')');

                continue;
            }

            // Firestore held Nairobi wall-clock times; the app stores UTC.
            $start = Carbon::parse($f['startDate'], 'Africa/Nairobi')->utc();
            $this->line(($apply ? 'save  ' : 'would ').$start->toDateString().'  '.$f['title']);
            $count++;

            if (! $apply) {
                continue;
            }

            $tenant = Tenant::withTrashed()->firstOrCreate(
                ['legacy_id' => $legacyTenant],
                [
                    'organization_name' => $f['host'] ?? 'Tikooh organiser',
                    'slug' => 'legacy-'.strtolower(substr($legacyTenant, 0, 10)),
                    'email' => 'legacy+'.strtolower(substr($legacyTenant, 0, 10)).'@tikooh.com',
                    'settings' => ['legacy' => true],
                ]
            );

            $event = Event::withTrashed()->firstOrNew(['legacy_id' => $legacyEvent]);
            $event->fill([
                'tenant_id' => $tenant->id,
                'title' => $f['title'],
                'slug' => $event->slug ?: Str::slug($f['title']).'-'.strtolower(substr($legacyEvent, 0, 6)),
                // Kept once imported, so manual clean-ups survive a re-run.
                'description' => $event->exists ? $event->description : ($f['description'] ?? null),
                'host' => $f['host'] ?? null,
                'event_type' => $f['eventType'] ?? null,
                'start_date' => $start,
                'end_date' => ! empty($f['endDate']) ? Carbon::parse($f['endDate'], 'Africa/Nairobi')->utc() : null,
                'location_name' => $f['locationName'] ?? ($f['location'] ?? null),
                'city' => $f['city'] ?? null,
                'location_map_link' => filter_var($f['locationMapLink'] ?? '', FILTER_VALIDATE_URL) ?: null,
                'status' => $start->isPast() ? 'ended' : 'published',
                'is_public' => true,
                'published_at' => $event->published_at ?? $start,
            ]);

            // Keep a local copy of the image so history survives the old host.
            $image = ($f['images'] ?? [])[0] ?? null;
            if ($image && ! $event->cover_image_path) {
                try {
                    $img = Http::timeout(20)->get($image);
                    $ext = str_contains((string) $img->header('Content-Type'), 'png') ? 'png' : 'jpg';
                    if ($img->successful() && str_starts_with((string) $img->header('Content-Type'), 'image/')) {
                        $path = "events/legacy/{$legacyEvent}.{$ext}";
                        Storage::disk('public')->put($path, $img->body());
                        $event->cover_image_path = $path;
                    } else {
                        $event->cover_image_path = $image;
                    }
                } catch (Throwable) {
                    $event->cover_image_path = $image;
                }
            }

            $event->save();

            foreach ($f['ticketTiers'] ?? [] as $i => $t) {
                TicketTier::updateOrCreate(
                    ['event_id' => $event->id, 'name' => $t['name'] ?? 'General'],
                    [
                        'price' => (float) ($t['price'] ?? 0),
                        'capacity' => (int) ($t['capacity'] ?? 0),
                        'sold' => (int) ($t['sold'] ?? 0),
                        'is_active' => false, // history only — never on sale again
                        'sort_order' => $i,
                    ]
                );
            }
        }
    });

    $this->info(($apply ? 'Imported ' : 'Would import ')."{$count} event(s).".($apply ? '' : ' Re-run with --apply.'));
})->purpose('Import past events from the old Firestore project');

/*
 * Gives imageless events (by default only imported legacy ones) a generated
 * cover with their own title, date and venue. --force regenerates.
 */
Artisan::command('tikooh:generate-covers {--all : every imageless event, not just legacy ones} {--force}', function () {
    TenantContext::withoutScoping(function () {
        $events = Event::query()
            ->when(! $this->option('all'), fn ($q) => $q->whereNotNull('legacy_id'))
            ->when(! $this->option('force'), fn ($q) => $q->whereNull('cover_image_path'))
            ->when($this->option('force'), fn ($q) => $q->where(fn ($w) => $w->whereNull('cover_image_path')->orWhere('cover_image_path', 'like', 'events/covers/%')))
            ->get();

        foreach ($events as $event) {
            // Content hash in the name: /storage is cached for 30 days, so a
            // regenerated cover must get a new URL.
            $svg = EventCover::svg($event);
            $path = "events/covers/{$event->uuid}-".substr(md5($svg), 0, 8).'.svg';
            $disk = Storage::disk('public');
            $disk->put($path, $svg);
            if ($event->cover_image_path && $event->cover_image_path !== $path && str_starts_with($event->cover_image_path, 'events/covers/')) {
                $disk->delete($event->cover_image_path);
            }
            $event->update(['cover_image_path' => $path]);
            $this->line("cover  {$event->title}");
        }

        $this->info("Generated {$events->count()} cover(s).");
    });
})->purpose('Generate branded covers for events without an image');

/*
 * Imports published posts from the old Firestore `blog_posts` collection.
 * Re-runnable on legacy_id; never overwrites a post already imported.
 */
Artisan::command('tikooh:import-legacy-blog {--project=in-vent-app} {--file=} {--apply}', function () {
    if ($file = $this->option('file')) {
        $rows = json_decode((string) file_get_contents($file), true);
    } else {
        $res = Http::timeout(30)->post(
            'https://firestore.googleapis.com/v1/projects/'.$this->option('project').'/databases/(default)/documents:runQuery',
            ['structuredQuery' => [
                'from' => [['collectionId' => 'blog_posts']],
                'where' => ['fieldFilter' => ['field' => ['fieldPath' => 'published'], 'op' => 'EQUAL', 'value' => ['booleanValue' => true]]],
                'limit' => 500,
            ]]
        );

        if (! $res->successful()) {
            $this->error("Firestore answered HTTP {$res->status()}. Fetch it elsewhere and pass --file.");

            return 1;
        }

        $rows = $res->json();
    }

    $count = 0;

    foreach ($rows ?? [] as $row) {
        if (empty($row['document'])) {
            continue;
        }

        $id = basename($row['document']['name']);
        $f = collect($row['document']['fields'] ?? [])->map(fn ($v) => $v['stringValue'] ?? $v['timestampValue'] ?? $v['booleanValue'] ?? null);

        if (! $f['title'] || ! $f['content'] || BlogPost::withTrashed()->where('legacy_id', $id)->exists()) {
            continue;
        }

        $count++;
        $this->line(($this->option('apply') ? 'save  ' : 'would ').$f['title']);

        if (! $this->option('apply')) {
            continue;
        }

        $slug = Str::slug($f['title']);
        while (BlogPost::withTrashed()->where('slug', $slug)->exists()) {
            $slug .= '-'.Str::lower(Str::random(3));
        }

        BlogPost::create([
            'legacy_id' => $id,
            'title' => $f['title'],
            'slug' => $slug,
            'excerpt' => $f['excerpt'],
            'body' => $f['content'],
            'cover_image_path' => $f['image'] ?: null,
            'tags' => $f['category'] ? [$f['category']] : [],
            'published' => true,
            'published_at' => $f['createdAt'] ? Carbon::parse($f['createdAt'])->utc() : now(),
        ]);
    }

    $this->info(($this->option('apply') ? 'Imported ' : 'Would import ')."{$count} post(s).");
})->purpose('Import published blog posts from the old Firestore project');

Artisan::command('tikooh:server-report {--print : show it here instead of sending}', function () {
    $report = ServerReport::build();

    if ($this->option('print')) {
        $this->line(strip_tags($report));

        return 0;
    }

    return Telegram::send($report) ? 0 : 1;
})->purpose('Send the server and app report to the ops Telegram chat');

/*
 * Points @TikoohBot's updates at this app so /status and /payouts work in the
 * ops group. Needs TELEGRAM_WEBHOOK_SECRET in .env (any random string).
 */
Artisan::command('tikooh:telegram-webhook {--delete}', function () {
    $api = 'https://api.telegram.org/bot'.config('services.telegram.bot_token');

    if ($this->option('delete')) {
        $this->line(Http::post("{$api}/deleteWebhook")->body());

        return 0;
    }

    if (! config('services.telegram.webhook_secret')) {
        $this->error('Set TELEGRAM_WEBHOOK_SECRET first.');

        return 1;
    }

    $set = Http::post("{$api}/setWebhook", [
        'url' => route('webhooks.telegram'),
        'secret_token' => config('services.telegram.webhook_secret'),
        'allowed_updates' => ['message'],
        'drop_pending_updates' => true,
    ]);
    $this->line('setWebhook: '.$set->body());

    // The menu Telegram shows when someone types "/".
    $cmds = Http::post("{$api}/setMyCommands", ['commands' => [
        ['command' => 'status', 'description' => 'Server and app report'],
        ['command' => 'payouts', 'description' => 'Withdrawal queue'],
        ['command' => 'help', 'description' => 'What I can do'],
    ]]);
    $this->line('setMyCommands: '.$cmds->body());

    return $set->json('ok') ? 0 : 1;
})->purpose('Register the Telegram webhook for /status and /payouts');

Schedule::command('tikooh:server-report')->twiceDaily(8, 20)->timezone('Africa/Nairobi');

/*
 * Posts a day's Laravel log to the ops chat as a file, redacted. Runs just
 * after midnight UTC for the day that ended; --date=YYYY-MM-DD for another.
 */
Artisan::command('tikooh:send-logs {--date=}', function () {
    $date = $this->option('date') ?: now()->subDay()->format('Y-m-d');
    $file = storage_path("logs/laravel-{$date}.log");

    if (! is_file($file) || filesize($file) === 0) {
        Telegram::send("📄 No Laravel log for {$date} — a quiet day.");

        return 0;
    }

    $text = LogRedactor::clean((string) file_get_contents($file));
    $errors = substr_count($text, '.ERROR:') + substr_count($text, '.CRITICAL:');
    $warnings = substr_count($text, '.WARNING:');

    // Telegram bots can send files up to 50 MB; keep the newest part if huge.
    if (strlen($text) > 45 * 1024 * 1024) {
        $text = "[trimmed to the last 45 MB]\n".substr($text, -45 * 1024 * 1024);
    }

    $ok = Telegram::sendDocument(
        $text,
        "tikooh-laravel-{$date}.log.txt",
        "📄 <b>Laravel log {$date}</b> · {$errors} error(s) · {$warnings} warning(s) · phone numbers and secrets masked"
    );

    $this->info($ok ? 'Sent.' : 'Telegram refused the file.');

    return $ok ? 0 : 1;
})->purpose("Send a day's Laravel log to the ops Telegram chat");

Schedule::command('tikooh:send-logs')->dailyAt('00:10');

/*
 * Scheduled campaigns. Marked "queued" before dispatch so the next tick
 * doesn't queue them again; SendCampaign claims them atomically anyway.
 */
Schedule::call(function () {
    Campaign::withoutGlobalScope('tenant')->due()->get()->each(function ($campaign) {
        $campaign->update(['status' => 'queued']);
        SendCampaign::dispatch($campaign);
    });
})->name('tikooh:due-campaigns')->everyMinute()->withoutOverlapping();

// Message log bodies are kept a year (MessageLog::prunable).
Schedule::command('model:prune', ['--model' => [MessageLog::class]])->daily();

/*
 * Releases seats held by orders nobody paid for.
 *
 * `expires_at` was written from the first day but nothing ever acted on it, so
 * an order whose provider never called back held its tier's `reserved` count
 * for good. Invisible at a few hundred orders; at a few thousand it quietly
 * blocks sales on anything that sells out.
 */
Artisan::command('tikooh:expire-orders {--limit=500}', function () {
    $expired = 0;
    $orders = app(OrderService::class);

    TenantContext::withoutScoping(function () use (&$expired, $orders) {
        Order::query()
            ->where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->with('items')
            ->limit((int) $this->option('limit'))
            ->get()
            ->each(function ($order) use (&$expired, $orders) {
                $orders->expire($order);
                $expired++;
            });
    });

    $this->info("expired {$expired} order(s)");
})->purpose('Release seats held by unpaid orders past their hold');

/*
 * Texts a buyer once when their payment failed and they did not try again.
 *
 * They are the warmest lead the platform has: they picked their tickets, typed
 * their details and reached for their PIN. The link drops them back on the same
 * order, so finishing is one tap and nothing is retyped.
 */
Artisan::command('tikooh:recover-checkouts {--limit=200}', function () {
    $after = now()->subMinutes((int) config('tikooh.recovery_after_minutes'));
    $texted = 0;
    $emailed = 0;

    TenantContext::withoutScoping(function () use ($after, &$texted, &$emailed) {
        $orders = Order::query()
            ->with('event', 'items')
            ->whereIn('status', ['pending', 'failed', 'expired'])
            ->whereNull('recovery_sent_at')
            ->whereNotNull('last_failed_at')
            ->where('last_failed_at', '<=', $after)
            // Only while the event is still ahead of them.
            ->whereHas('event', fn ($q) => $q->where('start_date', '>', now()))
            ->limit((int) $this->option('limit'))
            ->get();

        foreach ($orders as $order) {
            // Claim it first: a second run must never message a buyer twice.
            $claimed = Order::withoutGlobalScope('tenant')
                ->whereKey($order->id)
                ->whereNull('recovery_sent_at')
                ->update(['recovery_sent_at' => now()]);

            if (! $claimed) {
                continue;
            }

            // Email carries the detail — the basket, the reason it failed, what
            // else is on sale. The SMS is the nudge that actually gets seen.
            $email = strtolower(trim((string) $order->buyer_email));

            if ($email && ! Suppression::blocks($order->tenant_id, 'email', $email)) {
                try {
                    Mail::to($email)->send(new CheckoutRecovery($order));
                    $emailed++;
                    MessageLog::record([
                        'tenant_id' => $order->tenant_id, 'channel' => 'email', 'type' => 'checkout_recovery',
                        'to' => $email, 'subject' => 'You were so close', 'status' => 'sent',
                        'related_type' => 'order', 'related_id' => $order->id,
                    ]);
                } catch (Throwable $e) {
                    MessageLog::record([
                        'tenant_id' => $order->tenant_id, 'channel' => 'email', 'type' => 'checkout_recovery',
                        'to' => $email, 'subject' => 'You were so close', 'status' => 'failed',
                        'error' => $e->getMessage(), 'related_type' => 'order', 'related_id' => $order->id,
                    ]);
                    Log::warning('Checkout recovery email failed', [
                        'order' => $order->reference,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $phone = AdvantaSmsClient::normalise((string) $order->buyer_phone);

            if (! $phone || Suppression::blocks($order->tenant_id, 'sms', $phone)) {
                continue;
            }

            try {
                Sms::client($order->tenant_id)
                    ->about('checkout_recovery', 'order', $order->id)
                    ->send([$phone], strtr((string) config('tikooh.templates.recovery_sms'), [
                        '{first_name}' => trim(explode(' ', (string) $order->buyer_name)[0]) ?: 'there',
                        '{event}' => Str::limit((string) $order->event?->title, 40),
                        '{link}' => rtrim((string) config('app.frontend_url'), '/').'/pay/'.$order->reference,
                    ]));
                $texted++;
            } catch (Throwable $e) {
                Log::warning('Checkout recovery SMS failed', [
                    'order' => $order->reference,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    });

    $this->info("emailed {$emailed}, texted {$texted}");
})->purpose('Email and text buyers once about a checkout they did not finish');

Schedule::command('tikooh:expire-orders')->everyMinute()->withoutOverlapping();
Schedule::command('tikooh:recover-checkouts')->everyFiveMinutes()->withoutOverlapping();

/*
 * Shouts when an event is losing buyers at the payment step.
 *
 * PARK & CHILL lost 64 orders and KES 73,000 across one trading day and the
 * platform said nothing, because it only ever counted money that arrived. This
 * watches the ratio while there is still a day left to act on it.
 */
Artisan::command('tikooh:conversion-watch {--threshold=25 : alert above this % lost} {--min=12 : ignore events with fewer settled orders}', function () {
    $threshold = (float) $this->option('threshold');
    $min = (int) $this->option('min');
    $since = now()->subDay();

    $checked = 0;

    TenantContext::withoutScoping(function () use ($threshold, $min, $since, &$checked) {
        $rows = Order::query()
            ->selectRaw("event_id,
                SUM(status = 'paid') as paid,
                SUM(status IN ('failed','expired','cancelled')) as lost,
                SUM(CASE WHEN status IN ('failed','expired','cancelled') THEN total ELSE 0 END) as lost_value")
            ->where('created_at', '>=', $since)
            ->whereNotIn('provider', ['free', 'cash'])
            ->where('total', '>', 0)
            ->groupBy('event_id')
            ->get();

        foreach ($rows as $row) {
            $settled = (int) $row->paid + (int) $row->lost;

            if ($settled < $min) {
                continue;
            }

            $lostPct = 100 * (int) $row->lost / $settled;

            if ($lostPct < $threshold) {
                continue;
            }

            $event = Event::withoutGlobalScope('tenant')->with('tenant:id,organization_name')->find($row->event_id);

            // What is actually going wrong, in the provider's own words.
            $top = Payment::query()
                ->where('payments.status', 'failed')
                ->where('payments.created_at', '>=', $since)
                ->join('orders', 'orders.id', '=', 'payments.order_id')
                ->where('orders.event_id', $row->event_id)
                ->pluck('payments.failure_reason')
                ->map(fn ($r) => PaymentFailure::explain($r)['reason'])
                ->countBy()
                ->sortDesc()
                ->take(3);

            Telegram::send(
                "📉 <b>Checkout is losing buyers</b>\n"
                .Telegram::e($event?->title ?? "event {$row->event_id}")
                .' — '.Telegram::e($event?->tenant?->organization_name ?? 'unknown organiser')."\n"
                .round($lostPct).'% of attempts failed in the last 24h ('
                .(int) $row->lost.' of '.$settled.'), KES '.number_format((float) $row->lost_value)." not collected.\n"
                .($top->isNotEmpty()
                    ? "\n".$top->map(fn ($n, $reason) => "• {$n}× ".Telegram::e($reason))->implode("\n")
                    : ''),
                dedupeKey: 'conversion:'.$row->event_id,
                dedupeMinutes: 360,
            );

            $this->warn("alerted event {$row->event_id}: ".round($lostPct).'% lost');
        }

        $checked = $rows->count();
    });

    $this->info("checked {$checked} event(s)");
})->purpose('Alert when an event is losing too many buyers at payment');

Schedule::command('tikooh:conversion-watch')->hourly()->withoutOverlapping();

/*
 * Emails an organiser how their event went, and asks the one question the
 * platform has never asked the people paying it 10%.
 *
 * Sent a day after the event ends, once per event. The numbers are the reason
 * they open it; the score is what tells us which of the thirteen organisers
 * who have never sold a ticket are stuck rather than merely quiet.
 */
Artisan::command('tikooh:organiser-recap {--limit=50} {--after=18 : hours to wait after an event ends}', function () {
    $cutoff = now()->subHours((int) $this->option('after'));
    $sent = 0;

    TenantContext::withoutScoping(function () use ($cutoff, &$sent) {
        $events = Event::withoutGlobalScope('tenant')
            ->with('tenant')
            ->whereNotNull('tenant_id')
            // Imported history must not trigger a year of back-dated emails.
            ->whereNull('legacy_id')
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->whereRaw('COALESCE(end_date, start_date) <= ?', [$cutoff])
            ->whereRaw('COALESCE(end_date, start_date) >= ?', [$cutoff->copy()->subDays(7)])
            ->whereDoesntHave('organiserFeedback')
            ->limit((int) $this->option('limit'))
            ->get();

        foreach ($events as $event) {
            $to = $event->tenant?->email;

            if (! $to || ! filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $this->warn("skip {$event->id}: organiser has no usable email");

                continue;
            }

            $recap = EventRecap::for($event);

            // The unique index is the real guard: two runs racing on the same
            // event cannot both create a row, so neither can both send.
            try {
                $feedback = OrganiserFeedback::create([
                    'tenant_id' => $event->tenant_id,
                    'event_id' => $event->id,
                    'snapshot' => $recap,
                    'asked_at' => now(),
                ]);
            } catch (Throwable) {
                continue;
            }

            try {
                Mail::to($to)->send(new OrganiserRecap($feedback->load('tenant', 'event'), $recap));
                $sent++;

                MessageLog::record([
                    'tenant_id' => $event->tenant_id, 'channel' => 'email', 'type' => 'organiser_recap',
                    'to' => $to, 'subject' => "How {$event->title} went", 'status' => 'sent',
                    'related_type' => 'event', 'related_id' => $event->id,
                ]);
            } catch (Throwable $e) {
                MessageLog::record([
                    'tenant_id' => $event->tenant_id, 'channel' => 'email', 'type' => 'organiser_recap',
                    'to' => $to, 'subject' => "How {$event->title} went", 'status' => 'failed',
                    'error' => $e->getMessage(), 'related_type' => 'event', 'related_id' => $event->id,
                ]);

                Log::warning('Organiser recap email failed', [
                    'event' => $event->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    });

    $this->info("sent {$sent} recap(s)");
})->purpose('Email organisers their event recap and ask how Tikooh did');

Schedule::command('tikooh:organiser-recap')->dailyAt('09:30')->timezone('Africa/Nairobi');

/*
 * Sends failed SMS again, unattended.
 *
 * Only the failures we can be sure were never delivered — chiefly the SMS
 * account running dry mid-batch. Topping up does nothing for the messages
 * already dropped, and ticket confirmations are among them, so this picks them
 * up by itself once credit is back. Anything ambiguous waits for the admin's
 * button instead.
 */
Artisan::command('tikooh:retry-failed-sms {--hours=24} {--limit=200}', function (ResendFailed $resend) {
    $since = now()->subHours(max(1, (int) $this->option('hours')));

    $result = $resend->run($since, autoOnly: true, limit: (int) $this->option('limit'));

    if ($result['sent'] > 0 || $result['failed'] > 0) {
        Telegram::ops("📨 Resent {$result['sent']} failed SMS (".$result['failed'].' still failing)');
    }

    $this->info("sent {$result['sent']}, failed {$result['failed']}, skipped {$result['skipped']} of {$result['candidates']}");
})->purpose('Resend SMS that we know were never delivered (credit ran out, provider rejected)');

Schedule::command('tikooh:retry-failed-sms')->hourly()->withoutOverlapping();

/*
 * Proves the wallet still matches the orders and payouts behind it. It reads
 * only: a mismatch is posted to ops rather than corrected, because which side
 * is wrong is a judgement, not an arithmetic problem. Runs before the office
 * opens so the first person in sees it.
 */
Schedule::command('tikooh:reconcile --alert')->dailyAt('05:30')->timezone('Africa/Nairobi')->withoutOverlapping();
