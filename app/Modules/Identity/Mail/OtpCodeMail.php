<?php

namespace App\Modules\Identity\Mail;

use App\Modules\Identity\Enums\OtpPurpose;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A one-time code by email: chosen at sign-up instead of SMS, and used later
 * for accounts confirmed only by email. Sent at once, never queued: the person
 * is waiting on the screen for it.
 */
class OtpCodeMail extends Mailable
{
    public function __construct(
        public readonly string $code,
        public readonly int $minutes,
        public readonly OtpPurpose $purpose,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('email.otp_subject', ['code' => $this->code]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.otp-code', with: [
            'intro' => __('email.otp_intro_'.$this->purpose->value),
        ]);
    }
}
