<?php

namespace Tests\Feature\Api;

use App\Enums\PaymentStatus;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU008 (reservar) y R4 (reprogramar): dos clientes no pueden quedarse con el
 * mismo horario del mismo masajista. El chequeo de conflicto se hace dentro de
 * la transacción, con el masajista bloqueado (lockForUpdate).
 *
 * La carrera se simula: otro request "confirma" una reserva en ese horario justo
 * cuando empieza la transacción (después de las validaciones previas).
 */
class ReservaConcurrenteMismoHorarioTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEscenario();
        $this->therapist->especialidades()->attach($this->especialidad->id);
        \App\Models\Therapists\Availability::create(['therapist_id' => $this->therapist->id, 'day_of_week' => [1, 2, 3, 4, 5, 6, 7], 'start_time' => '00:00', 'end_time' => '23:59']);
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));
    }

    /** Al empezar la primera transacción, otro cliente ocupa ese horario. */
    private function otroClienteReservaAlEmpezarLaTransaccion(string $date, string $start, string $end): void
    {
        $hecho = false;

        Event::listen(TransactionBeginning::class, function () use (&$hecho, $date, $start, $end) {
            if ($hecho) {
                return;
            }
            $hecho = true;

            Booking::create([
                'therapist_id' => $this->therapist->id,
                'local_id' => $this->local->id,
                'especialidad_id' => $this->especialidad->id,
                'user_id' => User::factory()->create()->id,
                'date' => $date,
                'start_time' => $start,
                'end_time' => $end,
                'price' => 100,
                'state' => BookingPendingPayment::$name,
            ]);
        });
    }

    public function test_dos_clientes_no_pueden_reservar_el_mismo_horario_a_la_vez()
    {
        $this->otroClienteReservaAlEmpezarLaTransaccion('2026-12-10', '15:00:00', '16:00:00');

        Sanctum::actingAs($this->client);
        $this->postJson("/api/v1/locals/{$this->local->id}/bookings", [
            'masajista_id' => $this->therapist->id,
            'especialidad_id' => $this->especialidad->id,
            'date' => '2026-12-10',
            'start_time' => '15:00',
        ])->assertStatus(422)->assertJsonPath('message', 'El turno seleccionado ya no está disponible.');

        $this->assertSame(1, Booking::whereDate('date', '2026-12-10')->count());
    }

    public function test_no_se_puede_reprogramar_a_un_horario_que_otro_cliente_toma_a_la_vez()
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-10 10:00'));
        $this->agregarPago($booking, PaymentStatus::APPROVED);

        $this->otroClienteReservaAlEmpezarLaTransaccion('2026-12-10', '17:00:00', '18:00:00');

        Sanctum::actingAs($this->client);
        $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '17:00',
        ])->assertStatus(422)->assertJsonPath('message', 'El horario seleccionado no está disponible.');

        $this->assertSame('10:00', substr($booking->fresh()->start_time, 0, 5));
        $this->assertSame(0, $booking->fresh()->reschedule_count);
    }
}
