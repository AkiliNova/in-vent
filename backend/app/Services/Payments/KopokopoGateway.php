<?php

namespace App\Services\Payments;

use App\Models\IntegrationCredential;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\Sms\AdvantaSmsClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Kopo Kopo (K2) collections — https://api-docs.kopokopo.com.
 *
 * Organisers who already take Lipa na M-Pesa through a Kopo Kopo till collect
 * into that till instead of the platform paybill: the buyer gets the same STK
 * prompt, but the money lands in the organiser's Kopo Kopo account.
 *
 * Only tenants an admin has switched on (`settings.payments.kopokopo`) with
 * resolvable credentials can use this; see `availableFor()`. Credentials come
 * from the tenant's own encrypted `integration_credentials` row, falling back
 * to the platform-wide row and then to config/.env.
 */
class KopokopoGateway
{
    protected const LIVE_URL = 'https://api.kopokopo.com';

    protected const SANDBOX_URL = 'https://sandbox.kopokopo.com';

    public function __construct(protected ?int $tenantId = null) {}

    /** True when this tenant may be offered Kopo Kopo at checkout. */
    public static function availableFor(?int $tenantId): bool
    {
        $tenant = $tenantId ? Tenant::withoutGlobalScopes()->find($tenantId) : null;

        if (! $tenant?->paymentMethodEnabled('kopokopo')) {
            return false;
        }

        return (new self($tenantId))->isConfigured();
    }

    /**
     * True when this organiser collects into a Kopo Kopo till of their own.
     * The platform never touches that money, which is why such sales are kept
     * out of the wallet.
     */
    public static function collectsDirectly(?int $tenantId): bool
    {
        if (! $tenantId) {
            return false;
        }

        $own = IntegrationCredential::query()
            ->where('provider', 'kopokopo')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->first();

        return (bool) ($own?->get('till_number') && $own->get('client_id'));
    }

    public function isConfigured(): bool
    {
        return (bool) ($this->setting('client_id') && $this->setting('client_secret') && $this->setting('till_number'));
    }

    /**
     * Sends the STK prompt to the buyer's handset. Kopo Kopo answers 201 with
     * the new resource in the Location header and nothing in the body; the
     * outcome arrives later at $callbackUrl.
     *
     * @return array{payment_request_id: string, message: string}
     */
    public function stkPush(Order $order, string $phone, string $callbackUrl): array
    {
        $till = $this->setting('till_number');

        if (! $till) {
            throw new RuntimeException('Kopo Kopo is not configured for this organisation.');
        }

        $msisdn = AdvantaSmsClient::normalise($phone);

        if (! $msisdn) {
            throw new RuntimeException('That phone number is not valid.');
        }

        [$first, $last] = $this->splitName($order->buyer_name);

        $response = Http::withToken($this->token())
            ->acceptJson()
            ->timeout(45)
            ->post($this->baseUrl().'/api/v2/incoming_payments', [
                'payment_channel' => 'M-PESA STK Push',
                'till_number' => $till,
                'subscriber' => [
                    'first_name' => $first,
                    'last_name' => $last,
                    'phone_number' => '+'.$msisdn,
                    'email' => $order->buyer_email,
                ],
                'amount' => [
                    'currency' => $order->currency,
                    // M-Pesa has no cents; round up rather than lose a shilling.
                    'value' => (int) ceil((float) $order->total),
                ],
                // Echoed back on the result, and how the callback finds the order.
                'metadata' => [
                    'reference' => $order->reference,
                    'customer_id' => (string) $order->id,
                    'notes' => 'Tickets for '.($order->event->title ?? 'an event'),
                ],
                '_links' => ['callback_url' => $callbackUrl],
            ]);

        $location = $response->header('Location');
        $id = $location ? basename(parse_url($location, PHP_URL_PATH) ?: '') : null;

        if (! $response->successful() || ! $id) {
            Log::error('Kopo Kopo STK push failed', [
                'order' => $order->reference,
                'status' => $response->status(),
                'error' => data_get($response->json(), 'error_message'),
            ]);

            throw new RuntimeException('Could not reach M-Pesa. Please try again.');
        }

        $order->update(['provider' => 'kopokopo', 'provider_reference' => $id]);

        return [
            'payment_request_id' => $id,
            'message' => 'Check your phone to complete the payment.',
        ];
    }

    /**
     * Asks Kopo Kopo what became of a payment request. The callback can be
     * lost, and nothing is ever marked paid on a posted body alone, so this
     * is what actually confirms a payment.
     *
     * @return array{status: string, receipt: ?string, amount: float, phone: ?string, raw: array}
     */
    public function query(string $paymentRequestId): array
    {
        $response = Http::withToken($this->token())
            ->acceptJson()
            ->timeout(30)
            ->get($this->baseUrl().'/api/v2/incoming_payments/'.$paymentRequestId);

        return $this->readResult($response->json() ?? []);
    }

    /**
     * Reads an incoming-payment result, whether it arrived on the callback or
     * came back from a query.
     *
     * @return array{status: string, receipt: ?string, amount: float, phone: ?string, reference: ?string, failure_reason: ?string, till: ?string, raw: array}
     */
    public function readResult(array $payload): array
    {
        $attributes = data_get($payload, 'data.attributes', []);
        $resource = data_get($attributes, 'event.resource');

        // Kopo Kopo reports Pending until the buyer acts, then Success or Failed.
        $status = match (strtolower((string) data_get($attributes, 'status'))) {
            'success', 'received' => 'completed',
            'failed' => 'failed',
            default => 'pending',
        };

        // A "Success" with no transaction behind it is not a payment.
        if ($status === 'completed' && ! $resource) {
            $status = 'pending';
        }

        // Kopo Kopo explains a failure in an errors array, e.g. "No response from
        // user." when the buyer ignored the prompt. Keep it: it is the only thing
        // that tells support why a payment did not land.
        $errors = data_get($attributes, 'event.errors');

        return [
            'status' => $status,
            'receipt' => data_get($resource, 'reference'),
            'amount' => (float) data_get($resource, 'amount', 0),
            'phone' => data_get($resource, 'sender_phone_number'),
            'reference' => data_get($attributes, 'metadata.reference'),
            'failure_reason' => is_array($errors) ? (implode(' ', $errors) ?: null) : ($errors ?: null),
            'till' => data_get($resource, 'till_number'),
            'raw' => $payload,
        ];
    }

    /** Our order reference, as sent in the request metadata. */
    public function orderReferenceFrom(array $payload): ?string
    {
        return data_get($payload, 'data.attributes.metadata.reference')
            ?? data_get($payload, 'metadata.reference');
    }

    /** The payment request (incoming_payment) id the result belongs to. */
    public function paymentRequestIdFrom(array $payload): ?string
    {
        return data_get($payload, 'data.id');
    }

    /**
     * Kopo Kopo signs every callback and webhook: X-KopoKopo-Signature is an
     * HMAC-SHA256 of the raw body keyed with the application's API key. An
     * unsigned or mis-signed body is treated as someone else's.
     */
    public function verifySignature(string $rawBody, ?string $signature): bool
    {
        $key = $this->setting('api_key');

        if (! $key || ! $signature) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $key), strtolower(trim($signature)));
    }

    public function hasApiKey(): bool
    {
        return (bool) $this->setting('api_key');
    }

    /**
     * Registers a webhook subscription (e.g. buygoods_transaction_received for
     * payments made straight to the till). Run deliberately from
     * `php artisan tikooh:kopokopo-webhooks`, not on request.
     */
    public function subscribeWebhook(string $eventType, string $url, ?string $tillNumber = null): array
    {
        $till = $tillNumber ?? $this->setting('till_number');

        $response = Http::withToken($this->token())
            ->acceptJson()
            ->timeout(30)
            ->post($this->baseUrl().'/api/v2/webhook_subscriptions', [
                'event_type' => $eventType,
                'url' => $url,
                'scope' => $till ? 'till' : 'company',
                'scope_reference' => $till,
            ]);

        return [
            'ok' => $response->successful(),
            'http_status' => $response->status(),
            'location' => $response->header('Location'),
            'error' => data_get($response->json(), 'error_message'),
        ];
    }

    /**
     * Proves the credentials work by fetching a fresh token. Used by
     * `php artisan tikooh:kopokopo-check` after keys are entered.
     *
     * @return array{ok: bool, environment: string, till: ?string, has_api_key: bool, error: ?string}
     */
    public function checkCredentials(): array
    {
        $base = [
            'environment' => $this->isSandbox() ? 'sandbox' : 'production',
            'till' => $this->setting('till_number'),
            'has_api_key' => $this->hasApiKey(),
        ];

        try {
            Cache::forget('kopokopo:token:'.md5($this->baseUrl().$this->setting('client_id')));
            $this->token();

            return $base + ['ok' => true, 'error' => null];
        } catch (\Throwable $e) {
            return $base + ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** Tokens last an hour and only one is valid at a time, so cache per app. */
    protected function token(): string
    {
        $id = $this->setting('client_id');
        $secret = $this->setting('client_secret');

        if (! $id || ! $secret) {
            throw new RuntimeException('Kopo Kopo is not configured for this organisation.');
        }

        return Cache::remember(
            'kopokopo:token:'.md5($this->baseUrl().$id),
            now()->addMinutes(50),
            function () use ($id, $secret) {
                $response = Http::asForm()
                    ->acceptJson()
                    ->timeout(30)
                    ->post($this->baseUrl().'/oauth/token', [
                        'client_id' => $id,
                        'client_secret' => $secret,
                        'grant_type' => 'client_credentials',
                    ]);

                $token = data_get($response->json(), 'access_token');

                if (! $token) {
                    Log::error('Kopo Kopo auth failed', ['status' => $response->status()]);

                    throw new RuntimeException('Payment provider authentication failed.');
                }

                return $token;
            }
        );
    }

    /** Tenant credentials win, then the platform row, then config/.env. */
    protected function setting(string $key): ?string
    {
        $value = $this->credential()?->get($key) ?? config("services.kopokopo.{$key}");

        return is_string($value) && $value !== '' ? $value : null;
    }

    protected ?IntegrationCredential $credential = null;

    protected bool $credentialLoaded = false;

    protected function credential(): ?IntegrationCredential
    {
        if (! $this->credentialLoaded) {
            $this->credential = IntegrationCredential::resolve('kopokopo', $this->tenantId);
            $this->credentialLoaded = true;
        }

        return $this->credential;
    }

    public function isSandbox(): bool
    {
        return (bool) ($this->credential()?->is_sandbox ?? config('services.kopokopo.sandbox'));
    }

    protected function baseUrl(): string
    {
        return $this->isSandbox() ? self::SANDBOX_URL : self::LIVE_URL;
    }

    /** @return array{0: string, 1: string} */
    protected function splitName(?string $name): array
    {
        $parts = preg_split('/\s+/', trim((string) $name), 2) ?: [];

        return [$parts[0] ?? 'Guest', $parts[1] ?? ''];
    }
}
