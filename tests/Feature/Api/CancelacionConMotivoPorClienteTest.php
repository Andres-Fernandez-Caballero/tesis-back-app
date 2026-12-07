<?php

namespace Tests\Feature\Api;

use App\Enums\BookingCancelledBy;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Notifications\UserNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU007 / CU014 flujo 2A: el cliente puede mandar un motivo opcional al cancelar
 * (POST /bookings/{id}/cancel { reason }). Se guarda en el turno junto con quién
 * canceló, se avisa al local y al masajista, y la app lo ve en BookingResource.
 */
class CancelacionConMotivoPorClienteTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEscenario();

        Mail::fake();
        Notification::fake();

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
    }

    public function test_cliente_cancela_con_motivo_y_queda_guardado_en_el_turno()
    {
        $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-13 10:00'));
        $this->agregarPago($booking);

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel", ['reason' => 'Me surgió un viaje de trabajo.'])
            ->assertOk()
            ->assertJsonPath('data.cancellationReason', 'Me surgió un viaje de trabajo.')
            ->assertJsonPath('data.cancelledBy', 'client');

        $booking->refresh();
        $this->assertInstanceOf(BookingCancelled::class, $booking->state);
        $this->assertSame('Me surgió un viaje de trabajo.', $booking->cancellation_reason);
        $this->assertSame(BookingCancelledBy::CLIENT, $booking->cancelled_by);

        // El local y el masajista reciben el motivo en el aviso.
        $conMotivo = fn (UserNotification $n) => str_contains($n->body, 'Motivo: Me surgió un viaje de trabajo.');
        Notification::assertSentTo($this->owner, UserNotification::class, $conMotivo);
        Notification::assertSentTo($this->therapistUser, UserNotification::class, $conMotivo);
    }

    public function test_cliente_cancela_sin_motivo_y_el_motivo_queda_vacio()
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-13 10:00'));

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.cancellationReason', null)
            ->assertJsonPath('data.cancelledBy', 'client');

        $this->assertNull($booking->fresh()->cancellation_reason);
        Notification::assertSentTo($this->owner, UserNotification::class, fn ($n) => ! str_contains($n->body, 'Motivo:'));
    }

    public function test_motivo_de_mas_de_500_caracteres_devuelve_422_y_no_cancela()
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-13 10:00'));

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel", ['reason' => str_repeat('a', 501)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
    }

    // La app muestra el motivo en el detalle del turno cancelado (listado del cliente).
    public function test_el_listado_del_cliente_expone_el_motivo_de_cancelacion()
    {
        $booking = $this->crearReserva(BookingCancelled::$name, Carbon::parse('2026-12-13 10:00'));
        $booking->forceFill([
            'cancellation_reason' => 'El masajista está enfermo.',
            'cancelled_by' => BookingCancelledBy::THERAPIST,
        ])->save();

        Sanctum::actingAs($this->client);

        $this->getJson('/api/v1/bookings/client')
            ->assertOk()
            ->assertJsonPath('data.0.cancellationReason', 'El masajista está enfermo.')
            ->assertJsonPath('data.0.cancelledBy', 'therapist');
    }
}
