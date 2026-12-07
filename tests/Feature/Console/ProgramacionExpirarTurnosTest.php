<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * CU021: los turnos vencidos se expiran todos los días a las 00:00 hora argentina.
 */
class ProgramacionExpirarTurnosTest extends TestCase
{
    public function test_expirar_turnos_corre_a_medianoche_hora_argentina(): void
    {
        $evento = collect(app(Schedule::class)->events())
            ->first(fn (Event $e) => str_contains((string) $e->command, 'bookings:expire'));

        $this->assertNotNull($evento, 'bookings:expire no está programado');
        $this->assertSame('0 0 * * *', $evento->expression);
        $this->assertSame('America/Argentina/Buenos_Aires', (string) $evento->timezone);
        // La timezone global de la app no se toca.
        $this->assertSame('UTC', config('app.timezone'));
    }
}
