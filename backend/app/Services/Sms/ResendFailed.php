<?php

namespace App\Services\Sms;

use App\Models\MessageLog;
use App\Support\SmsFailure;
use App\Support\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sends failed SMS again.
 *
 * Driven by the admin's "resend today's failures" button and by the sweep that
 * clears up after the SMS account runs dry. Both go through here so the rules
 * about what may be resent, and the guarantee that nothing is sent twice, live
 * in one place.
 */
class ResendFailed
{
    /** Never fire off more than this in one go, however many have piled up. */
    public const MAX_PER_RUN = 500;

    /**
     * @param  bool  $autoOnly  only failures we know were never delivered
     * @return array{candidates: int, sent: int, failed: int, skipped: int}
     */
    public function run(
        CarbonInterface $since,
        bool $autoOnly = false,
        ?int $tenantId = null,
        int $limit = self::MAX_PER_RUN,
    ): array {
        $sent = 0;
        $failed = 0;
        $skipped = 0;

        $rows = TenantContext::withoutScoping(fn () => MessageLog::query()
            ->where('channel', 'sms')
            ->where('status', 'failed')
            ->whereNull('resent_at')
            // A row that is itself a retry is never retried again: one extra
            // go per original message, no loops.
            ->whereNull('retry_of_id')
            ->where('created_at', '>=', $since)
            ->when($tenantId, fn ($q, $id) => $q->where('tenant_id', $id))
            ->whereNotNull('body')
            ->whereNotNull('to')
            ->orderBy('id')
            ->limit(min($limit, self::MAX_PER_RUN))
            ->get(['id', 'tenant_id', 'type', 'to', 'body', 'error', 'related_type', 'related_id']));

        foreach ($rows as $row) {
            $verdict = SmsFailure::classify($row->error);

            if (! $verdict['resendable'] || ($autoOnly && ! $verdict['auto'])) {
                $skipped++;

                continue;
            }

            // Claim it before sending. Two admins pressing the button at once,
            // or the sweep overlapping a click, must not double-text anyone.
            $claimed = TenantContext::withoutScoping(fn () => DB::table('message_logs')
                ->where('id', $row->id)
                ->whereNull('resent_at')
                ->update(['resent_at' => now()]));

            if (! $claimed) {
                $skipped++;

                continue;
            }

            // Remembered so the row the client is about to write can be found
            // again: UPDATE ... ORDER BY ... LIMIT is MySQL-only, so the new id
            // is read back rather than guessed at.
            $before = (int) TenantContext::withoutScoping(fn () => MessageLog::query()->max('id'));

            try {
                // The client re-checks suppression and writes its own log row.
                $result = TenantContext::withoutScoping(fn () => Sms::client($row->tenant_id)
                    ->about($row->type, $row->related_type, $row->related_id)
                    ->send([$row->to], (string) $row->body));

                ($result['sent'] ?? 0) > 0 ? $sent++ : $failed++;
            } catch (\Throwable $e) {
                $failed++;

                Log::warning('SMS resend failed', [
                    'message_log' => $row->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // Tie the new row back to the failure it replaces, so the log reads
            // as one story rather than two unrelated attempts.
            TenantContext::withoutScoping(fn () => DB::table('message_logs')
                ->where('id', '>', $before)
                ->where('channel', 'sms')
                ->where('to', $row->to)
                ->whereNull('retry_of_id')
                ->update(['retry_of_id' => $row->id]));
        }

        return [
            'candidates' => $rows->count(),
            'sent' => $sent,
            'failed' => $failed,
            'skipped' => $skipped,
        ];
    }

    /**
     * What is waiting, grouped by cause, so the admin knows what pressing the
     * button will actually do before they press it.
     *
     * @return array{total: int, resendable: int, auto: int, reasons: array<int, array{label: string, class: string, count: int, resendable: bool}>}
     */
    public function pending(CarbonInterface $since, ?int $tenantId = null): array
    {
        $rows = TenantContext::withoutScoping(fn () => MessageLog::query()
            ->where('channel', 'sms')
            ->where('status', 'failed')
            ->whereNull('resent_at')
            ->whereNull('retry_of_id')
            ->where('created_at', '>=', $since)
            ->when($tenantId, fn ($q, $id) => $q->where('tenant_id', $id))
            ->get(['error']));

        $reasons = [];
        $resendable = 0;
        $auto = 0;

        foreach ($rows as $row) {
            $verdict = SmsFailure::classify($row->error);

            $reasons[$verdict['label']] ??= [
                'label' => $verdict['label'],
                'class' => $verdict['class'],
                'count' => 0,
                'resendable' => $verdict['resendable'],
            ];
            $reasons[$verdict['label']]['count']++;

            $resendable += $verdict['resendable'] ? 1 : 0;
            $auto += $verdict['auto'] ? 1 : 0;
        }

        usort($reasons, fn ($a, $b) => $b['count'] <=> $a['count']);

        return [
            'total' => $rows->count(),
            'resendable' => $resendable,
            'auto' => $auto,
            'reasons' => $reasons,
        ];
    }
}
