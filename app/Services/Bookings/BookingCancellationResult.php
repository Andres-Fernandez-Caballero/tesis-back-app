<?php

namespace App\Services\Bookings;

/**
 * Resultado de cancelar un turno: cuánto corresponde reembolsar y si el
 * reembolso por Mercado Pago salió bien.
 */
final class BookingCancellationResult
{
    public const REFUND_NONE = 'none';

    public const REFUND_REFUNDED = 'refunded';

    public const REFUND_FAILED = 'failed';

    public function __construct(
        public readonly string $refundStatus,
        public readonly ?int $percentage = null,
        public readonly ?float $amount = null,
    ) {}

    public static function withoutPayment(): self
    {
        return new self(self::REFUND_NONE);
    }

    public function hadPayment(): bool
    {
        return $this->refundStatus !== self::REFUND_NONE;
    }

    public function refunded(): bool
    {
        return $this->refundStatus === self::REFUND_REFUNDED;
    }

    public function failed(): bool
    {
        return $this->refundStatus === self::REFUND_FAILED;
    }

    /** Monto con formato de pesos para los mensajes ($7.500). */
    public function formattedAmount(): string
    {
        return '$'.number_format((float) $this->amount, 0, ',', '.');
    }

    public function toArray(): ?array
    {
        if (! $this->hadPayment()) {
            return null;
        }

        return [
            'percentage' => $this->percentage,
            'amount' => $this->amount,
            'status' => $this->refundStatus,
        ];
    }
}
