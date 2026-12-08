<?php

namespace Tests\Feature\Api;

use App\Models\Therapists\Availability;
use App\Models\Therapists\AvailabilityException;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * Fase 4 (M4), CU008 y R4: al reservar o reprogramar, el horario tiene que estar dentro
 * de la disponibilidad del masajista. Antes solo se miraba que no se superpusiera con
 * otro turno, así que con un POST a mano se reservaba a las 3 AM o en un día bloqueado.
 */
class ReservaFueraDeLaDisponibilidadTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    private Carbon $dia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
        $this->therapist->especialidades()->attach($this->especialidad->id);
        Availability::create([
            'therapist_id' => $this->therapist->id,
            'day_of_week' => [1, 2, 3, 4, 5, 6, 7],
            'start_time' => '09:00',
            'end_time' => '18:00',
        ]);
        $this->dia = now()->addDays(3)->startOfDay();
        Sanctum::actingAs($this->client);
    }

    private function reservar(string $hora, ?Carbon $dia = null): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/v1/locals/{$this->local->id}/bookings", [
            'masajista_id' => $this->therapist->id,
            'especialidad_id' => $this->especialidad->id,
            'date' => ($dia ?? $this->dia)->toDateString(),
            'start_time' => $hora,
        ]);
    }

    public function test_dentro_del_horario_del_masajista_se_reserva(): void
    {
        $this->reservar('10:00')->assertCreated();
    }

    public function test_no_se_reserva_fuera_del_horario_del_masajista(): void
    {
        $this->reservar('03:00')->assertUnprocessable()
            ->assertJsonPath('message', 'El masajista no atiende en ese horario. Elegí otro.');
        $this->reservar('17:30')->assertUnprocessable(); // termina 18:30, después del cierre

        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_no_se_reserva_un_dia_bloqueado_por_el_masajista(): void
    {
        AvailabilityException::create([
            'therapist_id' => $this->therapist->id,
            'date' => $this->dia->toDateString(),
            'start_time' => null,
            'end_time' => null,
            'reason' => 'Vacaciones',
        ]);

        $this->reservar('10:00')->assertUnprocessable();
    }

    public function test_no_se_reserva_un_turno_que_pasa_la_medianoche(): void
    {
        Availability::query()->update(['start_time' => '00:00', 'end_time' => '23:59']);

        $this->reservar('23:30')->assertUnprocessable()
            ->assertJsonPath('message', 'El turno no puede terminar después de la medianoche.');
    }

    public function test_no_se_reserva_con_mas_de_60_dias_de_anticipacion(): void
    {
        $this->reservar('10:00', now()->addDays(61))->assertUnprocessable()->assertJsonValidationErrors('date');
    }

    public function test_no_se_reprograma_fuera_del_horario_del_masajista(): void
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, $this->dia->copy()->setTime(10, 0));
        $this->agregarPago($booking);

        $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => $this->dia->toDateString(),
            'start_time' => '20:00',
        ])->assertUnprocessable()->assertJsonPath('message', 'El masajista no atiende en ese horario. Elegí otro.');

        $this->assertSame(0, $booking->fresh()->reschedule_count);
    }
}
