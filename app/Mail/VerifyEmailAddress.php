<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** The link a new job seeker or employer follows to confirm their address (§6.1). */
class VerifyEmailAddress extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $nom,
        public string $lien,
        public int $validiteHeures,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirmez votre adresse e-mail — ANPE');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.verify-email', with: [
            'agence' => config('anpe.agence'),
        ]);
    }
}
