<?php

namespace App\Services\Payments;

/**
 * external_reference de las preferences de Mercado Pago (auditoría C4).
 *
 * Las preferences nuevas llevan prefijo ('booking:{id}' / 'subscription:{id}')
 * para que un pago de una reserva no se pueda usar para activar una suscripción
 * ni al revés. Las preferences viejas tienen solo el id numérico (legacy): esas
 * se aceptan únicamente si el pago coincide con la preference registrada.
 */
final class MercadoPagoReference
{
    public const BOOKING = 'booking';

    public const SUBSCRIPTION = 'subscription';

    public const LEGACY = 'legacy';

    private function __construct(
        public readonly string $kind,
        public readonly int $id,
    ) {}

    public static function forBooking(int $bookingId): string
    {
        return self::BOOKING.':'.$bookingId;
    }

    public static function forSubscription(int $subscriptionId): string
    {
        return self::SUBSCRIPTION.':'.$subscriptionId;
    }

    public static function parse(mixed $reference): ?self
    {
        $reference = trim((string) $reference);

        if (preg_match('/^(booking|subscription):([1-9]\d*)$/', $reference, $m)) {
            return new self($m[1], (int) $m[2]);
        }

        if (preg_match('/^[1-9]\d*$/', $reference)) {
            return new self(self::LEGACY, (int) $reference);
        }

        return null;
    }

    public function isLegacy(): bool
    {
        return $this->kind === self::LEGACY;
    }

    /** ¿Puede referirse a una reserva? (prefijo booking o formato viejo). */
    public function mayBeBooking(): bool
    {
        return $this->kind === self::BOOKING || $this->isLegacy();
    }

    /** ¿Puede referirse a una suscripción? (prefijo subscription o formato viejo). */
    public function mayBeSubscription(): bool
    {
        return $this->kind === self::SUBSCRIPTION || $this->isLegacy();
    }
}
