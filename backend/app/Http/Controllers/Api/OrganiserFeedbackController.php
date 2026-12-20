<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrganiserFeedback;
use App\Services\Notify\Telegram;
use App\Support\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The one-tap score from the post-event email, and the comment box that
 * follows it.
 *
 * No login: the link is signed per feedback row, which is the only way an
 * organiser answers at all. Unlike the unsubscribe links, recording a score is
 * safe for a mail scanner to trigger — the worst case is an unmeant score the
 * organiser can correct by tapping the right one, which is a far smaller cost
 * than making them click twice and losing most of the answers.
 */
class OrganiserFeedbackController extends Controller
{
    /**
     * What organisers have said, for the platform admin. Newest first,
     * answered ones first — an unanswered ask is a row with no verdict yet.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'per_page' => ['sometimes', 'integer'],
        ]);

        return TenantContext::withoutScoping(function () use ($data) {
            $answered = OrganiserFeedback::query()->whereNotNull('score');

            $scores = (clone $answered)->pluck('score');

            return response()->json([
                'summary' => [
                    'asked' => OrganiserFeedback::query()->count(),
                    'answered' => $scores->count(),
                    'average' => $scores->count() ? round($scores->avg(), 2) : null,
                    'promoters' => $scores->filter(fn ($s) => $s >= 4)->count(),
                    'passives' => $scores->filter(fn ($s) => $s === 3)->count(),
                    'detractors' => $scores->filter(fn ($s) => $s <= 2)->count(),
                ],
                'feedback' => OrganiserFeedback::query()
                    ->with('tenant:id,organization_name,contact_person', 'event:id,uuid,title,start_date')
                    ->orderByRaw('answered_at IS NULL')
                    ->orderByDesc('answered_at')
                    ->orderByDesc('id')
                    ->paginate((int) ($data['per_page'] ?? 25))
                    ->through(fn (OrganiserFeedback $row) => [
                        'id' => $row->id,
                        'score' => $row->score,
                        'sentiment' => $row->sentiment(),
                        'comment' => $row->comment,
                        'organiser' => $row->tenant?->organization_name,
                        'contact' => $row->tenant?->contact_person,
                        'event' => $row->event?->only(['uuid', 'title', 'start_date']),
                        'snapshot' => $row->snapshot,
                        'asked_at' => $row->asked_at,
                        'answered_at' => $row->answered_at,
                    ]),
            ]);
        });
    }

    public function store(int $feedback, int $score): View
    {
        abort_unless($score >= 1 && $score <= 5, 404);

        $row = TenantContext::withoutScoping(fn () => OrganiserFeedback::withoutGlobalScope('tenant')
            ->with('tenant:id,organization_name', 'event:id,title')
            ->findOrFail($feedback));

        $first = $row->score === null;

        TenantContext::withoutScoping(fn () => $row->update([
            'score' => $score,
            'answered_at' => now(),
        ]));

        // A low score is a churn warning worth a human reading the same day.
        if ($first && $score <= 2) {
            Telegram::send(
                "⚠️ <b>Organiser rated Tikooh {$score}/5</b>\n"
                .Telegram::e((string) $row->tenant?->organization_name)
                .' — after '.Telegram::e((string) $row->event?->title)
                ."\nWorth a call before they try somebody else.",
                dedupeKey: 'feedback:'.$row->id,
                dedupeMinutes: 1440,
            );
        }

        return view('feedback.organiser', [
            'feedback' => $row->fresh(),
            'score' => $score,
            'saved' => false,
        ]);
    }

    /** The optional "anything else?" box on that page. */
    public function comment(Request $request, int $feedback): View
    {
        $data = $request->validate([
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $row = TenantContext::withoutScoping(fn () => OrganiserFeedback::withoutGlobalScope('tenant')
            ->with('tenant:id,organization_name', 'event:id,title')
            ->findOrFail($feedback));

        $comment = trim((string) ($data['comment'] ?? ''));

        if ($comment !== '') {
            TenantContext::withoutScoping(fn () => $row->update([
                'comment' => $comment,
                'answered_at' => $row->answered_at ?? now(),
            ]));

            Telegram::send(
                "💬 <b>Organiser feedback</b> ({$row->score}/5)\n"
                .Telegram::e((string) $row->tenant?->organization_name)
                .' — '.Telegram::e((string) $row->event?->title)
                ."\n\n".Telegram::e($comment),
                dedupeKey: 'feedback-comment:'.$row->id,
                dedupeMinutes: 60,
            );
        }

        return view('feedback.organiser', [
            'feedback' => $row->fresh(),
            'score' => $row->score,
            'saved' => true,
        ]);
    }
}
