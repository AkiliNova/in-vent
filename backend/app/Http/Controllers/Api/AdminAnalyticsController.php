<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendee;
use App\Models\Event;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Ticket;
use App\Models\WalletEntry;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What the platform actually earned, per event, and the exports behind it.
 *
 * Two things make this harder than a SUM over orders, and both are load-bearing
 * here:
 *
 * 1. `orders.fee_amount` is always zero. The platform fee exists only as a row
 *    in `wallet_entries`, so every revenue figure on this screen reads from the
 *    ledger, not from the order.
 * 2. Cash taken at the door is a paid order that Tikooh never held. It belongs
 *    in gross (the organiser sold it through Tikooh) but never in what Tikooh
 *    can pay out, so the two are reported apart everywhere.
 */
class AdminAnalyticsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'tenant_id' => ['sometimes', 'integer'],
            'event_id' => ['sometimes', 'integer'],
        ]);

        // Nairobi days, stored as UTC: a sale at 01:00 local belongs to that
        // morning, not to the night before.
        $from = isset($filters['from'])
            ? Carbon::parse($filters['from'], 'Africa/Nairobi')->startOfDay()->utc()
            : now('Africa/Nairobi')->startOfDay()->subDays(89)->utc();
        $to = isset($filters['to'])
            ? Carbon::parse($filters['to'], 'Africa/Nairobi')->endOfDay()->utc()
            : now()->utc();

        return TenantContext::withoutScoping(function () use ($filters, $from, $to) {
            $scope = fn () => Order::query()
                ->whereBetween('orders.created_at', [$from, $to])
                ->when($filters['tenant_id'] ?? null, fn ($q, $id) => $q->where('orders.tenant_id', $id))
                ->when($filters['event_id'] ?? null, fn ($q, $id) => $q->where('orders.event_id', $id));

            return response()->json([
                'range' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
                'totals' => $this->totals($scope, $filters, $from, $to),
                'channels' => $this->channels($scope),
                'daily' => $this->daily($scope),
                'events' => $this->events($filters, $from, $to),
            ]);
        });
    }

    /** One event, in the detail a post-mortem needs. */
    public function event(Request $request, Event $event): JsonResponse
    {
        return TenantContext::withoutScoping(function () use ($event) {
            $orders = fn () => Order::query()->where('orders.event_id', $event->id);
            $paid = fn () => $orders()->where('orders.status', 'paid');

            $tiers = DB::table('order_items')
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('orders.event_id', $event->id)
                ->where('orders.status', 'paid')
                ->selectRaw('order_items.tier_name, SUM(order_items.quantity) as sold,
                    SUM(order_items.subtotal) as gross, AVG(order_items.unit_price) as avg_price')
                ->groupBy('order_items.tier_name')
                ->orderByDesc('gross')
                ->get()
                ->map(fn ($r) => [
                    'tier' => $r->tier_name,
                    'sold' => (int) $r->sold,
                    'gross' => round((float) $r->gross, 2),
                    'avg_price' => round((float) $r->avg_price, 2),
                ]);

            $capacity = (int) ($event->capacity ?: DB::table('ticket_tiers')
                ->where('event_id', $event->id)->sum('capacity'));

            $attendees = Attendee::query()->where('event_id', $event->id);

            return response()->json([
                'event' => [
                    'id' => $event->id,
                    'uuid' => $event->uuid,
                    'title' => $event->title,
                    'start_date' => $event->start_date?->toIso8601String(),
                    'status' => $event->status,
                    'capacity' => $capacity ?: null,
                ],
                'money' => [
                    'gross' => round((float) (clone $paid())->sum('total'), 2),
                    'cash' => round((float) (clone $paid())->where('provider', 'cash')->sum('total'), 2),
                    'fees' => $this->feesFor([$event->id])[$event->id] ?? 0.0,
                    'paid_out' => round((float) Payout::query()
                        ->where('event_id', $event->id)->where('status', 'paid')->sum('net_amount'), 2),
                ],
                'orders' => [
                    'started' => (clone $orders())->count(),
                    'paid' => (clone $paid())->count(),
                    'lost' => (clone $orders())->whereIn('status', ['failed', 'expired', 'cancelled'])->count(),
                    'pending' => (clone $orders())->where('status', 'pending')->count(),
                    'avg_value' => round((float) (clone $paid())->avg('total') ?: 0, 2),
                    'buyers' => (clone $paid())->distinct()->count('buyer_phone'),
                ],
                'door' => [
                    'tickets' => Ticket::query()->where('event_id', $event->id)->count(),
                    'attendees' => (clone $attendees)->count(),
                    'checked_in' => (clone $attendees)->whereNotNull('checked_in_at')->count(),
                ],
                'tiers' => $tiers,
                'daily' => $this->daily(fn () => $orders()),
            ]);
        });
    }

    /**
     * CSV, streamed. Exports exist so a figure on a screen can be argued with:
     * every row carries the reference and the fee that was actually charged,
     * not one recomputed from today's rate.
     */
    public function export(Request $request, string $kind): StreamedResponse
    {
        $filters = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'tenant_id' => ['sometimes', 'integer'],
            'event_id' => ['sometimes', 'integer'],
        ]);

        $from = isset($filters['from'])
            ? Carbon::parse($filters['from'], 'Africa/Nairobi')->startOfDay()->utc()
            : now()->subYears(5);
        $to = isset($filters['to'])
            ? Carbon::parse($filters['to'], 'Africa/Nairobi')->endOfDay()->utc()
            : now();

        $name = 'tikooh-'.$kind.'-'.now('Africa/Nairobi')->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($kind, $filters, $from, $to) {
            $out = fopen('php://output', 'w');

            TenantContext::withoutScoping(fn () => match ($kind) {
                'orders' => $this->exportOrders($out, $filters, $from, $to),
                'events' => $this->exportEvents($out, $filters, $from, $to),
                'payouts' => $this->exportPayouts($out, $filters, $from, $to),
                'ledger' => $this->exportLedger($out, $filters, $from, $to),
                default => fputcsv($out, ["Nothing to export for '{$kind}'."]),
            });

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ── Totals and breakdowns ───────────────────────────────────────────────

    protected function totals(callable $scope, array $filters, $from, $to): array
    {
        $paid = (clone $scope())->where('orders.status', 'paid');
        $paidCount = (clone $paid)->count();
        $lost = (clone $scope())->whereIn('orders.status', ['failed', 'expired', 'cancelled'])->count();

        $gross = round((float) (clone $paid)->sum('total'), 2);
        $cash = round((float) (clone $paid)->where('orders.provider', 'cash')->sum('total'), 2);

        $fees = round((float) WalletEntry::query()
            ->where('wallet_entries.type', WalletEntry::PLATFORM_FEE)
            ->whereBetween('wallet_entries.created_at', [$from, $to])
            ->when($filters['tenant_id'] ?? null, fn ($q, $id) => $q->where('wallet_entries.tenant_id', $id))
            ->when($filters['event_id'] ?? null, fn ($q, $id) => $q->where('wallet_entries.event_id', $id))
            ->sum('amount'), 2);

        return [
            'gross' => $gross,
            // Money Tikooh actually held, and so can pay out.
            'online' => round($gross - $cash, 2),
            'cash' => $cash,
            'fees' => abs($fees),
            // What the fee works out to across everything sold. The headline
            // rate and this number part company as soon as any organiser is on
            // their own rate, or collects into their own till.
            'effective_rate' => $gross > 0 ? round(abs($fees) / $gross * 100, 2) : null,
            'owed_to_organisers' => round((float) WalletEntry::query()
                ->when($filters['tenant_id'] ?? null, fn ($q, $id) => $q->where('tenant_id', $id))
                ->sum('amount'), 2),
            'orders_paid' => $paidCount,
            'orders_lost' => $lost,
            'orders_pending' => (clone $scope())->where('orders.status', 'pending')->count(),
            'conversion' => $paidCount + $lost > 0 ? round(100 * $paidCount / ($paidCount + $lost), 1) : null,
            'avg_order' => $paidCount ? round($gross / $paidCount, 2) : 0.0,
            'buyers' => (clone $paid)->distinct()->count('buyer_phone'),
            'events_selling' => (clone $paid)->distinct()->count('orders.event_id'),
        ];
    }

    /** How the money came in. The split that decides what can be paid out. */
    protected function channels(callable $scope): array
    {
        return (clone $scope())
            ->where('orders.status', 'paid')
            ->selectRaw('orders.provider, COUNT(*) as orders, SUM(orders.total) as gross')
            ->groupBy('orders.provider')
            ->orderByDesc('gross')
            ->get()
            ->map(fn ($r) => [
                'provider' => $r->provider ?: 'unknown',
                'orders' => (int) $r->orders,
                'gross' => round((float) $r->gross, 2),
                'held_by_tikooh' => ! in_array($r->provider, ['cash', 'complimentary'], true),
            ])
            ->all();
    }

    /** Paid orders by Nairobi day. */
    protected function daily(callable $scope): array
    {
        $day = $this->nairobiDay('orders.paid_at');

        return (clone $scope())
            ->where('orders.status', 'paid')
            ->whereNotNull('orders.paid_at')
            ->selectRaw("{$day} as day, COUNT(*) as orders, SUM(orders.total) as gross,
                SUM(CASE WHEN orders.provider = ? THEN orders.total ELSE 0 END) as cash", ['cash'])
            ->groupByRaw($day)
            ->orderByRaw($day)
            ->get()
            ->map(fn ($r) => [
                'day' => (string) $r->day,
                'orders' => (int) $r->orders,
                'gross' => round((float) $r->gross, 2),
                'cash' => round((float) $r->cash, 2),
            ])
            ->all();
    }

    /**
     * Every event that saw an order in the window, with the figures an event
     * is judged on. Built from four grouped queries rather than one join, so
     * tickets and attendees cannot multiply the money.
     */
    protected function events(array $filters, $from, $to): array
    {
        $rows = Order::query()
            ->join('events', 'events.id', '=', 'orders.event_id')
            ->leftJoin('tenants', 'tenants.id', '=', 'orders.tenant_id')
            ->whereBetween('orders.created_at', [$from, $to])
            ->when($filters['tenant_id'] ?? null, fn ($q, $id) => $q->where('orders.tenant_id', $id))
            ->when($filters['event_id'] ?? null, fn ($q, $id) => $q->where('orders.event_id', $id))
            ->selectRaw('orders.event_id, events.uuid, events.title, events.start_date,
                events.capacity, events.status as event_status, tenants.id as tenant_id, tenants.organization_name as organiser,
                COUNT(*) as started,
                SUM(CASE WHEN orders.status = ? THEN 1 ELSE 0 END) as paid,
                SUM(CASE WHEN orders.status IN (?, ?, ?) THEN 1 ELSE 0 END) as lost,
                SUM(CASE WHEN orders.status = ? THEN orders.total ELSE 0 END) as gross,
                SUM(CASE WHEN orders.status = ? AND orders.provider = ? THEN orders.total ELSE 0 END) as cash,
                MAX(orders.paid_at) as last_sale',
                ['paid', 'failed', 'expired', 'cancelled', 'paid', 'paid', 'cash'])
            ->groupBy(
                'orders.event_id', 'events.uuid', 'events.title', 'events.start_date',
                'events.status', 'events.capacity', 'tenants.id', 'tenants.organization_name'
            )
            ->orderByDesc('gross')
            ->limit(300)
            ->get();

        $ids = $rows->pluck('event_id')->filter()->all();

        if (! $ids) {
            return [];
        }

        $fees = $this->feesFor($ids);
        $tickets = Ticket::query()->whereIn('event_id', $ids)
            ->selectRaw('event_id, COUNT(*) as n')->groupBy('event_id')->pluck('n', 'event_id');
        $attendees = Attendee::query()->whereIn('event_id', $ids)
            ->selectRaw('event_id, COUNT(*) as n, SUM(CASE WHEN checked_in_at IS NULL THEN 0 ELSE 1 END) as seen')
            ->groupBy('event_id')->get()->keyBy('event_id');
        $tierCapacity = DB::table('ticket_tiers')->whereIn('event_id', $ids)
            ->selectRaw('event_id, SUM(capacity) as cap')->groupBy('event_id')->pluck('cap', 'event_id');

        return $rows->map(function ($r) use ($fees, $tickets, $attendees, $tierCapacity) {
            $gross = round((float) $r->gross, 2);
            $cash = round((float) $r->cash, 2);
            $paid = (int) $r->paid;
            $lost = (int) $r->lost;
            $capacity = (int) ($r->capacity ?: ($tierCapacity[$r->event_id] ?? 0));
            $issued = (int) ($tickets[$r->event_id] ?? 0);
            $here = $attendees[$r->event_id] ?? null;
            $registered = (int) ($here->n ?? 0);
            $seen = (int) ($here->seen ?? 0);

            return [
                'event_id' => (int) $r->event_id,
                'uuid' => $r->uuid,
                'title' => $r->title,
                'organiser' => $r->organiser,
                'tenant_id' => $r->tenant_id ? (int) $r->tenant_id : null,
                'start_date' => $r->start_date,
                'status' => $r->event_status,
                'gross' => $gross,
                'online' => round($gross - $cash, 2),
                'cash' => $cash,
                'fees' => $fees[$r->event_id] ?? 0.0,
                'effective_rate' => $gross > 0 ? round(($fees[$r->event_id] ?? 0) / $gross * 100, 2) : null,
                'orders_started' => (int) $r->started,
                'orders_paid' => $paid,
                'conversion' => $paid + $lost > 0 ? round(100 * $paid / ($paid + $lost), 1) : null,
                'avg_order' => $paid ? round($gross / $paid, 2) : 0.0,
                'tickets' => $issued,
                'capacity' => $capacity ?: null,
                'sell_through' => $capacity > 0 ? round(100 * $issued / $capacity, 1) : null,
                'registered' => $registered,
                'checked_in' => $seen,
                'check_in_rate' => $registered > 0 ? round(100 * $seen / $registered, 1) : null,
                'last_sale' => $r->last_sale,
            ];
        })->all();
    }

    /** Fee actually charged per event, read from the ledger. */
    protected function feesFor(array $eventIds): array
    {
        return WalletEntry::query()
            ->whereIn('event_id', $eventIds)
            ->where('type', WalletEntry::PLATFORM_FEE)
            ->selectRaw('event_id, SUM(-amount) as fees')
            ->groupBy('event_id')
            ->pluck('fees', 'event_id')
            ->map(fn ($v) => round((float) $v, 2))
            ->all();
    }

    // ── CSV writers ─────────────────────────────────────────────────────────

    /** @param  resource  $out */
    protected function exportOrders($out, array $filters, $from, $to): void
    {
        fputcsv($out, [
            'Reference', 'Paid at', 'Status', 'Provider', 'Organiser', 'Event', 'Event date',
            'Buyer', 'Phone', 'Email', 'Tickets', 'Subtotal', 'Discount', 'Total',
            'Platform fee', 'Fee rate %', 'Currency',
        ]);

        Order::query()
            ->leftJoin('events', 'events.id', '=', 'orders.event_id')
            ->leftJoin('tenants', 'tenants.id', '=', 'orders.tenant_id')
            ->whereBetween('orders.created_at', [$from, $to])
            ->when($filters['tenant_id'] ?? null, fn ($q, $id) => $q->where('orders.tenant_id', $id))
            ->when($filters['event_id'] ?? null, fn ($q, $id) => $q->where('orders.event_id', $id))
            ->select('orders.*')
            ->selectRaw('events.title as event_title, events.start_date as event_date,
                tenants.organization_name as organiser')
            ->withCount('tickets')
            // The fee as charged, and the rate it was struck at. Recomputing it
            // from today's rate would quietly rewrite every old statement.
            ->addSelect(['fee_charged' => WalletEntry::query()
                ->selectRaw('COALESCE(-SUM(amount), 0)')
                ->whereColumn('order_id', 'orders.id')
                ->where('type', WalletEntry::PLATFORM_FEE)])
            ->addSelect(['fee_rate' => WalletEntry::query()
                ->selectRaw('MAX(fee_percent)')
                ->whereColumn('order_id', 'orders.id')
                ->where('type', WalletEntry::PLATFORM_FEE)])
            ->orderBy('orders.id')
            ->chunk(500, function ($orders) use ($out) {
                foreach ($orders as $o) {
                    fputcsv($out, [
                        $o->reference,
                        $o->paid_at?->toDateTimeString(),
                        $o->status,
                        $o->provider,
                        $o->organiser,
                        $o->event_title,
                        $o->event_date,
                        $o->buyer_name,
                        $o->buyer_phone,
                        $o->buyer_email,
                        $o->tickets_count,
                        $o->subtotal,
                        $o->discount_amount,
                        $o->total,
                        number_format((float) $o->fee_charged, 2, '.', ''),
                        $o->fee_rate === null ? null : number_format((float) $o->fee_rate, 2, '.', ''),
                        $o->currency,
                    ]);
                }
            });
    }

    /** @param  resource  $out */
    protected function exportEvents($out, array $filters, $from, $to): void
    {
        fputcsv($out, [
            'Event', 'Organiser', 'Event date', 'Status', 'Gross', 'Online', 'Cash at door',
            'Platform fee', 'Effective rate %', 'Orders started', 'Orders paid', 'Conversion %',
            'Avg order', 'Tickets', 'Capacity', 'Sell-through %', 'Registered', 'Checked in', 'Check-in %',
        ]);

        foreach ($this->events($filters, $from, $to) as $row) {
            fputcsv($out, [
                $row['title'], $row['organiser'], $row['start_date'], $row['status'],
                $row['gross'], $row['online'], $row['cash'], $row['fees'], $row['effective_rate'],
                $row['orders_started'], $row['orders_paid'], $row['conversion'], $row['avg_order'],
                $row['tickets'], $row['capacity'], $row['sell_through'],
                $row['registered'], $row['checked_in'], $row['check_in_rate'],
            ]);
        }
    }

    /** @param  resource  $out */
    protected function exportPayouts($out, array $filters, $from, $to): void
    {
        fputcsv($out, [
            'Payout', 'Organiser', 'Event', 'Status', 'Method', 'Destination', 'Account',
            'Gross', 'Net sent', 'Currency', 'Requested', 'Approved', 'Paid', 'M-Pesa receipt',
            'Approved by', 'Result', 'Notes',
        ]);

        Payout::query()
            ->leftJoin('tenants', 'tenants.id', '=', 'payouts.tenant_id')
            ->leftJoin('events', 'events.id', '=', 'payouts.event_id')
            ->leftJoin('users', 'users.id', '=', 'payouts.approved_by')
            ->whereBetween('payouts.created_at', [$from, $to])
            ->when($filters['tenant_id'] ?? null, fn ($q, $id) => $q->where('payouts.tenant_id', $id))
            ->when($filters['event_id'] ?? null, fn ($q, $id) => $q->where('payouts.event_id', $id))
            ->select('payouts.*')
            ->selectRaw('tenants.organization_name as organiser, events.title as event_title,
                users.name as approver')
            ->orderBy('payouts.id')
            ->chunk(500, function ($payouts) use ($out) {
                foreach ($payouts as $p) {
                    fputcsv($out, [
                        $p->id, $p->organiser, $p->event_title, $p->status,
                        $p->payment_method, $p->destination_type, $p->destination_account,
                        $p->gross_amount, $p->net_amount, $p->currency,
                        $p->created_at?->toDateTimeString(),
                        $p->approved_at?->toDateTimeString(),
                        $p->paid_at?->toDateTimeString(),
                        $p->mpesa_receipt, $p->approver, $p->result_desc, $p->notes,
                    ]);
                }
            });
    }

    /**
     * The ledger itself. Every row carries the rate and base it was struck on,
     * so a statement can be checked without trusting any current setting.
     *
     * @param  resource  $out
     */
    protected function exportLedger($out, array $filters, $from, $to): void
    {
        fputcsv($out, [
            'Entry', 'Date', 'Organiser', 'Event', 'Order', 'Payout', 'Type',
            'Amount', 'Fee rate %', 'Charged on', 'Currency', 'Description',
        ]);

        WalletEntry::query()
            ->leftJoin('tenants', 'tenants.id', '=', 'wallet_entries.tenant_id')
            ->leftJoin('events', 'events.id', '=', 'wallet_entries.event_id')
            ->leftJoin('orders', 'orders.id', '=', 'wallet_entries.order_id')
            ->whereBetween('wallet_entries.created_at', [$from, $to])
            ->when($filters['tenant_id'] ?? null, fn ($q, $id) => $q->where('wallet_entries.tenant_id', $id))
            ->when($filters['event_id'] ?? null, fn ($q, $id) => $q->where('wallet_entries.event_id', $id))
            ->select('wallet_entries.*')
            ->selectRaw('tenants.organization_name as organiser, events.title as event_title,
                orders.reference as order_reference')
            ->orderBy('wallet_entries.id')
            ->chunk(1000, function ($entries) use ($out) {
                foreach ($entries as $e) {
                    fputcsv($out, [
                        $e->id,
                        $e->created_at?->toDateTimeString(),
                        $e->organiser,
                        $e->event_title,
                        $e->order_reference,
                        $e->payout_id,
                        $e->type,
                        $e->amount,
                        $e->fee_percent,
                        $e->fee_base,
                        $e->currency,
                        $e->description,
                    ]);
                }
            });
    }

    /** The Nairobi calendar day of a UTC column, in the dialect this DB speaks. */
    protected function nairobiDay(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "DATE({$column}, '+3 hours')",
            'pgsql' => "DATE({$column} + INTERVAL '3 hours')",
            default => "DATE({$column} + INTERVAL 3 HOUR)",
        };
    }
}
