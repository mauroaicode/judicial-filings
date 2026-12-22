<?php

declare(strict_types=1);

namespace Src\Application\Shared\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Correo institucional de agradecimiento y saludo de Navidad para todos los usuarios registrados.
 */
class ChristmasGreetingMailable extends Mailable
{
    use Queueable;
    use SerializesModels;

    public const SUBJECT = 'NotiJudicial — En Navidad celebramos la confianza que nos une';

    public function __construct(
        public readonly ?string $recipientName = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: self::SUBJECT,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.christmas-greeting',
            with: [
                'recipientName' => $this->recipientName,
                'embedFooterLogo' => true,
            ],
        );
    }
}
