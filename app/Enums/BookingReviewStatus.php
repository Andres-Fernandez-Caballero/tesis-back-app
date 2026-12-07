<?php

namespace App\Enums;

/**
 * Estado de la calificación de un turno finalizado (CU010).
 *
 * - PENDING: el turno se finalizó y el cliente todavía puede calificarlo (48 hs).
 * - RATED: el cliente lo calificó.
 * - NOT_RATED: venció el plazo de 48 hs sin calificación (flujo alternativo 4A).
 *
 * Los turnos que no están finalizados tienen review_status = null.
 */
enum BookingReviewStatus: string
{
    case PENDING = 'pending';
    case RATED = 'rated';
    case NOT_RATED = 'not_rated';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pendiente de calificación',
            self::RATED => 'Calificado',
            self::NOT_RATED => 'No calificado',
        };
    }
}
