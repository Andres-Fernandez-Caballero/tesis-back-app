<?php

namespace App\Services\Geo;

/**
 * Rectángulo que contiene a CABA (CU006/CU015: BodyFix funciona solo en la
 * Ciudad). Es aproximado: alcanza para rechazar direcciones de otra ciudad,
 * no para distinguir una cuadra del otro lado de la General Paz.
 */
final class CabaBounds
{
    public const SOUTH = -34.706;

    public const NORTH = -34.526;

    public const WEST = -58.532;

    public const EAST = -58.335;

    public static function contains(float $lat, float $lng): bool
    {
        return $lat >= self::SOUTH && $lat <= self::NORTH
            && $lng >= self::WEST && $lng <= self::EAST;
    }
}
