<?php

namespace App\Enums;

/**
 * Quién cancela un turno. Define el porcentaje de reembolso (R1–R3) y a quién
 * hay que avisar (CU007).
 */
enum BookingCancelledBy: string
{
    case CLIENT = 'client';
    case LOCAL = 'local';
    case THERAPIST = 'therapist';
    // El sistema: pago aprobado tarde para un horario que ya no está libre.
    case SYSTEM = 'system';

    public function label(): string
    {
        return match ($this) {
            self::CLIENT => 'el cliente',
            self::LOCAL => 'el local',
            self::THERAPIST => 'el masajista',
            self::SYSTEM => 'el sistema',
        };
    }
}
