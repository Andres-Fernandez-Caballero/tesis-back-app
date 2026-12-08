<?php

namespace Tests\Feature\Api;

use App\Models\Therapists\Availability;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU008 — reservar turno. Flujo alternativo: el horario elegido ya pasó.
 * Hoy a las 23:00 no se pueden ofrecer ni reservar los turnos de las 09:00
 * del mismo día (ni el que está en curso).
 */
class NoSePuedeReservarHorarioPasadoTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
        $this->therapist->especialidades()->attach($this->especialidad->id);
        Availability::create([
            'therapist_id' => $this->therapist->id,
            'day_of_week' => [1, 2, 3, 4, 5, 6, 7],
            'start_time' => '09:00',
            'end_time' => '23:59',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_los_horarios_de_hoy_que_ya_pasaron_no_se_ofrecen(): void
    {
        Carbon::setTestNow(Carbon::today()->setTime(14, 30));
        Sanctum::actingAs($this->client);

        $dias = $this->getJson("/api/v1/locals/{$this->local->id}/slots?days_ahead=1")->assertOk()->json('data');
        $hoy = collect($dias)->firstWhere('date', Carbon::today()->toDateString());
        $horarios = collect($hoy['slots'] ?? [])->pluck('startTime');

        $this->assertNotContains('09:00', $horarios);
        $this->assertNotContains('14:00', $horarios, 'el turno en curso tampoco se ofrece');
        $this->assertContains('15:00', $horarios);

        $manana = collect($dias)->firstWhere('date', Carbon::tomorrow()->toDateString());
        $this->assertContains('09:00', collect($manana['slots'])->pluck('startTime'));
    }

    public function test_no_se_ofrecen_masajistas_para_un_horario_pasado(): void
    {
        Carbon::setTestNow(Carbon::today()->setTime(23, 0));
        Sanctum::actingAs($this->client);

        $this->getJson("/api/v1/locals/{$this->local->id}/masajistas?date=".Carbon::today()->toDateString().'&time=09:00')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_cliente_no_puede_reservar_un_horario_de_hoy_que_ya_paso(): void
    {
        Carbon::setTestNow(Carbon::today()->setTime(23, 0));
        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/locals/{$this->local->id}/bookings", [
            'masajista_id' => $this->therapist->id,
            'especialidad_id' => $this->especialidad->id,
            'date' => Carbon::today()->toDateString(),
            'start_time' => '09:00',
        ])->assertUnprocessable()->assertJsonPath('message', 'Ese horario ya pasó. Elegí uno más adelante.');

        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_cliente_puede_reservar_un_horario_de_hoy_que_todavia_no_paso(): void
    {
        Carbon::setTestNow(Carbon::today()->setTime(9, 30));
        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/locals/{$this->local->id}/bookings", [
            'masajista_id' => $this->therapist->id,
            'especialidad_id' => $this->especialidad->id,
            'date' => Carbon::today()->toDateString(),
            'start_time' => '11:00',
        ])->assertCreated();
    }
}
