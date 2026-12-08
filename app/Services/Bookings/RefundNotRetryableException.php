<?php

namespace App\Services\Bookings;

use RuntimeException;

/** El reembolso no está fallido (ya salió o hay otro intento en curso). Mensaje apto para el admin. */
class RefundNotRetryableException extends RuntimeException
{
    public static function notFailed(): self
    {
        return new self('Este reembolso no está fallido: ya se emitió o hay otro intento en curso.');
    }
}
