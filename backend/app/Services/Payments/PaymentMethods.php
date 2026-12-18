<?php

namespace App\Services\Payments;

use App\Models\Tenant;

/**
 * Which payment rails checkout may use for a given organiser.
 *
 * Buyers see the same thing either way — enter a number, get an STK prompt —
 * but the money lands either in the platform's M-Pesa paybill or, for
 * organisers an admin has put on Kopo Kopo, in their own Kopo Kopo till.
 * The browser is told only the name of the rail, never any credential.
 */
class PaymentMethods
{
    /**
     * STK-capable rails for this tenant, most preferred first. A tenant with
     * Kopo Kopo switched on collects there; everyone else uses the platform's
     * Daraja paybill.
     *
     * @return array<int, string>
     */
    public static function forTenant(?int $tenantId): array
    {
        $tenant = $tenantId ? Tenant::withoutGlobalScopes()->find($tenantId) : null;

        $methods = [];

        if (KopokopoGateway::availableFor($tenantId)) {
            $methods[] = 'kopokopo';
        }

        if (($tenant?->paymentMethodEnabled('mpesa') ?? true) && (new MpesaGateway($tenantId))->isConfigured()) {
            $methods[] = 'mpesa';
        }

        return $methods;
    }

    /** The rail checkout should push to, or null when none is configured. */
    public static function stkProvider(?int $tenantId): ?string
    {
        return self::forTenant($tenantId)[0] ?? null;
    }
}
