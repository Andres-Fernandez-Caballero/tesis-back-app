<?php

namespace Tests\Feature\Console;

use App\Enums\BookingCancelledBy;
use App\Enums\PaymentStatus;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Notifications\UserNotification;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU003 / M1: bookings:cancel-unpaid cancela las reservas que no se pagaron en
 * 8 minutos. Corre en paralelo con el webhook de Mercado Pago: tiene que
 * re-leer el turno bloqueado dentro de la transacción y no cancelar uno que el
 * webhook ya confirmó.
 */
class CancelarReservasImpagasTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEscenario();
        Notification::fake();
    }

    private function reservaImpagaVencida(): Booking
    {
        $booking = $this->crearReserva(BookingPendingPayment::$name);
        $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);
        Booking::whereKey($booking->id)->update(['created_at' => now()->subMinutes(10)]);

        return $booking;
    }

    public function test_cancela_la_reserva_impaga_por_timeout_y_registra_que_fue_el_sistema()
    {
        $booking = $this->reservaImpagaVencida();

        $this->artisan('bookings:cancel-unpaid')->assertSuccessful();

        $fresh = $booking->fresh();
        $this->assertInstanceOf(BookingCancelled::class, $fresh->state);
        $this->assertSame(BookingCancelledBy::SYSTEM, $fresh->cancelled_by);
        $this->assertSame(Booking::CANCELLATION_REASON_PAYMENT_TIMEOUT, $fresh->cancellation_reason);
        Notification::assertSentTo($this->client, UserNotification::class, fn ($n) => $n->title === 'Reserva cancelada');
    }

    // Carrera: el webhook confirma el turno entre el SELECT del cron y su transacción.
    public function test_no_cancela_un_turno_que_el_webhook_confirmo_mientras_corria_el_cron()
    {
        $booking = $this->reservaImpagaVencida();

        $confirmado = false;
        Event::listen(TransactionBeginning::class, function () use ($booking, &$confirmado) {
            if (! $confirmado) {
                $confirmado = true;
                Booking::whereKey($booking->id)->update(['state' => BookingConfirmed::$name]);
                $booking->transaction->payments()->update(['payment_status' => PaymentStatus::APPROVED->value]);
            }
        });

        $this->artisan('bookings:cancel-unpaid')->assertSuccessful();

        $this->assertTrue($confirmado);
        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
        Notification::assertNothingSent();
    }

    // Con el pago ya aprobado (aunque el estado todavía no se haya actualizado) no se cancela.
    public function test_no_cancela_una_reserva_que_ya_tiene_un_pago_aprobado()
    {
        $booking = $this->reservaImpagaVencida();
        $booking->transaction->payments()->update(['payment_status' => PaymentStatus::APPROVED->value]);

        $this->artisan('bookings:cancel-unpaid')->assertSuccessful();

        $this->assertInstanceOf(BookingPendingPayment::class, $booking->fresh()->state);
    }
}
