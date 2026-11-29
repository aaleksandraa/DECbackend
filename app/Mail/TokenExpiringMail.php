<?php

namespace App\Mail;

use App\Models\SocialIntegration;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class TokenExpiringMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public SocialIntegration $integration,
        public int $daysRemaining
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Frizerino: Meta integracija uskoro ističe',
        );
    }

    public function content(): Content
    {
        $salonName = $this->integration->salon?->name ?? 'Salon';
        $expiresAt = $this->integration->token_expires_at?->format('d.m.Y H:i') ?? 'nepoznato';
        $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        return new Content(
            text: 'emails.token-expiring-text',
            with: [
                'salonName' => $salonName,
                'platform' => $this->integration->platform,
                'expiresAt' => $expiresAt,
                'daysRemaining' => $this->daysRemaining,
                'reconnectUrl' => "{$frontendUrl}/dashboard?section=social-integrations",
            ],
        );
    }
}
