<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * "You've been added to <organiser> on Tikooh" or "Reset your password".
 * Carries a one-time sign-in link, so LogSentEmail stores it without a body.
 */
class AccountMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $kind,
        public string $url,
        public ?string $invitedBy = null,
    ) {}

    public function envelope(): Envelope
    {
        $org = $this->user->tenant?->organization_name;

        return new Envelope(subject: $this->kind === 'invite'
            ? ($org ? "You've been added to {$org} on Tikooh" : "You've been added to Tikooh")
            : 'Reset your Tikooh password');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.account', with: [
            'invite' => $this->kind === 'invite',
            'name' => $this->user->name,
            'email' => $this->user->email,
            'org' => $this->user->tenant?->organization_name,
            'roleLabel' => $this->user->role === User::ROLE_STAFF ? 'door staff (check-in and guest list)' : 'an organiser',
            'url' => $this->url,
            'invitedBy' => $this->invitedBy,
        ]);
    }
}
