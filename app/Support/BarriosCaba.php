<?php

namespace App\Support;

/**
 * CU006: BodyFix funciona solo en CABA. Lista oficial de los 48 barrios
 * (nombres como los publica el Gobierno de la Ciudad). Es la única fuente
 * para el registro del local, su configuración y el filtro de la app.
 */
final class BarriosCaba
{
    public const ALL = [
        'Agronomía', 'Almagro', 'Balvanera', 'Barracas', 'Belgrano', 'Boedo',
        'Caballito', 'Chacarita', 'Coghlan', 'Colegiales', 'Constitución',
        'Flores', 'Floresta', 'La Boca', 'La Paternal', 'Liniers', 'Mataderos',
        'Monserrat', 'Monte Castro', 'Nueva Pompeya', 'Núñez', 'Palermo',
        'Parque Avellaneda', 'Parque Chacabuco', 'Parque Chas', 'Parque Patricios',
        'Puerto Madero', 'Recoleta', 'Retiro', 'Saavedra', 'San Cristóbal',
        'San Nicolás', 'San Telmo', 'Vélez Sarsfield', 'Versalles', 'Villa Crespo',
        'Villa del Parque', 'Villa Devoto', 'Villa General Mitre', 'Villa Lugano',
        'Villa Luro', 'Villa Ortúzar', 'Villa Pueyrredón', 'Villa Real',
        'Villa Riachuelo', 'Villa Santa Rita', 'Villa Soldati', 'Villa Urquiza',
    ];

    /** Variantes viejas que se guardaron con otra grafía → nombre oficial. */
    public const ALIASES = [
        'Montserrat' => 'Monserrat',
        'Villa Vélez Sarsfield' => 'Vélez Sarsfield',
        'Vélez Sársfield' => 'Vélez Sarsfield',
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return self::ALL;
    }

    /** @return array<string, string> para un <select> de Filament */
    public static function options(): array
    {
        return array_combine(self::ALL, self::ALL);
    }
}
