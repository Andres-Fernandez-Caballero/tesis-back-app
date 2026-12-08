<?php

namespace App\Services\Bookings;

use RuntimeException;

/**
 * El turno no se puede cancelar: su fecha/hora ya pasó (CU007) o ya está cancelado.
 * El mensaje es apto para mostrarle al usuario.
 */
class BookingNotCancellableException extends RuntimeException
{
    public static function alreadyStarted(): self
    {
        return new self('Este turno ya pasó: no se puede cancelar.');
    }

    /** Ya lo canceló otro request (p. ej. doble tap o el local a la vez). */
    public static function alreadyCancelled(): self
    {
        return new self('El turno ya está cancelado.');
    }
}
