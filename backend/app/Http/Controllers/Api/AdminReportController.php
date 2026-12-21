<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendee;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\WalletEntry;
use App\Support\PaymentFailure;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports: the presentable layer over the same figures the dashboard shows.
 *
 * Every report answers with one envelope — tiles, then sections of a few known
 * kinds — so a single component on the front end renders all of them and a new
 * report needs no new UI.
 *
 * The audience is load-bearing, not decoration. An organiser's copy is *built*
 * without the platform's earnings rather than having them hidden: a field that
 * was never sent cannot be read out of a network tab, and these reports are
 * meant to be shown across a table.
 */
class AdminReportController extends Controller
{
    /**
     * Every report, in the order the nav shows them.
     *
     * `internal` keeps a report out of an organiser's copy altogether — either
     * because it is about the platform's own position, or because it spans
     * organisers who must not see each other.
     */
    public const REPORTS = [
        'summary' => [
            'group' => 'Performance',
            'title' => 'Event summary',
            'subtitle' => 'The one page to hand over: what sold, who came, how it went.',
            'internal' => false,
            'needs_event' => false,
        ],
        'sales' => [
            'group' => 'Performance',
            'title' => 'Sales & pacing',
            'subtitle' => 'What sold at what price, and how late people left it.',
            'internal' => false,
            'needs_event' => false,
        ],
        'conversion' => [
            'group' => 'Performance',
            'title' => 'Lost checkouts',
            'subtitle' => 'Buyers who tried to pay and did not, and what stopped them.',
            'internal' => false,
            'needs_event' => false,
        ],
        'payments' => [
            'group' => 'Money',
            'title' => 'Payments',
            'subtitle' => 'Every shilling collected, by method and by day.',
            'internal' => false,
            'needs_event' => false,
        ],
        'settlement' => [
            'group' => 'Money',
            'title' => 'Settlement',
            'subtitle' => 'Collected, deducted, paid out, still owed.',
            'internal' => false,
            'needs_event' => false,
        ],
        'payouts' => [
            'group' => 'Money',
            'title' => 'Payouts',
            'subtitle' => 'Every disbursement, how it was sent and its receipt.',
            'internal' => false,
            'needs_event' => false,
        ],
        'ledger' => [
            'group' => 'Money',
            'title' => 'Ledger',
            'subtitle' => 'Each entry with the rate and base it was struck on.',
            'internal' => true,
            'needs_event' => false,
        ],
        'attendees' => [
            'group' => 'People',
            'title' => 'Attendee register',
            'subtitle' => 'Who is on the list, what they paid, whether they arrived.',
            'internal' => false,
            'needs_event' => true,
        ],
        'turnout' => [
            'group' => 'People',
            'title' => 'Turnout & door',
            'subtitle' => 'Arrivals by the hour, no-shows, and how the scanning went.',
            'internal' => false,
            'needs_event' => true,
        ],
        'buyers' => [
            'group' => 'People',
            'title' => 'Buyers',
            'subtitle' => 'Who spends, who comes back, how many seats at a time.',
            'internal' => false,
            'needs_event' => false,
        ],
        'organisers' => [
            'group' => 'Platform',
            'title' => 'Organiser league table',
            'subtitle' => 'Who is selling, who has stalled, and what each is worth.',
            'internal' => true,
            'needs_event' => false,
        ],
    ];

    /** The nav, plus everything a report can be narrowed to. */
    public function index(Request $request): JsonResponse
    {
        $organiser = $request->query('audience') === 'organiser';

        $reports = collect(self::REPORTS)
            ->reject(fn ($meta) => $organiser && $meta['internal'])
            ->map(fn ($meta, $key) => ['key' => $key] + $meta)
            ->values();

        return TenantContext::withoutScoping(fn () => response()->json([
            'reports' => $reports,
            // Sent with the nav so the picker needs no second round trip.
            'events' => Event::query()
                ->leftJoin('tenants', 'tenants.id', '=', 'events.tenant_id')
                ->whereExists(fn ($q) => $q->selectRaw(1)->from('orders')->whereColumn('orders.event_id', 'events.id'))
                ->selectRaw('events.id, events.uuid, events.title, events.start_date,
                    tenants.id as tenant_id, tenants.organization_name as organiser')
                ->orderByDesc('events.start_date')
                ->limit(300)
                ->get(),
            'organisers' => Tenant::query()
                ->selectRaw('id, organization_name as name')
                ->orderBy('organization_name')
                ->limit(300)
                ->get(),
        ]));
    }

    public function show(Request $request, string $report): JsonResponse
    {
        abort_unless(isset(self::REPORTS[$report]), 404);

        $meta = self::REPORTS[$report];
        $organiser = $request->query('audience') === 'organiser';

        abort_if($organiser && $meta['internal'], 403, 'That report is not for sharing.');

        return TenantContext::withoutScoping(function () use ($request, $report, $meta, $organiser) {
            $scope = $this->scope($request);

            $envelope = [
                'report' => $report,
                'title' => $meta['title'],
                'subtitle' => $meta['subtitle'],
                'audience' => $organiser ? 'organiser' : 'internal',
                'scope' => $this->scopeLabel($scope),
                'needs_event' => $meta['needs_event'] && ! $scope['event'],
                'tiles' => [],
                'sections' => [],
            ];

            if ($envelope['needs_event']) {
                return response()->json($envelope);
            }

            $body = $this->{'report'.ucfirst($report)}($scope, $organiser);

            return response()->json(array_merge($envelope, [
                'tiles' => $body['tiles'] ?? [],
                'sections' => array_values(array_filter($body['sections'] ?? [])),
            ]));
        });
    }

    /** The same report as a CSV, section after section. */
    public function export(Request $request, string $report): StreamedResponse
    {
        abort_unless(isset(self::REPORTS[$report]), 404);

        $meta = self::REPORTS[$report];
        $organiser = $request->query('audience') === 'organiser';

        abort_if($organiser && $meta['internal'], 403, 'That report is not for sharing.');

        $name = 'tikooh-'.$report.'-'.now('Africa/Nairobi')->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($request, $report, $meta, $organiser) {
            $out = fopen('php://output', 'w');

            TenantContext::withoutScoping(function () use ($out, $request, $report, $meta, $organiser) {
                $scope = $this->scope($request);
                $label = $this->scopeLabel($scope);

                fputcsv($out, [$meta['title']]);
                fputcsv($out, [$label['heading']]);
                fputcsv($out, [$label['period']]);
                fputcsv($out, ['Generated', now('Africa/Nairobi')->format('j M Y, H:i')]);
                fputcsv($out, []);

                if ($meta['needs_event'] && ! $scope['event']) {
                    fputcsv($out, ['Pick an event for this report.']);

                    return;
                }

                $body = $this->{'report'.ucfirst($report)}($scope, $organiser);

                foreach ($body['tiles'] ?? [] as $tile) {
                    fputcsv($out, [$tile['label'], $tile['value'], $tile['hint'] ?? '']);
                }

                fputcsv($out, []);

                foreach (array_filter($body['sections'] ?? []) as $section) {
                    fputcsv($out, [$section['title']]);

                    if (($section['kind'] ?? '') === 'notes') {
                        foreach ($section['notes'] as $note) {
                            fputcsv($out, [$note]);
                        }
                        fputcsv($out, []);

                        continue;
                    }

                    fputcsv($out, array_column($section['columns'], 'label'));

                    foreach ($section['rows'] as $row) {
                        fputcsv($out, array_map(fn ($c) => $row[$c['key']] ?? '', $section['columns']));
                    }

                    if ($section['total'] ?? null) {
                        fputcsv($out, array_map(fn ($c) => $section['total'][$c['key']] ?? '', $section['columns']));
                    }

                    fputcsv($out, []);
                }
            });

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ── Scope ───────────────────────────────────────────────────────────────

    /** @return array{event: ?Event, tenant: ?Tenant, from: Carbon, to: Carbon, all_time: bool} */
    protected function scope(Request $request): array
    {
        $data = $request->validate([
            'event_id' => ['sometimes', 'integer'],
            'tenant_id' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'audience' => ['sometimes', 'in:internal,organiser'],
        ]);

        $event = isset($data['event_id']) ? Event::find($data['event_id']) : null;

        return [
            'event' => $event,
            // An event implies its organiser, so a report never has to be told
            // both.
            'tenant' => isset($data['tenant_id'])
                ? Tenant::find($data['tenant_id'])
                : ($event ? Tenant::find($event->tenant_id) : null),
            'from' => isset($data['from'])
                ? Carbon::parse($data['from'], 'Africa/Nairobi')->startOfDay()->utc()
                : now()->subYears(5),
            'to' => isset($data['to'])
                ? Carbon::parse($data['to'], 'Africa/Nairobi')->endOfDay()->utc()
                : now(),
            'all_time' => ! isset($data['from']) && ! isset($data['to']),
        ];
    }

    protected function scopeLabel(array $scope): array
    {
        return [
            'heading' => $scope['event']?->title
                ?? ($scope['tenant']?->organization_name
                    ? $scope['tenant']->organization_name.' — all events'
                    : 'All organisers'),
            'organiser' => $scope['tenant']?->organization_name,
            'event_date' => $scope['event']?->start_date?->toIso8601String(),
            'venue' => $scope['event']?->location_name,
            'period' => $scope['all_time']
                ? 'All time'
                : $scope['from']->timezone('Africa/Nairobi')->format('j M Y')
                    .' – '.$scope['to']->timezone('Africa/Nairobi')->format('j M Y'),
            'generated_at' => now('Africa/Nairobi')->toIso8601String(),
        ];
    }

    /** Orders inside the current scope. */
    protected function orders(array $scope)
    {
        return Order::query()
            ->when($scope['event'], fn ($q, $e) => $q->where('orders.event_id', $e->id))
            ->when(! $scope['event'] && $scope['tenant'], fn ($q) => $q->where('orders.tenant_id', $scope['tenant']->id))
            ->unless($scope['all_time'], fn ($q) => $q->whereBetween('orders.created_at', [$scope['from'], $scope['to']]));
    }

    protected function paid(array $scope)
    {
        return $this->orders($scope)->where('orders.status', 'paid');
    }

    /** Platform fee actually charged inside the scope, read from the ledger. */
    protected function feesTaken(array $scope): float
    {
        return round((float) WalletEntry::query()
            ->where('type', WalletEntry::PLATFORM_FEE)
            ->when($scope['event'], fn ($q, $e) => $q->where('event_id', $e->id))
            ->when(! $scope['event'] && $scope['tenant'], fn ($q) => $q->where('tenant_id', $scope['tenant']->id))
            ->sum('amount') * -1, 2);
    }

    // ── Reports ─────────────────────────────────────────────────────────────

    protected function reportSummary(array $scope, bool $organiser): array
    {
        $paid = $this->paid($scope);
        $gross = round((float) (clone $paid)->sum('total'), 2);
        $cash = round((float) (clone $paid)->where('orders.provider', 'cash')->sum('total'), 2);
        $paidCount = (clone $paid)->count();
        $lost = $this->orders($scope)->whereIn('orders.status', ['failed', 'expired', 'cancelled'])->count();

        $tickets = $this->ticketsQuery($scope)->count();
        $people = $this->attendeesQuery($scope);
        $registered = (clone $people)->count();
        $arrived = (clone $people)->whereNotNull('checked_in_at')->count();

        $capacity = $scope['event']
            ? (int) ($scope['event']->capacity ?: DB::table('ticket_tiers')->where('event_id', $scope['event']->id)->sum('capacity'))
            : 0;

        $tiles = [
            ['label' => 'Tickets sold', 'value' => $tickets, 'format' => 'number',
                'hint' => $capacity > 0
                    ? round(100 * $tickets / $capacity, 1).'% of '.number_format($capacity).' capacity'
                    : null],
            ['label' => 'Gross sales', 'value' => $gross, 'format' => 'money',
                'hint' => $cash > 0 ? 'KES '.number_format($cash).' of it taken at the door' : 'All of it online'],
            ['label' => 'Paid orders', 'value' => $paidCount, 'format' => 'number',
                'hint' => $paidCount ? 'Average KES '.number_format($gross / $paidCount).' per order' : null],
            ['label' => 'Turned up', 'value' => $arrived, 'format' => 'number',
                'hint' => $registered
                    ? round(100 * $arrived / $registered, 1).'% of '.number_format($registered).' registered'
                    : 'Nobody registered'],
        ];

        if (! $organiser) {
            $fees = $this->feesTaken($scope);
            $tiles[] = ['label' => 'Tikooh earned', 'value' => $fees, 'format' => 'money',
                'hint' => $gross > 0 ? round($fees / $gross * 100, 2).'% of gross' : null];
        }

        $notes = [];

        if ($registered >= 20 && $arrived / max(1, $registered) < 0.1) {
            $notes[] = "Only {$arrived} of {$registered} on the list were scanned in. Either the door skipped the "
                .'scanner or the guests did not come — the records cannot tell those apart.';
        }

        if ($cash > 0 && $gross > 0) {
            $notes[] = 'KES '.number_format($cash, 2).' ('.round(100 * $cash / $gross).'%) was collected as cash '
                .'at the door and never passed through Tikooh.';
        }

        if ($lost > 0 && $paidCount > 0) {
            $notes[] = $lost.' checkout'.($lost === 1 ? '' : 's').' started and never completed, against '
                .$paidCount.' that did.';
        }

        return ['tiles' => $tiles, 'sections' => [
            $this->tiersSection($scope),
            $this->channelSection($scope),
            $this->dailySection($scope),
            $notes ? ['kind' => 'notes', 'title' => 'Worth knowing', 'notes' => $notes] : null,
        ]];
    }

    protected function reportSales(array $scope, bool $organiser): array
    {
        $paid = $this->paid($scope);
        $gross = round((float) (clone $paid)->sum('total'), 2);
        $discount = round((float) (clone $paid)->sum('discount_amount'), 2);
        $tickets = $this->ticketsQuery($scope)->count();

        $tiles = [
            ['label' => 'Tickets sold', 'value' => $tickets, 'format' => 'number'],
            ['label' => 'Gross sales', 'value' => $gross, 'format' => 'money'],
            ['label' => 'Average ticket', 'value' => $tickets ? round($gross / $tickets, 2) : 0, 'format' => 'money'],
            ['label' => 'Discounts given', 'value' => $discount, 'format' => 'money',
                'hint' => $discount > 0 ? 'Promo codes' : 'No promo codes used'],
        ];

        $sections = [$this->tiersSection($scope), $this->dailySection($scope)];

        // How late people leave it. Only meaningful against one event's date.
        if ($scope['event']?->start_date) {
            $start = $scope['event']->start_date;
            $buckets = [
                'Over a month before' => 0, '8–30 days before' => 0, '3–7 days before' => 0,
                '1–2 days before' => 0, 'On the day' => 0, 'After it started' => 0,
            ];

            (clone $paid)->whereNotNull('orders.paid_at')
                ->select('orders.id', 'orders.paid_at', 'orders.total')
                ->orderBy('orders.id')
                ->chunk(2000, function ($rows) use (&$buckets, $start) {
                    foreach ($rows as $row) {
                        $days = $row->paid_at->diffInDays($start, false);

                        $key = match (true) {
                            $days < 0 => 'After it started',
                            $days < 1 => 'On the day',
                            $days <= 2 => '1–2 days before',
                            $days <= 7 => '3–7 days before',
                            $days <= 30 => '8–30 days before',
                            default => 'Over a month before',
                        };

                        $buckets[$key] = round($buckets[$key] + (float) $row->total, 2);
                    }
                });

            $rows = collect($buckets)
                ->map(fn ($v, $k) => ['window' => $k, 'gross' => $v])
                ->values()
                ->filter(fn ($r) => $r['gross'] > 0)
                ->values()
                ->all();

            if ($rows) {
                $sections[] = [
                    'kind' => 'bars',
                    'title' => 'When the money came in',
                    'note' => 'Measured against the event date. Late-skewed sales mean the marketing has to land late too.',
                    'bar' => 'gross',
                    'columns' => [
                        ['key' => 'window', 'label' => 'Bought', 'format' => 'text'],
                        ['key' => 'gross', 'label' => 'Gross', 'format' => 'money', 'align' => 'right'],
                    ],
                    'rows' => $rows,
                ];
            }
        }

        return ['tiles' => $tiles, 'sections' => $sections];
    }

    protected function reportConversion(array $scope, bool $organiser): array
    {
        // Free and cash orders never meet a payment provider, so counting them
        // would flatter the very number this report exists to watch.
        $scoped = fn () => $this->orders($scope)
            ->whereNotIn('orders.provider', ['free', 'cash', 'complimentary'])
            ->where('orders.total', '>', 0);

        $paidCount = $scoped()->where('orders.status', 'paid')->count();
        $lost = $scoped()->whereIn('orders.status', ['failed', 'expired', 'cancelled']);
        $lostCount = (clone $lost)->count();
        $lostValue = round((float) (clone $lost)->sum('total'), 2);
        $settled = $paidCount + $lostCount;

        $tiles = [
            ['label' => 'Conversion', 'value' => $settled ? round(100 * $paidCount / $settled, 1) : null,
                'format' => 'percent', 'hint' => "{$paidCount} paid of {$settled} that reached a conclusion"],
            ['label' => 'Checkouts lost', 'value' => $lostCount, 'format' => 'number'],
            ['label' => 'Money left behind', 'value' => $lostValue, 'format' => 'money',
                'hint' => 'Demand that asked to pay and did not'],
            ['label' => 'Still in flight', 'value' => $scoped()->where('orders.status', 'pending')->count(),
                'format' => 'number', 'hint' => 'Prompts waiting on a PIN'],
        ];

        $reasons = DB::table('payments')
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->whereNotNull('payments.failure_reason')
            ->when($scope['event'], fn ($q, $e) => $q->where('orders.event_id', $e->id))
            ->when(! $scope['event'] && $scope['tenant'], fn ($q) => $q->where('orders.tenant_id', $scope['tenant']->id))
            ->unless($scope['all_time'], fn ($q) => $q->whereBetween('payments.created_at', [$scope['from'], $scope['to']]))
            ->selectRaw('payments.failure_reason, COUNT(*) as attempts, SUM(orders.total) as value')
            ->groupBy('payments.failure_reason')
            ->orderByDesc('attempts')
            ->limit(20)
            ->get();

        // Several provider wordings mean the same thing, so they are translated
        // first and only then counted, or the same failure appears twice.
        $grouped = [];

        foreach ($reasons as $row) {
            $reason = PaymentFailure::explain($row->failure_reason)['reason'];
            $grouped[$reason] ??= ['reason' => $reason, 'attempts' => 0, 'value' => 0.0];
            $grouped[$reason]['attempts'] += (int) $row->attempts;
            $grouped[$reason]['value'] = round($grouped[$reason]['value'] + (float) $row->value, 2);
        }

        usort($grouped, fn ($a, $b) => $b['attempts'] <=> $a['attempts']);

        return ['tiles' => $tiles, 'sections' => [
            $grouped ? [
                'kind' => 'bars',
                'title' => 'Why they did not pay',
                'note' => 'As the provider worded it, translated once so the same failure is not counted twice.',
                'bar' => 'attempts',
                'columns' => [
                    ['key' => 'reason', 'label' => 'Reason', 'format' => 'text'],
                    ['key' => 'attempts', 'label' => 'Attempts', 'format' => 'number', 'align' => 'right'],
                ],
                'rows' => array_values($grouped),
            ] : null,
            ['kind' => 'notes', 'title' => 'What can be done about it', 'notes' => [
                'A timed-out prompt or a mistyped PIN is not a price objection. The buyer can re-send the prompt '
                    .'without rebuilding their basket, and seats stay held for '.config('tikooh.hold_minutes').' minutes.',
                'Anyone who reached a prompt and stopped is texted and emailed a link back to the same order after '
                    .config('tikooh.recovery_after_minutes').' minutes.',
            ]],
        ]];
    }

    protected function reportPayments(array $scope, bool $organiser): array
    {
        $paid = $this->paid($scope);
        $gross = round((float) (clone $paid)->sum('total'), 2);
        $cash = round((float) (clone $paid)->where('orders.provider', 'cash')->sum('total'), 2);
        $count = (clone $paid)->count();

        $rows = (clone $paid)
            ->leftJoin('events', 'events.id', '=', 'orders.event_id')
            ->selectRaw('orders.reference, orders.paid_at, orders.provider, orders.provider_reference,
                orders.buyer_name, orders.buyer_phone, orders.total, events.title as event_title')
            ->orderByDesc('orders.paid_at')
            ->limit(500)
            ->get()
            ->map(fn ($r) => [
                'paid_at' => $r->paid_at,
                'reference' => $r->reference,
                'event' => $r->event_title,
                'buyer' => $r->buyer_name,
                'phone' => $r->buyer_phone,
                'method' => $this->methodName($r->provider),
                'receipt' => $r->provider_reference,
                'total' => round((float) $r->total, 2),
            ])->all();

        return [
            'tiles' => [
                ['label' => 'Collected', 'value' => $gross, 'format' => 'money', 'hint' => "{$count} paid orders"],
                ['label' => 'Through Tikooh', 'value' => round($gross - $cash, 2), 'format' => 'money',
                    'hint' => 'Held and settled by Tikooh'],
                ['label' => 'Cash at the door', 'value' => $cash, 'format' => 'money',
                    'hint' => $cash > 0 ? 'Taken directly, never held by Tikooh' : 'None'],
                ['label' => 'Average order', 'value' => $count ? round($gross / $count, 2) : 0, 'format' => 'money'],
            ],
            'sections' => [
                $this->channelSection($scope),
                $this->dailySection($scope),
                [
                    'kind' => 'table',
                    'title' => 'Payments received',
                    'note' => count($rows) === 500 ? 'The 500 most recent. Export for the rest.' : null,
                    'columns' => array_values(array_filter([
                        ['key' => 'paid_at', 'label' => 'Paid', 'format' => 'datetime'],
                        ['key' => 'reference', 'label' => 'Reference', 'format' => 'text'],
                        $scope['event'] ? null : ['key' => 'event', 'label' => 'Event', 'format' => 'text'],
                        ['key' => 'buyer', 'label' => 'Buyer', 'format' => 'text'],
                        ['key' => 'phone', 'label' => 'Phone', 'format' => 'text'],
                        ['key' => 'method', 'label' => 'Method', 'format' => 'text'],
                        ['key' => 'receipt', 'label' => 'Receipt', 'format' => 'text'],
                        ['key' => 'total', 'label' => 'Amount', 'format' => 'money', 'align' => 'right'],
                    ])),
                    'rows' => $rows,
                    'total' => ['reference' => 'Total', 'total' => $gross],
                ],
            ],
        ];
    }

    /**
     * The statement an organiser reconciles against their bank.
     *
     * Their copy stops at what they are owed and what has been sent. The
     * deduction that makes those two differ is named rather than hidden,
     * because a statement that does not add up is worse than one that says what
     * the fee was — but the platform's own earnings, its rate, and every other
     * organiser stay out of it.
     */
    protected function reportSettlement(array $scope, bool $organiser): array
    {
        $paid = $this->paid($scope);
        $gross = round((float) (clone $paid)->sum('total'), 2);
        $cash = round((float) (clone $paid)->where('orders.provider', 'cash')->sum('total'), 2);
        $online = round($gross - $cash, 2);
        $fees = $this->feesTaken($scope);

        $payouts = fn () => Payout::query()
            ->when($scope['event'], fn ($q, $e) => $q->where('event_id', $e->id))
            ->when(! $scope['event'] && $scope['tenant'], fn ($q) => $q->where('tenant_id', $scope['tenant']->id));

        $sent = round((float) $payouts()->where('status', 'paid')->sum('net_amount'), 2);
        $inFlight = round((float) $payouts()->whereIn('status', ['requested', 'processing'])->sum('net_amount'), 2);

        $balance = round((float) WalletEntry::query()
            ->when($scope['tenant'], fn ($q, $t) => $q->where('tenant_id', $t->id))
            ->sum('amount'), 2);

        $lines = [
            ['line' => 'Ticket sales collected online', 'amount' => $online],
            ['line' => 'Cash taken at the door', 'amount' => $cash],
            ['line' => 'Service fee', 'amount' => -$fees],
            ['line' => 'Cash you already hold, removed', 'amount' => -$cash],
            ['line' => 'Paid out to you', 'amount' => -$sent],
        ];

        if ($inFlight > 0) {
            $lines[] = ['line' => 'Payout in progress', 'amount' => -$inFlight];
        }

        $sections = [[
            'kind' => 'statement',
            'title' => 'Statement',
            'note' => 'Door cash appears twice on purpose: once because it was sold through Tikooh, and once removed '
                .'because the organiser already holds it.',
            'columns' => [
                ['key' => 'line', 'label' => '', 'format' => 'text'],
                ['key' => 'amount', 'label' => 'KES', 'format' => 'money', 'align' => 'right'],
            ],
            'rows' => $lines,
            'total' => ['line' => 'Still held', 'amount' => round($balance - $inFlight, 2)],
        ]];

        if (! $organiser) {
            $sections[] = [
                'kind' => 'table',
                'title' => 'What the fee was struck at',
                'note' => 'Read from the ledger, not from the rate they are on now.',
                'columns' => [
                    ['key' => 'rate', 'label' => 'Rate', 'format' => 'percent'],
                    ['key' => 'entries', 'label' => 'Fees', 'format' => 'number', 'align' => 'right'],
                    ['key' => 'base', 'label' => 'Charged on', 'format' => 'money', 'align' => 'right'],
                    ['key' => 'charged', 'label' => 'Fee', 'format' => 'money', 'align' => 'right'],
                ],
                'rows' => WalletEntry::query()
                    ->where('type', WalletEntry::PLATFORM_FEE)
                    ->when($scope['event'], fn ($q, $e) => $q->where('event_id', $e->id))
                    ->when(! $scope['event'] && $scope['tenant'], fn ($q) => $q->where('tenant_id', $scope['tenant']->id))
                    ->selectRaw('fee_percent, COUNT(*) as entries, SUM(fee_base) as base, SUM(-amount) as charged')
                    ->groupBy('fee_percent')
                    ->orderByDesc('charged')
                    ->get()
                    ->map(fn ($r) => [
                        'rate' => $r->fee_percent === null ? null : (float) $r->fee_percent,
                        'entries' => (int) $r->entries,
                        'base' => round((float) $r->base, 2),
                        'charged' => round((float) $r->charged, 2),
                    ])->all(),
            ];
        }

        return [
            'tiles' => [
                ['label' => 'Gross sales', 'value' => $gross, 'format' => 'money',
                    'hint' => $cash > 0 ? 'Including KES '.number_format($cash).' taken at the door' : null],
                ['label' => 'Collected by Tikooh', 'value' => $online, 'format' => 'money',
                    'hint' => 'The only part Tikooh can pay out'],
                ['label' => 'Paid out so far', 'value' => $sent, 'format' => 'money',
                    'hint' => $inFlight > 0 ? 'KES '.number_format($inFlight).' more on its way' : 'No payout in progress'],
                ['label' => $organiser ? 'Available to withdraw' : 'Wallet balance', 'value' => $balance,
                    'format' => 'money',
                    'hint' => $balance < 0
                        ? 'Overdrawn — fees on door cash exceed the online balance'
                        : 'After deductions and payouts'],
            ],
            'sections' => $sections,
        ];
    }

    protected function reportPayouts(array $scope, bool $organiser): array
    {
        $payouts = fn () => Payout::query()
            ->when($scope['event'], fn ($q, $e) => $q->where('payouts.event_id', $e->id))
            ->when(! $scope['event'] && $scope['tenant'], fn ($q) => $q->where('payouts.tenant_id', $scope['tenant']->id))
            ->unless($scope['all_time'], fn ($q) => $q->whereBetween('payouts.created_at', [$scope['from'], $scope['to']]));

        $sent = round((float) $payouts()->where('payouts.status', 'paid')->sum('net_amount'), 2);
        $waiting = round((float) $payouts()->whereIn('payouts.status', ['requested', 'processing'])->sum('net_amount'), 2);
        $stopped = round((float) $payouts()->whereIn('payouts.status', ['rejected', 'cancelled'])->sum('net_amount'), 2);

        $rows = $payouts()
            ->leftJoin('tenants', 'tenants.id', '=', 'payouts.tenant_id')
            ->leftJoin('events', 'events.id', '=', 'payouts.event_id')
            ->selectRaw('payouts.id, payouts.status, payouts.payment_method, payouts.destination_account,
                payouts.net_amount, payouts.created_at, payouts.paid_at, payouts.mpesa_receipt,
                tenants.organization_name as organiser, events.title as event_title')
            ->orderByDesc('payouts.id')
            ->limit(500)
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'organiser' => $r->organiser,
                'event' => $r->event_title,
                'requested' => $r->created_at,
                'paid_at' => $r->paid_at,
                'method' => $r->payment_method ?: '—',
                'account' => $r->destination_account,
                'receipt' => $r->mpesa_receipt,
                'status' => $r->status,
                'amount' => round((float) $r->net_amount, 2),
            ])->all();

        return [
            'tiles' => [
                ['label' => 'Paid out', 'value' => $sent, 'format' => 'money',
                    'hint' => $payouts()->where('payouts.status', 'paid')->count().' disbursements'],
                ['label' => 'Awaiting payout', 'value' => $waiting, 'format' => 'money',
                    'hint' => $waiting > 0
                        ? 'Held, due within '.config('tikooh.payout_hours').' hours'
                        : 'Nothing queued'],
                ['label' => 'Stopped or returned', 'value' => $stopped, 'format' => 'money',
                    'hint' => 'Returned to the wallet'],
                ['label' => 'Requests', 'value' => $payouts()->count(), 'format' => 'number'],
            ],
            'sections' => [[
                'kind' => 'table',
                'title' => 'Disbursements',
                'columns' => array_values(array_filter([
                    ['key' => 'id', 'label' => '#', 'format' => 'text'],
                    $scope['tenant'] ? null : ['key' => 'organiser', 'label' => 'Organiser', 'format' => 'text'],
                    ['key' => 'requested', 'label' => 'Requested', 'format' => 'datetime'],
                    ['key' => 'paid_at', 'label' => 'Sent', 'format' => 'datetime'],
                    ['key' => 'method', 'label' => 'How', 'format' => 'text'],
                    ['key' => 'account', 'label' => 'To', 'format' => 'text'],
                    ['key' => 'receipt', 'label' => 'Receipt', 'format' => 'text'],
                    ['key' => 'status', 'label' => 'Status', 'format' => 'status'],
                    ['key' => 'amount', 'label' => 'Amount', 'format' => 'money', 'align' => 'right'],
                ])),
                'rows' => $rows,
                'total' => ['id' => 'Paid out', 'amount' => $sent],
            ]],
        ];
    }

    protected function reportLedger(array $scope, bool $organiser): array
    {
        $entries = fn () => WalletEntry::query()
            ->when($scope['event'], fn ($q, $e) => $q->where('wallet_entries.event_id', $e->id))
            ->when(! $scope['event'] && $scope['tenant'], fn ($q) => $q->where('wallet_entries.tenant_id', $scope['tenant']->id));

        $byType = $entries()
            ->selectRaw('type, COUNT(*) as entries, SUM(amount) as total')
            ->groupBy('type')
            ->orderByRaw('ABS(SUM(amount)) DESC')
            ->get()
            ->map(fn ($r) => ['type' => $r->type, 'entries' => (int) $r->entries, 'total' => round((float) $r->total, 2)])
            ->all();

        $rows = $entries()
            ->leftJoin('tenants', 'tenants.id', '=', 'wallet_entries.tenant_id')
            ->leftJoin('orders', 'orders.id', '=', 'wallet_entries.order_id')
            ->unless($scope['all_time'], fn ($q) => $q->whereBetween('wallet_entries.created_at', [$scope['from'], $scope['to']]))
            ->selectRaw('wallet_entries.id, wallet_entries.created_at, wallet_entries.type, wallet_entries.amount,
                wallet_entries.fee_percent, wallet_entries.fee_base, orders.reference,
                tenants.organization_name as organiser')
            ->orderByDesc('wallet_entries.id')
            ->limit(1000)
            ->get()
            ->map(fn ($r) => [
                'at' => $r->created_at,
                'organiser' => $r->organiser,
                'order' => $r->reference,
                'type' => $r->type,
                'rate' => $r->fee_percent === null ? null : (float) $r->fee_percent,
                'base' => $r->fee_base === null ? null : round((float) $r->fee_base, 2),
                'amount' => round((float) $r->amount, 2),
            ])->all();

        return [
            'tiles' => [
                ['label' => 'Balance', 'value' => round(array_sum(array_column($byType, 'total')), 2), 'format' => 'money'],
                ['label' => 'Entries shown', 'value' => count($rows), 'format' => 'number',
                    'hint' => count($rows) === 1000 ? 'The 1,000 most recent' : null],
            ],
            'sections' => [
                ['kind' => 'bars', 'title' => 'By type', 'bar' => 'total', 'columns' => [
                    ['key' => 'type', 'label' => 'Type', 'format' => 'text'],
                    ['key' => 'entries', 'label' => 'Entries', 'format' => 'number', 'align' => 'right'],
                    ['key' => 'total', 'label' => 'Total', 'format' => 'money', 'align' => 'right'],
                ], 'rows' => $byType],
                ['kind' => 'table', 'title' => 'Entries', 'columns' => [
                    ['key' => 'at', 'label' => 'When', 'format' => 'datetime'],
                    ['key' => 'organiser', 'label' => 'Organiser', 'format' => 'text'],
                    ['key' => 'order', 'label' => 'Order', 'format' => 'text'],
                    ['key' => 'type', 'label' => 'Type', 'format' => 'text'],
                    ['key' => 'rate', 'label' => 'Rate', 'format' => 'percent', 'align' => 'right'],
                    ['key' => 'base', 'label' => 'On', 'format' => 'money', 'align' => 'right'],
                    ['key' => 'amount', 'label' => 'Amount', 'format' => 'money', 'align' => 'right'],
                ], 'rows' => $rows],
            ],
        ];
    }

    protected function reportAttendees(array $scope, bool $organiser): array
    {
        $event = $scope['event'];
        $people = $this->attendeesQuery($scope);
        $registered = (clone $people)->count();
        $arrived = (clone $people)->whereNotNull('checked_in_at')->count();

        $rows = (clone $people)
            ->selectRaw('attendees.first_name, attendees.last_name, attendees.email, attendees.phone,
                attendees.company, attendees.category, attendees.amount_paid,
                attendees.registered_at, attendees.checked_in_at')
            ->orderBy('attendees.first_name')
            ->limit(2000)
            ->get()
            ->map(fn ($a) => [
                'name' => trim($a->first_name.' '.$a->last_name),
                'email' => $a->email,
                'phone' => $a->phone,
                'company' => $a->company,
                'category' => $a->category,
                'paid' => round((float) $a->amount_paid, 2),
                'registered_at' => $a->registered_at,
                'arrived' => $a->checked_in_at ? 'Yes' : 'No',
                'arrived_at' => $a->checked_in_at,
            ])->all();

        $byCategory = (clone $people)
            ->selectRaw('attendees.category, COUNT(*) as registered,
                SUM(CASE WHEN attendees.checked_in_at IS NULL THEN 0 ELSE 1 END) as arrived')
            ->groupBy('attendees.category')
            ->orderByDesc('registered')
            ->get()
            ->map(fn ($r) => [
                'category' => $r->category ?: 'General',
                'registered' => (int) $r->registered,
                'arrived' => (int) $r->arrived,
                'rate' => $r->registered > 0 ? round(100 * $r->arrived / $r->registered, 1) : null,
            ])->all();

        $byTier = $event
            ? DB::table('tickets')
                ->leftJoin('ticket_tiers', 'ticket_tiers.id', '=', 'tickets.ticket_tier_id')
                ->where('tickets.event_id', $event->id)
                ->selectRaw("COALESCE(ticket_tiers.name, 'Unassigned') as tier, COUNT(*) as issued,
                    SUM(CASE WHEN tickets.checked_in_at IS NULL THEN 0 ELSE 1 END) as scanned,
                    SUM(tickets.price_paid) as gross")
                ->groupBy('tier')
                ->orderByDesc('issued')
                ->get()
                ->map(fn ($r) => [
                    'tier' => $r->tier,
                    'issued' => (int) $r->issued,
                    'scanned' => (int) $r->scanned,
                    'gross' => round((float) $r->gross, 2),
                ])->all()
            : [];

        return [
            'tiles' => [
                ['label' => 'On the list', 'value' => $registered, 'format' => 'number'],
                ['label' => 'Arrived', 'value' => $arrived, 'format' => 'number',
                    'hint' => $registered ? round(100 * $arrived / $registered, 1).'% of the list' : null],
                ['label' => 'Did not arrive', 'value' => max(0, $registered - $arrived), 'format' => 'number'],
                ['label' => 'Tickets issued', 'value' => $this->ticketsQuery($scope)->count(), 'format' => 'number',
                    'hint' => 'One guest can hold several'],
            ],
            'sections' => [
                $byTier ? ['kind' => 'table', 'title' => 'By ticket type', 'columns' => [
                    ['key' => 'tier', 'label' => 'Ticket', 'format' => 'text'],
                    ['key' => 'issued', 'label' => 'Issued', 'format' => 'number', 'align' => 'right'],
                    ['key' => 'scanned', 'label' => 'Scanned', 'format' => 'number', 'align' => 'right'],
                    ['key' => 'gross', 'label' => 'Gross', 'format' => 'money', 'align' => 'right'],
                ], 'rows' => $byTier] : null,
                $byCategory ? ['kind' => 'table', 'title' => 'By category', 'columns' => [
                    ['key' => 'category', 'label' => 'Category', 'format' => 'text'],
                    ['key' => 'registered', 'label' => 'Registered', 'format' => 'number', 'align' => 'right'],
                    ['key' => 'arrived', 'label' => 'Arrived', 'format' => 'number', 'align' => 'right'],
                    ['key' => 'rate', 'label' => 'Turnout', 'format' => 'percent', 'align' => 'right'],
                ], 'rows' => $byCategory] : null,
                ['kind' => 'table', 'title' => 'The register',
                    'note' => count($rows) === 2000 ? 'The first 2,000 by name. Export for the rest.' : null,
                    'columns' => [
                        ['key' => 'name', 'label' => 'Name', 'format' => 'text'],
                        ['key' => 'email', 'label' => 'Email', 'format' => 'text'],
                        ['key' => 'phone', 'label' => 'Phone', 'format' => 'text'],
                        ['key' => 'category', 'label' => 'Category', 'format' => 'text'],
                        ['key' => 'paid', 'label' => 'Paid', 'format' => 'money', 'align' => 'right'],
                        ['key' => 'arrived', 'label' => 'Arrived', 'format' => 'text'],
                        ['key' => 'arrived_at', 'label' => 'Scanned at', 'format' => 'datetime'],
                    ],
                    'rows' => $rows],
            ],
        ];
    }

    protected function reportTurnout(array $scope, bool $organiser): array
    {
        $event = $scope['event'];
        $people = $this->attendeesQuery($scope);
        $registered = (clone $people)->count();
        $arrived = (clone $people)->whereNotNull('checked_in_at')->count();

        $scans = fn () => CheckIn::query()->where('event_id', $event->id);
        $accepted = $scans()->where('result', 'accepted')->count();
        $rejected = $scans()->where('result', '!=', 'accepted')->count();

        // Bucketed in PHP: hour extraction differs between MySQL and SQLite,
        // and a door's worth of scans is a small set anyway.
        $hours = [];

        $scans()->where('result', 'accepted')
            ->select('id', 'scanned_at')
            ->orderBy('id')
            ->chunk(2000, function ($rows) use (&$hours) {
                foreach ($rows as $row) {
                    if (! $row->scanned_at) {
                        continue;
                    }

                    $key = Carbon::parse($row->scanned_at)->timezone('Africa/Nairobi')->format('D j M, H:00');
                    $hours[$key] = ($hours[$key] ?? 0) + 1;
                }
            });

        $byResult = $scans()
            ->selectRaw('result, COUNT(*) as scans')
            ->groupBy('result')
            ->orderByDesc('scans')
            ->get()
            ->map(fn ($r) => ['result' => ucfirst(str_replace('_', ' ', $r->result)), 'scans' => (int) $r->scans])
            ->all();

        $notes = [];

        if ($registered >= 20 && $accepted === 0) {
            $notes[] = "Nothing was ever scanned for this event, yet {$registered} guests are on the list. The door "
                .'registered people without checking them in, so there is no record of who actually came.';
        } elseif ($registered >= 20 && $arrived / max(1, $registered) < 0.1) {
            $notes[] = 'Fewer than one in ten on the list was scanned. Treat the turnout figure as a floor, not a count.';
        }

        if ($rejected > 0 && $accepted > 0 && $rejected / ($rejected + $accepted) > 0.1) {
            $notes[] = 'More than one scan in ten was turned away — usually the same ticket presented twice. '
                .'Worth knowing before the next door.';
        }

        return [
            'tiles' => [
                ['label' => 'Turnout', 'value' => $registered ? round(100 * $arrived / $registered, 1) : null,
                    'format' => 'percent', 'hint' => "{$arrived} of {$registered} on the list"],
                ['label' => 'No-shows', 'value' => max(0, $registered - $arrived), 'format' => 'number'],
                ['label' => 'Scans accepted', 'value' => $accepted, 'format' => 'number'],
                ['label' => 'Scans turned away', 'value' => $rejected, 'format' => 'number',
                    'hint' => $rejected > 0 ? 'Duplicates, wrong event or unknown codes' : 'None'],
            ],
            'sections' => [
                $hours ? [
                    'kind' => 'bars',
                    'title' => 'Arrivals by the hour',
                    'note' => 'Nairobi time. The peak is the hour to staff the door for.',
                    'bar' => 'arrivals',
                    'columns' => [
                        ['key' => 'hour', 'label' => 'Hour', 'format' => 'text'],
                        ['key' => 'arrivals', 'label' => 'Arrivals', 'format' => 'number', 'align' => 'right'],
                    ],
                    'rows' => collect($hours)->map(fn ($v, $k) => ['hour' => $k, 'arrivals' => $v])->values()->all(),
                ] : null,
                $byResult ? ['kind' => 'table', 'title' => 'Scan results', 'columns' => [
                    ['key' => 'result', 'label' => 'Result', 'format' => 'text'],
                    ['key' => 'scans', 'label' => 'Scans', 'format' => 'number', 'align' => 'right'],
                ], 'rows' => $byResult] : null,
                $notes ? ['kind' => 'notes', 'title' => 'Read this before quoting the turnout', 'notes' => $notes] : null,
            ],
        ];
    }

    protected function reportBuyers(array $scope, bool $organiser): array
    {
        $paid = $this->paid($scope);
        $total = round((float) (clone $paid)->sum('total'), 2);
        $orders = (clone $paid)->count();
        $buyers = (clone $paid)->distinct()->count('buyer_phone');

        $rows = (clone $paid)
            ->selectRaw('orders.buyer_name, orders.buyer_phone, orders.buyer_email,
                COUNT(*) as orders, SUM(orders.total) as spent, MAX(orders.paid_at) as last_bought')
            ->groupBy('orders.buyer_name', 'orders.buyer_phone', 'orders.buyer_email')
            ->orderByDesc('spent')
            ->limit(500)
            ->get()
            ->map(fn ($r) => [
                'buyer' => $r->buyer_name,
                'phone' => $r->buyer_phone,
                'email' => $r->buyer_email,
                'orders' => (int) $r->orders,
                'spent' => round((float) $r->spent, 2),
                'last_bought' => $r->last_bought,
            ])->all();

        $repeat = count(array_filter($rows, fn ($r) => $r['orders'] > 1));

        return [
            'tiles' => [
                ['label' => 'Buyers', 'value' => $buyers, 'format' => 'number', 'hint' => 'Distinct phone numbers'],
                ['label' => 'Spend per buyer', 'value' => $buyers ? round($total / $buyers, 2) : 0, 'format' => 'money'],
                ['label' => 'Bought more than once', 'value' => $repeat, 'format' => 'number',
                    'hint' => $rows ? round(100 * $repeat / count($rows), 1).'% of those listed' : null],
                ['label' => 'Tickets per order', 'value' => $orders
                    ? round($this->ticketsQuery($scope)->count() / $orders, 2) : 0, 'format' => 'number'],
            ],
            'sections' => [[
                'kind' => 'table',
                'title' => 'Who spent the most',
                'note' => count($rows) === 500 ? 'Top 500 by spend. Export for the rest.' : null,
                'columns' => [
                    ['key' => 'buyer', 'label' => 'Buyer', 'format' => 'text'],
                    ['key' => 'phone', 'label' => 'Phone', 'format' => 'text'],
                    ['key' => 'email', 'label' => 'Email', 'format' => 'text'],
                    ['key' => 'orders', 'label' => 'Orders', 'format' => 'number', 'align' => 'right'],
                    ['key' => 'spent', 'label' => 'Spent', 'format' => 'money', 'align' => 'right'],
                    ['key' => 'last_bought', 'label' => 'Last bought', 'format' => 'datetime'],
                ],
                'rows' => $rows,
            ]],
        ];
    }

    protected function reportOrganisers(array $scope, bool $organiser): array
    {
        $rows = Order::query()
            ->leftJoin('tenants', 'tenants.id', '=', 'orders.tenant_id')
            ->unless($scope['all_time'], fn ($q) => $q->whereBetween('orders.created_at', [$scope['from'], $scope['to']]))
            ->selectRaw('orders.tenant_id, tenants.organization_name as organiser,
                COUNT(DISTINCT orders.event_id) as events,
                SUM(CASE WHEN orders.status = ? THEN 1 ELSE 0 END) as paid,
                SUM(CASE WHEN orders.status = ? THEN orders.total ELSE 0 END) as gross,
                SUM(CASE WHEN orders.status = ? AND orders.provider = ? THEN orders.total ELSE 0 END) as cash,
                MAX(orders.paid_at) as last_sale', ['paid', 'paid', 'paid', 'cash'])
            ->groupBy('orders.tenant_id', 'tenants.organization_name')
            ->orderByDesc('gross')
            ->limit(300)
            ->get();

        $fees = WalletEntry::query()
            ->where('type', WalletEntry::PLATFORM_FEE)
            ->selectRaw('tenant_id, SUM(-amount) as fees')
            ->groupBy('tenant_id')
            ->pluck('fees', 'tenant_id');

        $table = $rows->map(fn ($r) => [
            'organiser' => $r->organiser,
            'events' => (int) $r->events,
            'paid' => (int) $r->paid,
            'gross' => round((float) $r->gross, 2),
            'cash' => round((float) $r->cash, 2),
            'fees' => round((float) ($fees[$r->tenant_id] ?? 0), 2),
            'last_sale' => $r->last_sale,
        ])->all();

        $selling = count(array_filter($table, fn ($r) => $r['gross'] > 0));

        return [
            'tiles' => [
                ['label' => 'Organisers with checkouts', 'value' => count($table), 'format' => 'number'],
                ['label' => 'Organisers that sold', 'value' => $selling, 'format' => 'number',
                    'hint' => $table ? round(100 * $selling / count($table)).'% of them' : null],
                ['label' => 'Gross across all', 'value' => round(array_sum(array_column($table, 'gross')), 2),
                    'format' => 'money'],
                ['label' => 'Tikooh earned', 'value' => round(array_sum(array_column($table, 'fees')), 2),
                    'format' => 'money'],
            ],
            'sections' => [[
                'kind' => 'table',
                'title' => 'League table',
                'columns' => [
                    ['key' => 'organiser', 'label' => 'Organiser', 'format' => 'text'],
                    ['key' => 'events', 'label' => 'Events', 'format' => 'number', 'align' => 'right'],
                    ['key' => 'paid', 'label' => 'Paid orders', 'format' => 'number', 'align' => 'right'],
                    ['key' => 'gross', 'label' => 'Gross', 'format' => 'money', 'align' => 'right'],
                    ['key' => 'cash', 'label' => 'Of it, door cash', 'format' => 'money', 'align' => 'right'],
                    ['key' => 'fees', 'label' => 'Tikooh earned', 'format' => 'money', 'align' => 'right'],
                    ['key' => 'last_sale', 'label' => 'Last sale', 'format' => 'datetime'],
                ],
                'rows' => $table,
            ]],
        ];
    }

    // ── Shared sections ─────────────────────────────────────────────────────

    protected function tiersSection(array $scope): ?array
    {
        $rows = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', 'paid')
            ->when($scope['event'], fn ($q, $e) => $q->where('orders.event_id', $e->id))
            ->when(! $scope['event'] && $scope['tenant'], fn ($q) => $q->where('orders.tenant_id', $scope['tenant']->id))
            ->unless($scope['all_time'], fn ($q) => $q->whereBetween('orders.created_at', [$scope['from'], $scope['to']]))
            ->selectRaw('order_items.tier_name, SUM(order_items.quantity) as sold,
                SUM(order_items.subtotal) as gross, AVG(order_items.unit_price) as price')
            ->groupBy('order_items.tier_name')
            ->orderByDesc('gross')
            ->limit(50)
            ->get()
            ->map(fn ($r) => [
                'tier' => $r->tier_name,
                'sold' => (int) $r->sold,
                'price' => round((float) $r->price, 2),
                'gross' => round((float) $r->gross, 2),
            ])->all();

        return $rows ? [
            'kind' => 'bars',
            'title' => 'What sold',
            'bar' => 'gross',
            'columns' => [
                ['key' => 'tier', 'label' => 'Ticket', 'format' => 'text'],
                ['key' => 'sold', 'label' => 'Sold', 'format' => 'number', 'align' => 'right'],
                ['key' => 'price', 'label' => 'Price', 'format' => 'money', 'align' => 'right'],
                ['key' => 'gross', 'label' => 'Gross', 'format' => 'money', 'align' => 'right'],
            ],
            'rows' => $rows,
        ] : null;
    }

    protected function channelSection(array $scope): ?array
    {
        $rows = $this->paid($scope)
            ->selectRaw('orders.provider, COUNT(*) as orders, SUM(orders.total) as gross')
            ->groupBy('orders.provider')
            ->orderByDesc('gross')
            ->get()
            ->map(fn ($r) => [
                'method' => $this->methodName($r->provider),
                'orders' => (int) $r->orders,
                'gross' => round((float) $r->gross, 2),
            ])->all();

        return $rows ? [
            'kind' => 'bars',
            'title' => 'How the money arrived',
            'bar' => 'gross',
            'columns' => [
                ['key' => 'method', 'label' => 'Method', 'format' => 'text'],
                ['key' => 'orders', 'label' => 'Orders', 'format' => 'number', 'align' => 'right'],
                ['key' => 'gross', 'label' => 'Collected', 'format' => 'money', 'align' => 'right'],
            ],
            'rows' => $rows,
        ] : null;
    }

    protected function dailySection(array $scope): ?array
    {
        $days = [];

        $this->paid($scope)
            ->whereNotNull('orders.paid_at')
            ->select('orders.id', 'orders.paid_at', 'orders.total')
            ->orderBy('orders.id')
            ->chunk(2000, function ($rows) use (&$days) {
                foreach ($rows as $row) {
                    $key = $row->paid_at->timezone('Africa/Nairobi')->format('Y-m-d');
                    $days[$key] = round(($days[$key] ?? 0) + (float) $row->total, 2);
                }
            });

        if (count($days) < 2) {
            return null;
        }

        ksort($days);

        return [
            'kind' => 'timeseries',
            'title' => 'Taken per day',
            'columns' => [
                ['key' => 'day', 'label' => 'Day', 'format' => 'date'],
                ['key' => 'gross', 'label' => 'Collected', 'format' => 'money', 'align' => 'right'],
            ],
            'rows' => collect($days)->map(fn ($v, $k) => ['day' => $k, 'gross' => $v])->values()->all(),
        ];
    }

    protected function methodName(?string $provider): string
    {
        return match ($provider) {
            'cash' => 'Cash at the door',
            'mpesa' => 'M-Pesa',
            'kopokopo' => 'Kopo Kopo',
            'free' => 'Free tickets',
            'complimentary' => 'Complimentary',
            null, '' => 'Unknown',
            default => ucfirst($provider),
        };
    }

    protected function attendeesQuery(array $scope)
    {
        return Attendee::query()
            ->when($scope['event'], fn ($q, $e) => $q->where('attendees.event_id', $e->id))
            ->when(! $scope['event'] && $scope['tenant'], fn ($q) => $q->where('attendees.tenant_id', $scope['tenant']->id));
    }

    protected function ticketsQuery(array $scope)
    {
        return Ticket::query()
            ->when($scope['event'], fn ($q, $e) => $q->where('tickets.event_id', $e->id))
            ->when(! $scope['event'] && $scope['tenant'], fn ($q) => $q->where('tickets.tenant_id', $scope['tenant']->id));
    }
}
