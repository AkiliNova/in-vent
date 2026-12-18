<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\IntegrationCredential;
use App\Models\Tenant;
use App\Services\Payments\KopokopoGateway;
use App\Services\Payments\MpesaGateway;
use App\Services\Payments\PaymentMethods;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Which payment rail an organiser collects on, and the Kopo Kopo credentials
 * behind it. Super admins only (route middleware).
 *
 * Secrets are write-only: they go into the encrypted integration_credentials
 * row and this screen only ever reports whether each one is set.
 */
class AdminPaymentController extends Controller
{
    /** Non-secret fields of a Kopo Kopo credential, editable here. */
    protected const PLAIN = ['till_number'];

    protected const SECRETS = ['client_id', 'client_secret', 'api_key'];

    public function show(int $tenant): JsonResponse
    {
        return response()->json($this->state($this->tenant($tenant)));
    }

    public function update(Request $request, int $tenant): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'mpesa_enabled' => ['sometimes', 'boolean'],
            'sandbox' => ['sometimes', 'boolean'],
            'till_number' => ['sometimes', 'nullable', 'string', 'max:32'],
            'client_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'client_secret' => ['sometimes', 'nullable', 'string', 'max:255'],
            'api_key' => ['sometimes', 'nullable', 'string', 'max:255'],
            // Drops this organiser's own credentials; they fall back to the
            // platform-wide Kopo Kopo application if one is configured.
            'clear_credentials' => ['sometimes', 'boolean'],
        ]);

        $model = $this->tenant($tenant);
        $changed = [];

        if ($request->boolean('clear_credentials')) {
            IntegrationCredential::where('tenant_id', $model->id)->where('provider', 'kopokopo')->delete();
            $changed[] = 'own credentials removed';
        } else {
            $changed = array_merge($changed, $this->saveCredentials($model, $data));
        }

        foreach (['kopokopo' => 'enabled', 'mpesa' => 'mpesa_enabled'] as $method => $field) {
            if (array_key_exists($field, $data)) {
                $settings = $model->settings ?? [];
                data_set($settings, "payments.{$method}", (bool) $data[$field]);
                $model->settings = $settings;
                $changed[] = $method.' '.($data[$field] ? 'on' : 'off');
            }
        }

        $model->save();

        if ($changed) {
            ActivityLog::record('tenant_payments_changed', $model, implode(', ', $changed));
        }

        return response()->json($this->state($model->fresh()) + ['message' => 'Payment settings saved.']);
    }

    /** @return array<int, string> a description of what changed, no secrets */
    protected function saveCredentials(Tenant $tenant, array $data): array
    {
        $touched = array_intersect(array_keys($data), [...self::PLAIN, ...self::SECRETS, 'sandbox']);

        if (! $touched) {
            return [];
        }

        $row = IntegrationCredential::where('tenant_id', $tenant->id)->where('provider', 'kopokopo')->first();
        $credentials = $row?->credentials ?? [];
        $changed = [];

        foreach ([...self::PLAIN, ...self::SECRETS] as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }

            // A blank secret means "leave it alone"; a blank plain field clears it.
            if (($data[$key] ?? '') === '' || $data[$key] === null) {
                if (in_array($key, self::PLAIN, true)) {
                    unset($credentials[$key]);
                    $changed[] = $key.' cleared';
                }

                continue;
            }

            $credentials[$key] = trim((string) $data[$key]);
            $changed[] = $key.' set';
        }

        if (! $credentials) {
            return $changed;
        }

        IntegrationCredential::updateOrCreate(
            ['tenant_id' => $tenant->id, 'provider' => 'kopokopo'],
            [
                'label' => 'Kopo Kopo till',
                'credentials' => $credentials,
                'is_active' => true,
                'is_sandbox' => array_key_exists('sandbox', $data)
                    ? (bool) $data['sandbox']
                    : (bool) ($row?->is_sandbox ?? false),
            ]
        );

        if (array_key_exists('sandbox', $data)) {
            $changed[] = $data['sandbox'] ? 'sandbox' : 'live';
        }

        return $changed;
    }

    /** What the admin screen shows: status, never a secret. */
    protected function state(Tenant $tenant): array
    {
        $own = IntegrationCredential::where('tenant_id', $tenant->id)->where('provider', 'kopokopo')->first();
        $platform = IntegrationCredential::whereNull('tenant_id')->where('provider', 'kopokopo')->first();
        $gateway = new KopokopoGateway($tenant->id);

        $effective = $own ?? $platform;
        $till = $own?->get('till_number') ?? $platform?->get('till_number') ?? config('services.kopokopo.till_number');

        return [
            'kopokopo' => [
                'enabled' => $tenant->paymentMethodEnabled('kopokopo'),
                'configured' => $gateway->isConfigured(),
                // Own till = the buyer pays them, so the sale never reaches the
                // platform wallet and no platform fee is taken.
                'collects_directly' => KopokopoGateway::collectsDirectly($tenant->id),
                'has_api_key' => $gateway->hasApiKey(),
                'sandbox' => $gateway->isSandbox(),
                'till_number' => $till,
                'source' => match (true) {
                    (bool) $own => 'own',
                    (bool) $platform || (bool) config('services.kopokopo.client_id') => 'platform',
                    default => 'none',
                },
                'own_keys' => [
                    'client_id' => (bool) $own?->get('client_id'),
                    'client_secret' => (bool) $own?->get('client_secret'),
                    'api_key' => (bool) $own?->get('api_key'),
                ],
                'updated_at' => $effective?->updated_at,
                'webhook_url' => route('webhooks.kopokopo'),
            ],
            'mpesa' => [
                'enabled' => $tenant->paymentMethodEnabled('mpesa'),
                'configured' => (new MpesaGateway($tenant->id))->isConfigured(),
            ],
            // The order checkout will try, most preferred first.
            'checkout_order' => PaymentMethods::forTenant($tenant->id),
        ];
    }

    protected function tenant(int $id): Tenant
    {
        return TenantContext::withoutScoping(fn () => Tenant::findOrFail($id));
    }
}
