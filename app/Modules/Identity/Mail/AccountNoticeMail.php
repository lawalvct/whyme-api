<?php

namespace App\Modules\Identity\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Sent instead of a code when an email sign-up can't go ahead: the phone
 * number or the email already belongs to an account (ACC03). The API answers
 * the same either way.
 */
class AccountNoticeMail extends Mailable
{
    /**
     * @param  'already_registered'|'email_in_use'  $notice
     */
    public function __construct(public readonly string $notice) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __("email.{$this->notice}_subject"));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.account-notice', with: [
            'body' => __("email.{$this->notice}_body"),
        ]);
    }
}
