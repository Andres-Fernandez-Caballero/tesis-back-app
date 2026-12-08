<?php

namespace App\Mail;

use App\Models\Therapists\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class BookingRefundNoticeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Booking $booking,
        public readonly int $refundPercentage,
        public readonly float $refundAmount,
        // Motivo por el que falló el reembolso automático por Mercado Pago.
        public readonly ?string $refundError = null,
        // Reembolso de un pago duplicado (la reserva ya estaba paga), no de una cancelación.
        public readonly bool $duplicatePayment = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Reembolso manual pendiente — Turno #{$this->booking->id}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.booking-refund-notice',
        );
    }
}
