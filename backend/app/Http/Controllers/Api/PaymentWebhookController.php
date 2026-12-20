<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\Payments\KopokopoGateway;
use App\Services\Payments\MpesaGateway;
use App\Services\Payments\PesapalGateway;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Provider callbacks. These are unauthenticated endpoints, so nothing in the
 * request body is trusted: the order is looked up by our own reference and the
 * payment is re-confirmed with the provider's API before anything is marked paid.
 */
class PaymentWebhookController extends Controller
{
    public function __construct(protected OrderService $orders) {}

    /** Pesapal IPN. */
    public function pesapal(Request $request): JsonResponse
    {
        $trackingId = $request->input('OrderTrackingId');
        $reference = $request->input('OrderMerchantReference');

        Log::info('Pesapal IPN', ['reference' => $reference, 'tracking' => $trackingId]);

        $order = TenantContext::withoutScoping(fn () => Order::where('reference', $reference)->first());

        if (! $order || ! $trackingId) {
            // Always 200 — a non-2xx makes Pesapal retry a callback we can never satisfy.
            return response()->json(['orderNotificationType' => 'IPNCHANGE', 'status' => 200]);
        }

        try {
            $result = (new PesapalGateway($order->tenant_id))->verify($trackingId);

            if ($result['status'] === 'completed' && ! $order->isPaid()) {
                TenantContext::withoutScoping(fn () => $this->orders->markPaid($order, 'pesapal', $result['raw']));
            } elseif ($result['status'] === 'reversed') {
                // A reversal is final — the money has gone back.
                TenantContext::withoutScoping(fn () => $this->orders->markFailed(
                    $order,
                    'pesapal',
                    $result['raw'] ?? $result,
                    'refunded',
                ));
            } elseif ($result['status'] === 'failed') {
                TenantContext::withoutScoping(fn () => $this->orders->recordAttemptFailure(
                    $order,
                    'pesapal',
                    $result['raw'] ?? $result,
                ));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'orderNotificationType' => 'IPNCHANGE',
            'orderTrackingId' => $trackingId,
            'orderMerchantReference' => $reference,
            'status' => 200,
        ]);
    }

    /**
     * Kopo Kopo posts the result of an STK payment request here, and webhook
     * subscriptions (buygoods_transaction_received) arrive here too.
     *
     * The body is signed, but a signature alone would still leave us trusting
     * a provider payload for money: the order is found by our own reference,
     * the signature is checked with that organiser's API key, and the payment
     * is then re-read from Kopo Kopo before any ticket is issued.
     */
    public function kopokopo(Request $request): JsonResponse
    {
        Log::info('Kopo Kopo callback', [
            'id' => $request->input('data.id'),
            'topic' => $request->input('topic'),
            'status' => $request->input('data.attributes.status'),
        ]);

        try {
            $this->applyKopokopoResult($request);
        } catch (\Throwable $e) {
            report($e);
        }

        // Always 200: a non-2xx only makes Kopo Kopo resend what we have logged.
        return response()->json(['status' => 'ok']);
    }

    protected function applyKopokopoResult(Request $request): void
    {
        $payload = $request->all();
        $parser = new KopokopoGateway;

        $order = $this->kopokopoOrder($parser, $payload);

        if (! $order) {
            // Till webhooks (buygoods_transaction_received) carry no order of
            // ours; they are logged above for reconciliation, nothing more.
            Log::warning('Kopo Kopo callback matched no order', ['id' => data_get($payload, 'data.id')]);

            return;
        }

        $gateway = new KopokopoGateway($order->tenant_id);

        if (! $gateway->verifySignature($request->getContent(), $request->header('X-KopoKopo-Signature'))) {
            Log::warning('Kopo Kopo callback rejected: bad signature', ['order' => $order->reference]);

            return;
        }

        $id = $parser->paymentRequestIdFrom($payload) ?: $order->provider_reference;

        if (! $id) {
            return;
        }

        $result = $gateway->query($id);

        if ($result['status'] === 'completed' && ! $order->isPaid()) {
            TenantContext::withoutScoping(fn () => $this->orders->markPaid($order, 'kopokopo', [
                'receipt' => $result['receipt'],
                'amount' => $result['amount'],
                'phone' => $result['phone'],
                'till' => $result['till'] ?? null,
                'raw' => $result['raw'],
            ]));
        } elseif ($result['status'] === 'failed' && $order->status === 'pending') {
            TenantContext::withoutScoping(fn () => $this->orders->recordAttemptFailure($order, 'kopokopo', $result));
        }
    }

    protected function kopokopoOrder(KopokopoGateway $parser, array $payload): ?Order
    {
        return TenantContext::withoutScoping(function () use ($parser, $payload) {
            if ($reference = $parser->orderReferenceFrom($payload)) {
                $order = Order::where('reference', $reference)->first();

                if ($order) {
                    return $order;
                }
            }

            $id = $parser->paymentRequestIdFrom($payload);

            return $id
                ? Order::where('provider', 'kopokopo')->where('provider_reference', $id)->first()
                : null;
        });
    }

    /** Safaricom Daraja STK callback. */
    public function mpesa(Request $request): JsonResponse
    {
        $payload = $request->all();

        Log::info('M-Pesa callback', ['payload' => $payload]);

        $order = null;

        try {
            $parsed = (new MpesaGateway)->parseCallback($payload);

            $order = TenantContext::withoutScoping(fn () => Order::query()
                ->where('provider_reference', $parsed['checkout_request_id'])
                ->first());

            if ($order && $parsed['status'] === 'completed' && ! $order->isPaid()) {
                // Re-query rather than trusting the posted body.
                $confirmed = (new MpesaGateway($order->tenant_id))
                    ->query($parsed['checkout_request_id']);

                if ($confirmed['status'] === 'completed') {
                    TenantContext::withoutScoping(fn () => $this->orders->markPaid($order, 'mpesa', $parsed));
                }
            } elseif ($order && $parsed['status'] === 'failed') {
                TenantContext::withoutScoping(fn () => $this->orders->recordAttemptFailure($order, 'mpesa', $parsed));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        // Daraja expects this exact acknowledgement shape.
        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
