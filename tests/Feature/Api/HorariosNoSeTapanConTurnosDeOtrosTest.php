<?php

namespace Tests\Feature\Api;

use App\Models\Therapists\Availability;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Models\Therapists\Therapist;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU007/CU008: los horarios de un masajista solo se tapan con SUS turnos de
 * ESE día. Antes, un turno confirmado de cualquier masajista en cualquier
 * fecha tapaba ese horario en toda la agenda del local (p. ej. un masajista
 * nuevo que atiende los domingos no mostraba ningún horario).
 */
class HorariosNoSeTapanConTurnosDeOtrosTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    private Carbon $domingo;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-12 08:00'));
        $this->crearEscenario();
        $this->domingo = Carbon::parse('2026-12-13');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function horariosDelDia(string $fecha): array
    {
        $dia = collect($this->getJson("/api/v1/locals/{$this->local->id}/slots")->assertOk()->json('data'))
            ->firstWhere('date', $fecha);

        return collect($dia['slots'] ?? [])->pluck('startTime')->all();
    }

    public function test_un_turno_confirmado_de_otro_masajista_en_otra_fecha_no_tapa_el_horario()
    {
        // El masajista "de prueba" tiene un turno confirmado el lunes a las 10
        Availability::create(['therapist_id' => $this->therapist->id, 'day_of_week' => [1], 'start_time' => '10:00', 'end_time' => '12:00']);
        $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-14 10:00'));

        // Juan, nuevo, atiende solo los domingos de 10 a 12
        $user = User::factory()->create(['must_change_password' => false]);
        $juan = Therapist::create(['type' => 'MassageTherapist', 'local_id' => $this->local->id, 'user_id' => $user->id, 'nombre' => 'Juan', 'apellido' => 'Test', 'activo' => true]);
        Availability::create(['therapist_id' => $juan->id, 'day_of_week' => [7], 'start_time' => '10:00', 'end_time' => '12:00']);

        $this->assertSame(['10:00', '11:00'], $this->horariosDelDia('2026-12-13'));
        $this->assertSame(['11:00'], $this->horariosDelDia('2026-12-14'));
    }

    public function test_un_turno_esperando_pago_tapa_el_horario_del_masajista()
    {
        Availability::create(['therapist_id' => $this->therapist->id, 'day_of_week' => [7], 'start_time' => '10:00', 'end_time' => '12:00']);
        $this->crearReserva(BookingPendingPayment::$name, $this->domingo->copy()->setTime(10, 0));

        $this->assertSame(['11:00'], $this->horariosDelDia('2026-12-13'));
    }
}
