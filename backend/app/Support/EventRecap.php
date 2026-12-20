<?php

namespace App\Support;

use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\WalletEntry;

/**
 * How an event actually did, in the numbers an organiser cares about.
 *
 * Used by the post-event email. Everything here is read unscoped, because the
 * scheduler has no tenant in context.
 */
class EventRecap
{
    /**
     * @return array{
     *     tickets: int, checked_in: int, check_in_rate: ?float, gross: float,
     *     fees: float, net: float, orders: int, avg_order: float,
     *     conversion: ?float, lost_value: float, best_tier: ?string,
     *     sell_through: ?float
     * }
     */
    public static function for(Event $event): array
    {
        return TenantContext::withoutScoping(function () use ($event) {
            $paid = Order::withoutGlobalScope('tenant')
                ->where('event_id', $event->id)
                ->where('status', 'paid');

            $orders = (clone $paid)->count();
            $gross = (float) (clone $paid)->sum('total');

            // The fee only exists as a negative wallet entry; orders.fee_amount
            // is always zero, so reading that column would report "no fees".
            $fees = -(float) WalletEntry::withoutGlobalScope('tenant')
                ->where('type', WalletEntry::PLATFORM_FEE)
                ->whereIn('order_id', (clone $paid)->select('id'))
                ->sum('amount');

            $tickets = Ticket::withoutGlobalScope('tenant')
                ->where('event_id', $event->id)
                ->whereNotNull('order_id')
                ->count();

            $checkedIn = CheckIn::withoutGlobalScope('tenant')
                ->where('event_id', $event->id)
                ->where('result', 'accepted')
                ->distinct()
                ->count('ticket_id');

            // Paid rails only: free and cash orders never meet a provider, so
            // counting them would flatter the conversion figure.
            $attempted = Order::withoutGlobalScope('tenant')
                ->where('event_id', $event->id)
                ->whereNotIn('provider', ['free', 'cash'])
                ->where('total', '>', 0);

            $settledPaid = (clone $attempted)->where('status', 'paid')->count();
            $lost = (clone $attempted)->whereIn('status', ['failed', 'expired', 'cancelled']);
            $lostCount = (clone $lost)->count();
            $settled = $settledPaid + $lostCount;

            $tiers = $event->ticketTiers()->withoutGlobalScope('tenant')->get();
            $capacity = (int) $tiers->sum('capacity');
            $sold = (int) $tiers->sum('sold');

            return [
                'tickets' => $tickets,
                'checked_in' => $checkedIn,
                'check_in_rate' => $tickets ? round(100 * $checkedIn / $tickets, 1) : null,
                'gross' => round($gross, 2),
                'fees' => round($fees, 2),
                'net' => round($gross - $fees, 2),
                'orders' => $orders,
                'avg_order' => $orders ? round($gross / $orders, 2) : 0.0,
                'conversion' => $settled ? round(100 * $settledPaid / $settled, 1) : null,
                'lost_value' => round((float) (clone $lost)->sum('total'), 2),
                'best_tier' => $tiers->sortByDesc('sold')->first()?->sold > 0
                    ? $tiers->sortByDesc('sold')->first()?->name
                    : null,
                'sell_through' => $capacity ? round(100 * $sold / $capacity, 1) : null,
            ];
        });
    }
}
