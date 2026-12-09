<?php

namespace App\Mail;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Correo al cliente (acuse o seguimiento). Sale desde MAIL_FROM_ADDRESS con el nombre del vendedor y las respuestas
 * van al vendedor. Lleva el enlace para darse de baja (también en el encabezado List-Unsubscribe, de un clic).
 * Si se encola (acuse), el trabajo queda cifrado con APP_KEY en la tabla jobs.
 */
class SeguimientoCliente extends Mailable implements ShouldBeEncrypted
{
    public function __construct(
        public string $asunto,
        public string $cuerpo,
        public string $remitente,
        public ?string $responderA,
        public ?string $responderNombre,
        public string $bajaUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->remitente),
            replyTo: $this->responderA ? [new Address($this->responderA, (string) $this->responderNombre)] : [],
            subject: $this->asunto,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.seguimiento',
            text: 'emails.seguimiento-texto',
            with: ['cuerpo' => $this->cuerpo, 'baja' => $this->bajaUrl, 'empresa' => config('empresa.nombre')],
        );
    }

    public function headers(): Headers
    {
        return new Headers(text: [
            'List-Unsubscribe' => '<'.$this->bajaUrl.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }
}
