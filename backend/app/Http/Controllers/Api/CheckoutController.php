<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Order;
use App\Models\PromoCode;
use App\Rules\ValidPhone;
use App\Services\OrderService;
use App\Services\Payments\KopokopoGateway;
use App\Services\Payments\MpesaGateway;
use App\Services\Payments\PaymentMethods;
use App\Services\Payments\PesapalGateway;
use App\Support\PaymentFailure;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public checkout. No auth — buyers are anonymous until they pay — so every
 * lookup here is by uuid/reference and the response never exposes another
 * buyer's data.
 */
class CheckoutController extends Controller
{
    public function __construct(protected OrderService $orders) {}

    /** Validates a promo code before the buyer commits to paying. */
    public function checkPromo(Request $request, string $eventUuid): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'amount' => ['required', 'numeric', 'min:0'],
            'email' => ['nullable', 'email'],
        ]);

        $event = $this->event($eventUuid);

        $promo = TenantContext::withoutScoping(fn () => PromoCode::query()
            ->where('tenant_id', $event->tenant_id)
            ->where('code', strtoupper(trim($data['code'])))
            ->first());

        if (! $promo) {
            return response()->json(['valid' => false, 'message' => 'That code is not valid.'], 422);
        }

        $check = $promo->validateFor($event, (float) $data['amount'], $data['email'] ?? null);

        if (! $check['valid']) {
            return response()->json(['valid' => false, 'message' => $check['reason']], 422);
        }

        return response()->json([
            'valid' => true,
            'discount' => $promo->discountFor((float) $data['amount']),
            'discount_type' => $promo->discount_type,
        ]);
    }

    /** Reserves stock and returns a pending order the buyer then pays for. */
    public function createOrder(Request $request, string $eventUuid): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.ticket_tier_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:50'],
            'buyer.name' => ['required', 'string', 'max:255'],
            'buyer.email' => ['required', 'email', 'max:255'],
            'buyer.phone' => ['required', 'string', 'max:32', new ValidPhone],
            'promo_code' => ['nullable', 'string', 'max:64'],
        ], [
            'buyer.phone.required' => 'Enter your phone number.',
        ]);

        $event = $this->event($eventUuid);

        $order = TenantContext::withoutScoping(fn () => $this->orders->createPendingOrder(
            $event,
            $data['items'],
            $data['buyer'],
            $data['promo_code'] ?? null
        ));

        return response()->json([
            'reference' => $order->reference,
            'pay_code' => $order->pay_code,
            'paybill' => config('tikooh.paybill'),
            'stk_provider' => PaymentMethods::stkProvider($order->tenant_id),
            'total' => $order->total,
            'currency' => $order->currency,
            'status' => $order->status,
            'expires_at' => $order->expires_at,
        ], 201);
    }

    /** Starts a Pesapal checkout and returns the URL to redirect the buyer to. */
    public function payWithPesapal(Request $request, string $reference): JsonResponse
    {
        $order = $this->payableOrder($reference);

        $url = TenantContext::withoutScoping(fn () => (new PesapalGateway($order->tenant_id))
            ->createOrder($order, config('app.frontend_url').'/payment-response'));

        TenantContext::withoutScoping(fn () => $this->orders->noteAttempt($order));

        return response()->json(['redirect_url' => $url]);
    }

    /**
     * Triggers the M-Pesa prompt through the organiser's Kopo Kopo till.
     * Only organisers an admin has switched on can use this, so a buyer
     * cannot route a payment away from the platform paybill by hand.
     */
    public function payWithKopokopo(Request $request, string $reference): JsonResponse
    {
        $order = $this->payableOrder($reference);
        $phone = $this->phoneFor($request, $order);

        abort_unless(KopokopoGateway::availableFor($order->tenant_id), 422, 'This organiser is not set up for Kopo Kopo payments.');

        $result = TenantContext::withoutScoping(fn () => (new KopokopoGateway($order->tenant_id))
            ->stkPush($order, $phone, route('webhooks.kopokopo')));

        $order = TenantContext::withoutScoping(fn () => $this->orders->noteAttempt($order, $phone));

        return response()->json($result + ['attempts_left' => $order->attemptsLeft()]);
    }

    /** Triggers the M-Pesa prompt on the buyer's phone. */
    public function payWithMpesa(Request $request, string $reference): JsonResponse
    {
        $order = $this->payableOrder($reference);
        $phone = $this->phoneFor($request, $order);

        $result = TenantContext::withoutScoping(fn () => (new MpesaGateway($order->tenant_id))
            ->stkPush($order, $phone, route('webhooks.mpesa')));

        $order = TenantContext::withoutScoping(fn () => $this->orders->noteAttempt($order, $phone));

        return response()->json($result + ['attempts_left' => $order->attemptsLeft()]);
    }

    /**
     * Polled by the payment-response page. Confirms with the provider rather
     * than trusting whatever the redirect carried.
     */
    public function status(string $reference): JsonResponse
    {
        // The whole body runs unscoped. This is a public route, but ResolveTenant
        // still puts a tenant in context when the buyer happens to be signed in as
        // an organiser — and refresh() re-reads the event relation, which then
        // comes back null for anyone whose own tenant isn't the event's.
        return TenantContext::withoutScoping(function () use ($reference) {
            $order = Order::query()
                ->with('event:id,uuid,title,start_date', 'items')
                ->where('reference', $reference)
                ->firstOrFail();

            if ($order->status === 'pending' && $order->provider_reference) {
                $this->reconcile($order);
                $order->refresh();
            }

            $failure = $order->last_failure_reason
                ? PaymentFailure::explain($order->last_failure_reason)
                : null;

            return response()->json([
                'reference' => $order->reference,
                'pay_code' => $order->pay_code,
                'paybill' => config('tikooh.paybill'),
                'stk_provider' => PaymentMethods::stkProvider($order->tenant_id),
                'status' => $order->status,
                'total' => $order->total,
                'currency' => $order->currency,
                'event' => $order->event?->only(['uuid', 'title', 'start_date']),
                'tickets' => $order->status === 'paid'
                    ? $order->tickets()->get(['code', 'holder_name', 'status'])
                    : [],

                // Everything the page needs to offer another go rather than
                // send the buyer back to the start.
                'expires_at' => $order->expires_at,
                'can_retry' => $order->isPayable(),
                'attempts_left' => $order->attemptsLeft(),
                'can_rebuild' => ! $order->isPaid() && $order->status !== 'refunded',
                'failure' => $failure ? [
                    'reason' => $failure['reason'],
                    'advice' => PaymentFailure::advice($failure['action']),
                    'action' => $failure['action'],
                ] : null,

                // Enough for a buyer returning on a link to recognise their own
                // order, without putting their details on a public endpoint.
                'buyer' => [
                    'first_name' => trim(explode(' ', (string) $order->buyer_name)[0]) ?: null,
                    'phone_hint' => self::maskPhone($order->buyer_phone),
                ],
                'items' => $order->items->map(fn ($item) => [
                    'tier_name' => $item->tier_name,
                    'quantity' => $item->quantity,
                ]),
            ]);
        });
    }

    /**
     * Starts the same basket again after a hold expired.
     *
     * The buyer re-enters nothing. Stock is re-reserved exactly as it would be
     * for anyone else, so a tier that sold out in the meantime refuses here
     * rather than overselling.
     */
    public function rebuild(string $reference): JsonResponse
    {
        return TenantContext::withoutScoping(function () use ($reference) {
            $order = Order::query()
                ->with('items', 'promoCode')
                ->where('reference', $reference)
                ->firstOrFail();

            abort_if($order->isPaid(), 422, 'This order is already paid.');
            abort_if($order->isPayable(), 422, 'This order can still be paid — send the prompt again.');

            $fresh = $this->orders->rebuild($order);

            return response()->json([
                'reference' => $fresh->reference,
                'pay_code' => $fresh->pay_code,
                'paybill' => config('tikooh.paybill'),
                'stk_provider' => PaymentMethods::stkProvider($fresh->tenant_id),
                'total' => $fresh->total,
                'currency' => $fresh->currency,
                'status' => $fresh->status,
                'expires_at' => $fresh->expires_at,
            ], 201);
        });
    }

    /** Last three digits only — enough to recognise, not enough to misuse. */
    protected static function maskPhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return strlen((string) $digits) >= 3 ? '•••'.substr((string) $digits, -3) : null;
    }

    /** Buyer self-service ticket lookup by email. */
    public function myTickets(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        $orders = TenantContext::withoutScoping(fn () => Order::query()
            ->with('event:id,uuid,title,start_date,location_name,city', 'tickets:id,order_id,code,status,holder_name')
            ->where('buyer_email', strtolower($data['email']))
            ->where('status', 'paid')
            ->orderByDesc('paid_at')
            ->limit(50)
            ->get());

        return response()->json(['orders' => $orders]);
    }

    protected function reconcile(Order $order): void
    {
        try {
            if ($order->provider === 'pesapal') {
                $result = (new PesapalGateway($order->tenant_id))->verify($order->provider_reference);
            } elseif ($order->provider === 'kopokopo') {
                $result = (new KopokopoGateway($order->tenant_id))->query($order->provider_reference);
            } elseif ($order->provider === 'mpesa') {
                $result = (new MpesaGateway($order->tenant_id))->query($order->provider_reference);
            } else {
                return;
            }

            if ($result['status'] === 'completed') {
                TenantContext::withoutScoping(fn () => $this->orders->markPaid($order, $order->provider, $result));
            } elseif ($result['status'] === 'failed') {
                TenantContext::withoutScoping(fn () => $this->orders->recordAttemptFailure($order, $order->provider, $result));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function event(string $uuid): Event
    {
        return TenantContext::withoutScoping(fn () => Event::query()
            ->publiclyVisible()
            ->where('uuid', $uuid)
            ->firstOrFail());
    }

    /**
     * An order a payment can still be started on.
     *
     * Deliberately not "pending only": a buyer whose prompt failed still holds
     * their seats and may send another, which is the whole point of letting
     * them try again rather than rebuild the order from scratch.
     */
    protected function payableOrder(string $reference): Order
    {
        $order = TenantContext::withoutScoping(fn () => Order::query()
            ->with('event')
            ->where('reference', $reference)
            ->firstOrFail());

        if (! $order->isPayable()) {
            abort(422, $order->unpayableReason());
        }

        return $order;
    }

    /**
     * The number to prompt: whatever the buyer just typed, or the one they
     * gave at checkout when they are simply re-sending.
     */
    protected function phoneFor(Request $request, Order $order): string
    {
        $data = $request->validate([
            'phone' => ['nullable', 'string', 'max:32'],
        ]);

        $phone = trim((string) ($data['phone'] ?? '')) ?: (string) $order->buyer_phone;

        abort_if($phone === '', 422, 'Enter the M-Pesa number to send the prompt to.');

        return $phone;
    }
}
