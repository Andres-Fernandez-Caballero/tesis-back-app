<?php

namespace App\Mail;

use App\Models\LocalRegistration;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * CU015 - Paso 7: aviso al admin de una nueva solicitud de alta de local.
 */
class NewLocalRegistrationAdminMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly LocalRegistration $registration,
        public readonly string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Nueva solicitud de alta: {$this->registration->nombre_local} — BodyFix",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.new-local-registration-admin',
        );
    }
}
