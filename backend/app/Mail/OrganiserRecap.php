<?php

namespace App\Mail;

use App\Models\OrganiserFeedback;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

/**
 * "Here's how it went" — the email an organiser gets after their event ends.
 *
 * Two jobs in one. It hands them the numbers they would otherwise have to go
 * looking for, which is the reason they open it; and it asks the one question
 * the platform has never asked the people paying it 10%.
 */
class OrganiserRecap extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public OrganiserFeedback $feedback,
        public array $recap,
    ) {}

    public function envelope(): Envelope
    {
        $title = $this->feedback->event?->title ?? 'your event';

        return new Envelope(subject: "How {$title} went — your numbers");
    }

    public function content(): Content
    {
        $event = $this->feedback->event;
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        return new Content(
            view: 'mail.organiser-recap',
            with: [
                'feedback' => $this->feedback,
                'event' => $event,
                'recap' => $this->recap,
                'organiser' => $this->feedback->tenant?->contact_person
                    ?: $this->feedback->tenant?->organization_name,
                'dashboardUrl' => $frontend.'/dashboard',
                'newEventUrl' => $frontend.'/events',
                'guestsUrl' => $frontend.'/guests',
                // One tap per score, so the answer costs nothing.
                'scoreUrls' => collect(range(1, 5))
                    ->mapWithKeys(fn (int $score) => [$score => self::scoreUrl($this->feedback, $score)])
                    ->all(),
            ],
        );
    }

    /** Signed and relative, so the score cannot be edited to another's event. */
    public static function scoreUrl(OrganiserFeedback $feedback, int $score): string
    {
        return rtrim((string) config('app.url'), '/')
            .URL::signedRoute('organiser.feedback', [
                'feedback' => $feedback->id,
                'score' => $score,
            ], absolute: false);
    }
}
