<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\WalletEntry;
use App\Services\Payments\KopokopoGateway;
use App\Support\PaymentFailure;
use App\Support\PhoneSearch;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Every payment the platform has seen, across all organisers, with the
 * references support needs to trace one: our order reference, the provider's
 * own request id, the M-Pesa receipt, the till it landed in, and — when a
 * payment did not land — the reason the provider gave.
 *
 * Super admins only (route middleware). Read-only.
 */
class AdminPaymentLedgerController extends Controller
{
    /** The payment ledger: one row per order, newest first. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'string', 'in:all,paid,pending,failed,refunded,expired,cancelled'],
            'provider' => ['sometimes', 'string', 'in:all,mpesa,kopokopo,pesapal,manual,free'],
            'tenant_id' => ['sometimes', 'integer'],
            'event_id' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer'],
        ]);

        $perPage = (int) ($data['per_page'] ?? 25);

        return TenantContext::withoutScoping(function () use ($data, $perPage) {
            $query = Order::query()
                ->with([
                    'event:id,uuid,title,start_date',
                    'tenant:id,organization_name,contact_person',
                    'payments' => fn ($q) => $q->orderByDesc('id'),
                ])
                ->withCount('tickets')
                // The fee is never written to orders.fee_amount — it is taken as a
                // negative wallet entry, so read it from there or it reads zero.
                ->select('orders.*')
                ->addSelect(['platform_fee' => WalletEntry::query()
                    ->selectRaw('COALESCE(-SUM(amount), 0)')
                    ->whereColumn('order_id', 'orders.id')
                    ->where('type', WalletEntry::PLATFORM_FEE),
                ])
                ->latest('id');

            if (($data['status'] ?? 'all') !== 'all') {
                $query->where('status', $data['status']);
            }

            if (($data['provider'] ?? 'all') !== 'all') {
                $query->where('provider', $data['provider']);
            }

            if (! empty($data['tenant_id'])) {
                $query->where('tenant_id', $data['tenant_id']);
            }

            if (! empty($data['event_id'])) {
                $query->where('event_id', $data['event_id']);
            }

            if (! empty($data['from'])) {
                $query->where('created_at', '>=', $data['from']);
            }

            if (! empty($data['to'])) {
                $query->where('created_at', '<=', $data['to'].' 23:59:59');
            }

            // One box that searches every reference a human might be holding:
            // ours, the provider's, the M-Pesa receipt, or the buyer's details.
            if ($term = trim((string) ($data['q'] ?? ''))) {
                $like = '%'.$term.'%';

                $query->where(function ($q) use ($like, $term) {
                    $q->where('reference', 'like', $like)
                        ->orWhere('pay_code', 'like', $like)
                        ->orWhere('provider_reference', 'like', $like)
                        ->orWhere('buyer_name', 'like', $like)
                        ->orWhere('buyer_email', 'like', $like)
                        ->orWhere('buyer_phone', 'like', $like)
                        ->orWhereHas('payments', fn ($p) => $p->where('provider_reference', 'like', $like));

                    // The column holds +254…, 07… and bare 7… alike, so the
                    // literal match above finds one shape and misses the others.
                    PhoneSearch::apply($q, $term);
                });
            }

            $page = $query->paginate($perPage);

            $page->getCollection()->transform(fn (Order $order) => $this->row($order));

            return response()->json([
                'orders' => $page,
                'totals' => $this->totals($data),
            ]);
        });
    }

    /** Everything known about one payment, found by our reference or the provider's. */
    public function show(string $reference): JsonResponse
    {
        return TenantContext::withoutScoping(function () use ($reference) {
            $order = Order::query()
                ->with([
                    'event:id,uuid,title,start_date,location_name,city',
                    'tenant:id,organization_name,contact_person,email,phone',
                    'items.ticketTier:id,name,price',
                    'payments' => fn ($q) => $q->orderByDesc('id'),
                    'tickets:id,order_id,code,holder_name,status',
                ])
                ->where('reference', $reference)
                ->orWhere('provider_reference', $reference)
                ->orWhere('pay_code', $reference)
                ->firstOrFail();

            $wallet = WalletEntry::where('order_id', $order->id)
                ->get(['id', 'type', 'amount', 'currency', 'description', 'created_at']);

            return response()->json([
                'order' => $this->row($order) + [
                    'subtotal' => (float) $order->subtotal,
                    'discount_amount' => (float) $order->discount_amount,
                    'items' => $order->items->map(fn ($i) => [
                        'tier' => $i->ticketTier?->name,
                        'unit_price' => (float) ($i->unit_price ?? $i->ticketTier?->price ?? 0),
                        'quantity' => (int) $i->quantity,
                    ]),
                    'tickets' => $order->tickets->map(fn ($t) => [
                        'code' => $t->code, 'holder_name' => $t->holder_name, 'status' => $t->status,
                    ]),
                    'expires_at' => $order->expires_at,
                    'metadata' => $order->metadata,
                ],
                // The provider's own words, attempt by attempt — including the
                // raw body, which Payment hides from ordinary responses.
                'attempts' => $order->payments->map(fn (Payment $p) => [
                    'id' => $p->id,
                    'provider' => $p->provider,
                    'provider_reference' => $p->provider_reference,
                    'provider_account' => $p->provider_account,
                    'amount' => (float) $p->amount,
                    'currency' => $p->currency,
                    'status' => $p->status,
                    'failure_reason' => $p->failure_reason,
                    'confirmed_at' => $p->confirmed_at,
                    'created_at' => $p->created_at,
                    'raw_response' => $p->raw_response,
                ]),
                'wallet_entries' => $wallet,
                // Sales into an organiser's own till never reach Tikooh, so no
                // wallet entry exists for them. Say so rather than look empty.
                'collected_directly' => KopokopoGateway::collectsDirectly($order->tenant_id)
                    && $order->provider === 'kopokopo',
            ]);
        });
    }

    /** The shape both the list and the detail screen read. */
    protected function row(Order $order): array
    {
        $settled = $order->payments->firstWhere('status', 'completed');
        $latest = $order->payments->first();

        return [
            'id' => $order->id,
            'reference' => $order->reference,
            'pay_code' => $order->pay_code,
            'status' => $order->status,
            'provider' => $order->provider,
            // What the provider calls this request (K2 incoming_payment id, or
            // Daraja CheckoutRequestID) — the id their support desk asks for.
            'provider_reference' => $order->provider_reference,
            // The M-Pesa receipt the buyer can read off their SMS.
            'receipt' => $settled?->provider_reference,
            'provider_account' => $settled?->provider_account ?? $latest?->provider_account,
            'failure_reason' => $order->status === 'paid' ? null : $latest?->failure_reason,
            'attempts_count' => $order->payments->count(),
            'total' => (float) $order->total,
            // What Tikooh kept: the wallet fee when the sale came through the
            // platform, nothing when the organiser collected into their own till.
            'fee_amount' => (float) ($order->platform_fee ?? $order->fee_amount),
            'currency' => $order->currency,
            'buyer_name' => $order->buyer_name,
            'buyer_email' => $order->buyer_email,
            'buyer_phone' => $order->buyer_phone,
            'tickets_count' => $order->tickets_count ?? $order->tickets()->count(),
            'organiser' => [
                'id' => $order->tenant_id,
                'name' => $order->tenant?->organization_name ?: $order->tenant?->contact_person,
            ],
            'event' => [
                'id' => $order->event_id,
                'uuid' => $order->event?->uuid,
                'title' => $order->event?->title,
                'start_date' => $order->event?->start_date,
            ],
            'paid_at' => $order->paid_at,
            'created_at' => $order->created_at,
        ];
    }

    /** Headline figures for whatever the filters currently select. */
    /**
     * Events to switch between on this page.
     *
     * Only events that have taken money: a payments screen listing events with
     * no payments would be mostly noise, and the admin is here to follow money
     * rather than to browse the calendar.
     */
    public function events(): JsonResponse
    {
        return TenantContext::withoutScoping(function () {
            $events = Order::query()
                ->join('events', 'events.id', '=', 'orders.event_id')
                ->leftJoin('tenants', 'tenants.id', '=', 'orders.tenant_id')
                ->selectRaw('orders.event_id, events.uuid, events.title, events.start_date, tenants.organization_name as organiser,
                    COUNT(*) as orders_count,
                    SUM(CASE WHEN orders.status = ? THEN orders.total ELSE 0 END) as gross', ['paid'])
                ->groupBy('orders.event_id', 'events.uuid', 'events.title', 'events.start_date', 'tenants.organization_name')
                ->orderByDesc('events.start_date')
                ->limit(200)
                ->get();

            return response()->json(['events' => $events->map(fn ($e) => [
                'event_id' => (int) $e->event_id,
                'uuid' => $e->uuid,
                'title' => $e->title,
                'organiser' => $e->organiser,
                'start_date' => $e->start_date,
                'orders_count' => (int) $e->orders_count,
                'gross' => (float) $e->gross,
            ])]);
        });
    }

    protected function totals(array $data): array
    {
        $scope = function () use ($data) {
            $q = Order::query();

            if (! empty($data['tenant_id'])) {
                $q->where('tenant_id', $data['tenant_id']);
            }

            if (! empty($data['event_id'])) {
                $q->where('event_id', $data['event_id']);
            }

            if (! empty($data['from'])) {
                $q->where('created_at', '>=', $data['from']);
            }

            if (! empty($data['to'])) {
                $q->where('created_at', '<=', $data['to'].' 23:59:59');
            }

            return $q;
        };

        return [
            'collected' => round((float) $scope()->where('status', 'paid')->sum('total'), 2),
            // Fees are negative wallet entries, not a column on the order.
            'fees' => round(-(float) WalletEntry::query()
                ->where('type', WalletEntry::PLATFORM_FEE)
                ->whereIn('order_id', $scope()->where('status', 'paid')->select('id'))
                ->sum('amount'), 2),
            'paid_count' => $scope()->where('status', 'paid')->count(),
            'pending_count' => $scope()->where('status', 'pending')->count(),
            'failed_count' => $scope()->whereIn('status', ['failed', 'expired', 'cancelled'])->count(),
        ];
    }

    /**
     * Where checkouts are being lost.
     *
     * The platform could already see money that arrived and was blind to money
     * that nearly did: on its biggest event to date, 64 of 236 attempted orders
     * failed — KES 73,000 of demand — and nobody knew for a fortnight. This is
     * the view that would have said so on the day.
     */
    public function conversion(Request $request): JsonResponse
    {
        $data = $request->validate([
            'days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'event_id' => ['sometimes', 'integer'],
        ]);

        $days = (int) ($data['days'] ?? 30);
        $from = now('Africa/Nairobi')->startOfDay()->subDays($days - 1)->utc();

        return TenantContext::withoutScoping(function () use ($data, $days, $from) {
            // Free and cash orders never meet a payment provider, so counting
            // them would flatter the number we are trying to watch.
            $scope = fn () => Order::query()
                ->where('created_at', '>=', $from)
                ->whereNotIn('provider', ['free', 'cash'])
                ->where(fn ($q) => $q->where('total', '>', 0))
                ->when($data['event_id'] ?? null, fn ($q, $id) => $q->where('event_id', $id));

            $paid = (clone $scope())->where('status', 'paid');
            $paidCount = (clone $paid)->count();
            $lost = (clone $scope())->whereIn('status', ['failed', 'expired', 'cancelled']);
            $lostCount = (clone $lost)->count();
            $pendingCount = (clone $scope())->where('status', 'pending')->count();

            $settled = $paidCount + $lostCount;

            return response()->json([
                'range' => ['days' => $days, 'from' => $from->toIso8601String()],

                'funnel' => [
                    'started' => (clone $scope())->count(),
                    'prompted' => (clone $scope())->where('payment_attempts', '>', 0)->count(),
                    'paid' => $paidCount,
                    'lost' => $lostCount,
                    'in_flight' => $pendingCount,
                    // Of everything that reached a conclusion, how much converted.
                    'rate' => $settled ? round(100 * $paidCount / $settled, 1) : null,
                    'collected' => round((float) (clone $paid)->sum('total'), 2),
                    // The number worth acting on: demand that asked to pay and did not.
                    'lost_value' => round((float) (clone $lost)->sum('total'), 2),
                ],

                // Grouped as the provider worded it, then translated once here
                // so the same failure is never counted under two names.
                'reasons' => $this->reasons($from, $data['event_id'] ?? null),

                'worst_events' => $this->worstEvents($from),
            ]);
        });
    }

    /** @return array<int, array{reason: string, action: string, orders: int, value: float}> */
    protected function reasons(Carbon $from, ?int $eventId): array
    {
        $rows = Payment::query()
            ->where('payments.status', 'failed')
            ->where('payments.created_at', '>=', $from)
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->when($eventId, fn ($q, $id) => $q->where('orders.event_id', $id))
            ->get(['payments.failure_reason', 'payments.amount']);

        $grouped = [];

        foreach ($rows as $row) {
            $explained = PaymentFailure::explain($row->failure_reason);
            $key = $explained['reason'];

            $grouped[$key] ??= [
                'reason' => $explained['reason'],
                'action' => $explained['action'],
                'orders' => 0,
                'value' => 0.0,
            ];
            $grouped[$key]['orders']++;
            $grouped[$key]['value'] += (float) $row->amount;
        }

        usort($grouped, fn ($a, $b) => $b['orders'] <=> $a['orders']);

        return array_map(fn ($r) => $r + ['value' => round($r['value'], 2)], $grouped);
    }

    /** Live and upcoming events converting worst, where a fix still pays. */
    protected function worstEvents(Carbon $from): array
    {
        return Order::query()
            ->selectRaw("event_id,
                SUM(status = 'paid') as paid,
                SUM(status IN ('failed','expired','cancelled')) as lost,
                SUM(CASE WHEN status IN ('failed','expired','cancelled') THEN total ELSE 0 END) as lost_value")
            ->where('created_at', '>=', $from)
            ->whereNotIn('provider', ['free', 'cash'])
            ->where('total', '>', 0)
            ->groupBy('event_id')
            ->havingRaw("SUM(status IN ('failed','expired','cancelled')) > 0")
            ->with('event:id,uuid,title,start_date,tenant_id', 'event.tenant:id,organization_name')
            ->get()
            ->map(function ($row) {
                $settled = (int) $row->paid + (int) $row->lost;

                return [
                    'event_id' => $row->event_id,
                    'uuid' => $row->event?->uuid,
                    'title' => $row->event?->title,
                    'organiser' => $row->event?->tenant?->organization_name,
                    'start_date' => $row->event?->start_date,
                    'paid' => (int) $row->paid,
                    'lost' => (int) $row->lost,
                    'lost_value' => round((float) $row->lost_value, 2),
                    'rate' => $settled ? round(100 * (int) $row->paid / $settled, 1) : null,
                ];
            })
            // Worst money lost first: a 50% rate on four orders matters less
            // than 27% on two hundred.
            ->sortByDesc('lost_value')
            ->take(10)
            ->values()
            ->all();
    }
}
