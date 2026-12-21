<?php

return [
    // Taken from each ticket sale before it reaches the organiser's wallet.
    // A tenant's own `platform_fee_percent` overrides this.
    'platform_fee_percent' => (float) env('TIKOOH_PLATFORM_FEE_PERCENT', 10),

    // Cash taken at the door still used Tikooh to register the guest, issue the
    // ticket and send the confirmation, so the same fee is charged on it. The
    // cash itself is never credited, so the fee comes out of the organiser's
    // online balance. Turn off to go back to charging online sales only.
    'fee_on_cash' => filter_var(env('TIKOOH_FEE_ON_CASH', true), FILTER_VALIDATE_BOOL),

    // Door cash may be charged at a lower rate than online. It costs Tikooh no
    // M-Pesa charge and carries no settlement or chargeback risk, and the fee
    // can only ever be recovered from a later online payout — until one comes,
    // it is a receivable, not revenue. Null = charge cash at the online rate.
    'cash_fee_percent' => in_array($cashFee = env('TIKOOH_CASH_FEE_PERCENT'), [null, ''], true)
        ? null
        : (float) $cashFee,

    // B2C will not send less than KES 10.
    'min_withdrawal' => (float) env('TIKOOH_MIN_WITHDRAWAL', 10),
    'max_withdrawal' => (float) env('TIKOOH_MAX_WITHDRAWAL', 150000),

    // Withdrawals are requests: the platform moves money from the C2B paybill
    // to the B2C shortcode, then sends. This is the promise shown to merchants.
    'payout_hours' => (int) env('TIKOOH_PAYOUT_HOURS', 24),
    // Remind the ops chat this long before a request falls due.
    'payout_reminder_hours' => (int) env('TIKOOH_PAYOUT_REMINDER_HOURS', 4),

    // Shown to buyers who pay the paybill directly rather than via STK push.
    'paybill' => env('TIKOOH_PAYBILL', env('MPESA_SHORTCODE')),

    // ---- Checkout ----
    // A buyer may re-send the M-Pesa prompt this many times on one order.
    // Most failures are a mistyped PIN or an ignored prompt, so the second
    // attempt converts nearly as well as the first.
    'max_payment_attempts' => (int) env('TIKOOH_MAX_PAYMENT_ATTEMPTS', 4),

    // How long reserved seats are held for an unpaid order.
    'hold_minutes' => (int) env('TIKOOH_HOLD_MINUTES', 20),

    // Wait this long after a failed attempt before texting the buyer a link
    // back to their order. Long enough that they have truly stopped, short
    // enough that the event is still on their mind.
    'recovery_after_minutes' => (int) env('TIKOOH_RECOVERY_AFTER_MINUTES', 12),
];
