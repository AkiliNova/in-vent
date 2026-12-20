<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Turns a provider's failure text into something a buyer can act on.
 *
 * Safaricom and Kopo Kopo describe the same handful of outcomes in their own
 * wording ("DS timeout user cannot be reached", "No response from user."), and
 * neither tells the buyer what to do about it. Both the checkout page and the
 * recovery SMS read from here, so the buyer is told the same thing everywhere.
 */
class PaymentFailure
{
    /** The buyer can fix this themselves by trying again. */
    public const RETRY = 'retry';

    /** The prompt never arrived — the number is the likely problem. */
    public const CHECK_NUMBER = 'check_number';

    /** Not enough M-Pesa balance. */
    public const TOP_UP = 'top_up';

    /** Their line is busy with another transaction; a moment will clear it. */
    public const WAIT = 'wait';

    /** Something on our side or the provider's. Retrying may not help. */
    public const SUPPORT = 'support';

    /**
     * @return array{reason: string, action: string, retryable: bool, raw: ?string}
     */
    public static function explain(?string $providerReason): array
    {
        $text = Str::lower(trim((string) $providerReason));

        [$reason, $action] = match (true) {
            $text === '' => [
                'The payment did not go through.',
                self::RETRY,
            ],

            // The buyer pressed cancel, or dismissed the prompt.
            str_contains($text, 'cancelled by user'),
            str_contains($text, 'canceled by user'),
            str_contains($text, 'request cancelled') => [
                'You cancelled the M-Pesa request.',
                self::RETRY,
            ],

            // The prompt was delivered but ignored until it timed out.
            str_contains($text, 'no response from user'),
            str_contains($text, 'timeout user cannot be reached'),
            str_contains($text, 'ds timeout'),
            str_contains($text, 'transaction has expired') => [
                'The M-Pesa prompt timed out before you entered your PIN.',
                self::RETRY,
            ],

            str_contains($text, 'insufficient'),
            str_contains($text, 'balance is insufficient'),
            str_contains($text, 'not enough') => [
                'There was not enough money in your M-Pesa to cover this.',
                self::TOP_UP,
            ],

            str_contains($text, 'wrong pin'),
            str_contains($text, 'incorrect pin'),
            str_contains($text, 'pin you entered') => [
                'That M-Pesa PIN was not accepted.',
                self::RETRY,
            ],

            // Safaricom will not queue a second prompt while one is open.
            str_contains($text, 'unable to lock subscriber'),
            str_contains($text, 'already in process'),
            str_contains($text, 'transaction is already') => [
                'Your line was busy with another M-Pesa request.',
                self::WAIT,
            ],

            str_contains($text, 'invalid msisdn'),
            str_contains($text, 'subscriber not found'),
            str_contains($text, 'cannot be reached'),
            str_contains($text, 'unreachable') => [
                'M-Pesa could not reach that number.',
                self::CHECK_NUMBER,
            ],

            str_contains($text, 'limit'),
            str_contains($text, 'exceeds') => [
                'This amount is over an M-Pesa limit on your account.',
                self::SUPPORT,
            ],

            // Our credentials or the provider's own trouble. Retrying the same
            // way will usually fail the same way.
            str_contains($text, 'initiator'),
            str_contains($text, 'invalid access token'),
            str_contains($text, 'merchant'),
            str_contains($text, 'unauthor') => [
                'We could not reach M-Pesa for this payment.',
                self::SUPPORT,
            ],

            default => [
                'The payment did not go through.',
                self::RETRY,
            ],
        };

        return [
            'reason' => $reason,
            'action' => $action,
            'retryable' => $action !== self::SUPPORT,
            'raw' => $providerReason ?: null,
        ];
    }

    /** One line telling the buyer what to do next. */
    public static function advice(string $action): string
    {
        return match ($action) {
            self::TOP_UP => 'Top up your M-Pesa, then send the prompt again.',
            self::CHECK_NUMBER => 'Check the number and send the prompt again.',
            self::WAIT => 'Wait about a minute, then send the prompt again.',
            self::SUPPORT => 'You can still pay with the paybill below, or try again shortly.',
            default => 'Send the prompt again and enter your M-Pesa PIN.',
        };
    }
}
