<?php

namespace Tests\Feature\Api;

use App\Models\Therapists\Availability;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * Fase 4 (revisión #12), CU008: un turno que empieza justo cuando termina otro no se
 * superpone. Las horas se comparan siempre como HH:MM:SS; si no, "10:00:00" > "10:00"
 * da verdadero comparando texto (SQLite) y falso como TIME (MySQL).
 */
class TurnosPegadosNoChocanTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
        $this->therapist->especialidades()->attach($this->especialidad->id);
        Availability::create(['therapist_id' => $this->therapist->id, 'day_of_week' => [1, 2, 3, 4, 5, 6, 7], 'start_time' => '00:00', 'end_time' => '23:59']);
        Sanctum::actingAs($this->client);
    }

    private function reservar(string $hora): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/v1/locals/{$this->local->id}/bookings", [
            'masajista_id' => $this->therapist->id,
            'especialidad_id' => $this->especialidad->id,
            'date' => now()->addDays(2)->toDateString(),
            'start_time' => $hora,
        ]);
    }

    public function test_se_puede_reservar_justo_despues_de_otro_turno(): void
    {
        $this->crearReserva(BookingConfirmed::$name, now()->addDays(2)->setTime(9, 0)); // 09:00:00 a 10:00:00

        $this->reservar('10:00')->assertCreated();
    }

    public function test_se_puede_reservar_justo_antes_de_otro_turno_y_se_guarda_con_segundos(): void
    {
        $this->reservar('10:00')->assertCreated();
        $this->assertSame('10:00:00', Booking::sole()->getRawOriginal('start_time'));

        $this->reservar('09:00')->assertCreated();
        $this->reservar('09:30')->assertUnprocessable(); // este sí se superpone
    }
}
