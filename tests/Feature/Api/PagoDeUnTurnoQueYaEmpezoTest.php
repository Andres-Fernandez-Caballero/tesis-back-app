<?php

namespace Tests\Feature\Api;

use App\Enums\PaymentStatus;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Services\MercadoPagoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * Fase 4 (revisión #8), CU009 flujo alternativo: el cliente paga cuando el turno ya
 * empezó (reservó 09:58 un turno de 10:00 y pagó 10:05, antes del cron). No se puede
 * confirmar un turno pasado: se cancela y se le devuelve el 100%.
 */
class PagoDeUnTurnoQueYaEmpezoTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    public function test_un_pago_que_llega_cuando_el_turno_ya_empezo_no_lo_confirma_y_se_reembolsa(): void
    {
        Notification::fake();
        $this->crearEscenario();
        $booking = $this->crearReserva(BookingPendingPayment::$name, now()->subMinutes(5));
        $payment = $this->agregarPago($booking, PaymentStatus::PENDING, externalId: '777001');
        $calls = $this->fakeRefunds();

        $outcome = app(MercadoPagoService::class)->processPayment($booking, $payment);

        $this->assertSame(MercadoPagoService::PAYMENT_SLOT_TAKEN, $outcome);
        $this->assertInstanceOf(BookingCancelled::class, $booking->fresh()->state);
        $this->assertSame([['777001', null]], $calls->getArrayCopy(), 'se devuelve el 100%');
    }
}
