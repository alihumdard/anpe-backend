<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** The evening report a director receives on their agents (§10). */
class DailyAgentReport extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, object>  $lignes  One row per agent supervised.
     */
    public function __construct(
        public string $date,
        public string $directeur,
        public array $lignes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Rapport quotidien des agents — {$this->date}",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.daily-agent-report', with: [
            'agence' => config('anpe.agence'),
        ]);
    }
}
