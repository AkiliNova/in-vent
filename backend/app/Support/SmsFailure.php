<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Whether a failed SMS is worth sending again, and whether doing so is safe.
 *
 * The distinction that matters is not "did it fail" but **"do we know it was
 * never delivered"**. A provider that rejects a message for want of credit
 * never sent it, so resending costs nothing. A request that timed out may well
 * have been delivered, and resending it texts somebody twice — so that case is
 * never retried on a timer, only when a person asks for it with their eyes open.
 */
class SmsFailure
{
    /** The account had no credit. Top up and these go out as if nothing happened. */
    public const NO_CREDIT = 'no_credit';

    /** The provider refused it outright, so nothing was delivered. */
    public const REJECTED = 'rejected';

    /** We never heard back. It may or may not have arrived. */
    public const UNKNOWN = 'unknown';

    /** Resending would fail the same way, or must not happen at all. */
    public const PERMANENT = 'permanent';

    /**
     * @return array{class: string, label: string, auto: bool, resendable: bool}
     */
    public static function classify(?string $error): array
    {
        $text = Str::lower(trim((string) $error));

        // Advanta writes sentences ("Invalid mobile number"); Africa's Talking
        // writes codes ("InvalidPhoneNumber"). Matching the letters alone, with
        // spaces and punctuation stripped from both sides, reads one set of
        // phrases against either house style.
        $flat = preg_replace('/[^a-z0-9]/', '', $text);

        $has = fn (string ...$needles) => (bool) array_filter(
            $needles,
            fn ($n) => str_contains($text, $n) || str_contains($flat, str_replace(' ', '', $n)),
        );

        [$class, $label] = match (true) {
            // Never resend: the recipient asked not to be messaged.
            $has('opted out', 'blacklist', 'unsubscrib') => [
                self::PERMANENT,
                'Recipient opted out',
            ],

            // A wrong number stays wrong.
            $has('invalid mobile', 'invalid phone', 'invalid msisdn', 'invalid recipient', 'network not allowed', 'unsupported') => [
                self::PERMANENT,
                'Number cannot be texted',
            ],

            // The one this was built for.
            $has('insufficient', 'low bulk credit', 'no credit', 'balance') => [
                self::NO_CREDIT,
                'SMS account had no credit',
            ],

            // Our own keys or sender id: fixable, but not by retrying blindly.
            $has('invalid credential', 'invalid sender', 'no api key', 'no partner id', 'not configured') => [
                self::PERMANENT,
                'SMS is misconfigured — fix the settings first',
            ],

            // Provider-side wobble. It told us it did not send.
            $has('try again', 'internal error', 'system error', 'risk hold', 'provider rejected') => [
                self::REJECTED,
                'Provider turned it down',
            ],

            // Our catch-all when the HTTP call itself threw.
            $has('delivery failed', 'timeout', 'timed out', 'curl', 'could not send', 'connection') => [
                self::UNKNOWN,
                'No answer from the provider — may already have arrived',
            ],

            default => [
                self::UNKNOWN,
                'Failed for an unrecognised reason',
            ],
        };

        return [
            'class' => $class,
            'label' => $label,
            // Safe to retry unattended: we know it was never delivered.
            'auto' => in_array($class, [self::NO_CREDIT, self::REJECTED], true),
            // Offered to an admin, who accepts the small risk of a duplicate.
            'resendable' => $class !== self::PERMANENT,
        ];
    }

    public static function resendable(?string $error): bool
    {
        return self::classify($error)['resendable'];
    }

    public static function auto(?string $error): bool
    {
        return self::classify($error)['auto'];
    }
}
