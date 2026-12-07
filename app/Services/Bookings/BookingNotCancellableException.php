<?php

namespace App\Services\Bookings;

use RuntimeException;

/**
 * El turno no se puede cancelar (por ahora: su fecha/hora ya pasó, CU007).
 * El mensaje es apto para mostrarle al usuario.
 */
class BookingNotCancellableException extends RuntimeException
{
    public static function alreadyStarted(): self
    {
        return new self('Este turno ya pasó: no se puede cancelar.');
    }
}
