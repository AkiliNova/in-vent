<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\WalletEntry;
use App\Support\PhoneSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An organiser's own sales, with the M-Pesa receipt against each one.
 *
 * Built for the question asked at the gate: *this person says they paid — did
 * they?* The answer has to be findable from what the buyer can actually tell
 * you, which is their phone number, so that is what the search box is for.
 *
 * Deliberately narrower than the platform ledger at /admin/payments: no other
 * organiser's rows, and no raw provider callbacks (they carry the buyer's
 * hashed details and tell an organiser nothing they can act on).
 *
 * Scoping: every query is filtered on the signed-in user's tenant_id as well as
 * running under the global tenant scope. One of those is enough; both is cheap.
 */
class OrganiserSalesController extends Controller
{
    /** One row per order, newest first. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'string', 'in:all,paid,pending,failed,refunded,expired,cancelled'],
            'provider' => ['sometimes', 'string', 'in:all,mpesa,kopokopo,pesapal,cash,manual,free'],
            'event_id' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer'],
        ]);

        $tenantId = (int) $request->user()->tenant_id;

        $query = Order::query()
            ->where('orders.tenant_id', $tenantId)
            ->with([
                'event:id,uuid,title,start_date',
                'payments' => fn ($q) => $q->orderByDesc('id'),
            ])
            ->withCount('tickets')
            // The fee lives as a negative wallet entry, never in orders.fee_amount.
            ->select('orders.*')
            ->addSelect(['platform_fee' => WalletEntry::query()
                ->selectRaw('COALESCE(-SUM(amount), 0)')
                ->whereColumn('order_id', 'orders.id')
                ->where('type', WalletEntry::PLATFORM_FEE),
            ])
            ->latest('orders.id');

        if (($data['status'] ?? 'all') !== 'all') {
            $query->where('status', $data['status']);
        }

        if (($data['provider'] ?? 'all') !== 'all') {
            $query->where('provider', $data['provider']);
        }

        if (! empty($data['event_id'])) {
            $query->where('event_id', $data['event_id']);
        }

        if (! empty($data['from'])) {
            $query->where('orders.created_at', '>=', $data['from']);
        }

        if (! empty($data['to'])) {
            $query->where('orders.created_at', '<=', $data['to'].' 23:59:59');
        }

        if ($term = trim((string) ($data['q'] ?? ''))) {
            $like = '%'.$term.'%';

            $query->where(function ($q) use ($like, $term) {
                $q->where('buyer_name', 'like', $like)
                    ->orWhere('buyer_email', 'like', $like)
                    ->orWhere('buyer_phone', 'like', $like)
                    ->orWhere('reference', 'like', $like)
                    ->orWhere('pay_code', 'like', $like)
                    // The M-Pesa code off the buyer's own confirmation SMS.
                    ->orWhereHas('payments', fn ($p) => $p->where('provider_reference', 'like', $like));

                // 0712…, +254712… and bare 712… are all the same person.
                PhoneSearch::apply($q, $term);
            });
        }

        $page = $query->paginate(min(100, (int) ($data['per_page'] ?? 25)));

        $page->getCollection()->transform(fn (Order $order) => $this->row($order));

        return response()->json([
            'orders' => $page,
            'totals' => $this->totals($tenantId, $data),
            // So the screen can be honest about what the figures mean.
            'fee_percent' => $request->user()->tenant?->feePercent() ?? (float) config('tikooh.platform_fee_percent'),
        ]);
    }

    /** One sale in full, found by our reference, the pay code or the receipt. */
    public function show(Request $request, string $reference): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;

        $order = Order::query()
            ->where('orders.tenant_id', $tenantId)
            ->with([
                'event:id,uuid,title,start_date,location_name,city',
                'items.ticketTier:id,name,price',
                'payments' => fn ($q) => $q->orderByDesc('id'),
                'tickets:id,order_id,code,holder_name,status',
            ])
            ->where(fn ($q) => $q->where('reference', $reference)
                ->orWhere('pay_code', $reference)
                ->orWhereHas('payments', fn ($p) => $p->where('provider_reference', $reference)))
            ->firstOrFail();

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
            ],
            // Attempt by attempt, in plain words — without the raw callback.
            'attempts' => $order->payments->map(fn (Payment $p) => [
                'provider' => $p->provider,
                'amount' => (float) $p->amount,
                'status' => $p->status,
                'receipt' => $p->status === 'completed' ? $p->provider_reference : null,
                'failure_reason' => $p->failure_reason,
                'confirmed_at' => $p->confirmed_at,
                'created_at' => $p->created_at,
            ]),
        ]);
    }

    /** The shape both the list and the detail screen read. */
    protected function row(Order $order): array
    {
        $settled = $order->payments->firstWhere('status', 'completed');
        $latest = $order->payments->first();

        return [
            'reference' => $order->reference,
            'pay_code' => $order->pay_code,
            'status' => $order->status,
            'provider' => $order->provider,
            // What the buyer can read off their M-Pesa SMS — the one thing
            // that settles an argument at the gate.
            'receipt' => $settled?->provider_reference,
            'failure_reason' => $order->status === 'paid' ? null : $latest?->failure_reason,
            'total' => (float) $order->total,
            'fee_amount' => (float) ($order->platform_fee ?? 0),
            'net_amount' => (float) $order->total - (float) ($order->platform_fee ?? 0),
            'currency' => $order->currency,
            'buyer_name' => $order->buyer_name,
            'buyer_email' => $order->buyer_email,
            'buyer_phone' => $order->buyer_phone,
            'tickets_count' => $order->tickets_count ?? $order->tickets()->count(),
            // Door sales carry metadata.channel = "door"; the money never came
            // through Tikooh, so the screen must not imply that it did.
            'channel' => data_get($order->metadata, 'channel', 'online'),
            'event' => $order->event ? [
                'uuid' => $order->event->uuid,
                'title' => $order->event->title,
            ] : null,
            'paid_at' => $order->paid_at,
            'created_at' => $order->created_at,
        ];
    }

    /**
     * Money in, split by how it was collected.
     *
     * Cash taken at the door is kept apart from money Tikooh actually received,
     * because mixing the two is what makes the headline figure untrustworthy.
     *
     * @return array<string, mixed>
     */
    protected function totals(int $tenantId, array $data): array
    {
        $base = fn () => Order::query()
            ->where('tenant_id', $tenantId)
            ->when(! empty($data['event_id']), fn ($q) => $q->where('event_id', $data['event_id']))
            ->when(! empty($data['from']), fn ($q) => $q->where('created_at', '>=', $data['from']))
            ->when(! empty($data['to']), fn ($q) => $q->where('created_at', '<=', $data['to'].' 23:59:59'));

        $online = (clone $base())->where('status', 'paid')->whereNotIn('provider', ['cash', 'free', 'manual']);
        $door = (clone $base())->where('status', 'paid')->whereIn('provider', ['cash', 'manual']);
        $lost = (clone $base())->where('status', 'failed');

        $fees = (float) WalletEntry::query()
            ->where('tenant_id', $tenantId)
            ->where('type', WalletEntry::PLATFORM_FEE)
            ->when(! empty($data['event_id']), fn ($q) => $q->where('event_id', $data['event_id']))
            ->sum('amount');

        return [
            'online' => ['orders' => (clone $online)->count(), 'amount' => (float) (clone $online)->sum('total')],
            'door' => ['orders' => (clone $door)->count(), 'amount' => (float) (clone $door)->sum('total')],
            'failed' => ['orders' => (clone $lost)->count(), 'amount' => (float) (clone $lost)->sum('total')],
            // Stored negative; shown as what it is.
            'platform_fees' => abs($fees),
            'net_from_tikooh' => (float) (clone $online)->sum('total') - abs($fees),
        ];
    }
}
