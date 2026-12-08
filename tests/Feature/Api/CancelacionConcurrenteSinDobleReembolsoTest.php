<?php

namespace Tests\Feature\Api;

use App\Enums\BookingCancelledBy;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Models\Payments\PaymentRefund;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\User;
use App\Services\Bookings\BookingCancellationService;
use App\Services\Bookings\BookingNotCancellableException;
use App\Services\MercadoPagoService;
use App\Services\Payments\RefundOutcome;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU007 / CU009 (R1–R3): dos cancelaciones simultáneas del mismo turno pago
 * (dos taps del cliente, o el cliente y el local a la vez) no pueden pedir dos
 * reembolsos a Mercado Pago. La cancelación bloquea el turno y el pago, y marca
 * el pago como "reembolso en curso" ANTES de llamar a MP.
 *
 * La concurrencia se simula: la segunda cancelación se dispara mientras la
 * primera está "esperando" a Mercado Pago, con una instancia del turno leída
 * antes de la primera (como la tendría el segundo request).
 */
class CancelacionConcurrenteSinDobleReembolsoTest extends TestCase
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

    /**
     * Simula MP: en la primera llamada a refund() ejecuta $duranteElReembolso
     * (la "otra" cancelación). Devuelve las llamadas registradas.
     */
    private function refundQueDisparaOtraCancelacion(callable $duranteElReembolso, ?RefundOutcome $outcome = null): \ArrayObject
    {
        $calls = new \ArrayObject;
        $outcome ??= RefundOutcome::success('refund-1');

        $this->partialMock(MercadoPagoService::class, function (MockInterface $mock) use ($calls, $outcome, $duranteElReembolso) {
            $mock->shouldReceive('refund')->andReturnUsing(function (string $id, ?float $amount = null) use ($calls, $outcome, $duranteElReembolso) {
                $calls[] = [$id, $amount];

                if (count($calls) === 1) {
                    $duranteElReembolso();
                }

                return $outcome;
            });
        });

        return $calls;
    }

    // CU007 FA (doble tap del cliente): el segundo pedido no reembolsa de nuevo.
    public function test_segunda_cancelacion_mientras_mp_procesa_el_reembolso_no_pide_otro_reembolso()
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-13 10:00'));
        $payment = $this->agregarPago($booking, externalId: '777001');

        // Instancia leída por el "segundo request" antes de que el primero cancele.
        $vieja = Booking::find($booking->id);
        $estadoDuranteMp = null;
        $segunda = null;

        $calls = $this->refundQueDisparaOtraCancelacion(function () use ($vieja, $payment, &$estadoDuranteMp, &$segunda) {
            $estadoDuranteMp = $payment->fresh()->payment_status;

            try {
                app(BookingCancellationService::class)->cancel($vieja, BookingCancelledBy::CLIENT);
            } catch (BookingNotCancellableException $e) {
                $segunda = $e;
            }
        });

        $result = app(BookingCancellationService::class)->cancel($booking, BookingCancelledBy::CLIENT);

        $this->assertTrue($result->refunded());
        $this->assertSame([['777001', null]], $calls->getArrayCopy());
        // Mientras MP procesa, el pago ya no figura como APPROVED.
        $this->assertEquals(PaymentStatus::REFUND_PENDING, $estadoDuranteMp);
        $this->assertInstanceOf(BookingNotCancellableException::class, $segunda);
        $this->assertSame('El turno ya está cancelado.', $segunda->getMessage());

        $this->assertEquals(PaymentStatus::REFUNDED, $payment->fresh()->payment_status);
        $this->assertSame(1, PaymentRefund::where('payment_id', $payment->id)->count());
        $this->assertDatabaseHas('payment_refunds', ['payment_id' => $payment->id, 'status' => PaymentRefund::STATUS_SUCCEEDED]);
    }

    // R1 vs R2: el local cancela mientras el reembolso del cliente está en curso.
    public function test_el_local_no_puede_cancelar_y_reembolsar_un_turno_que_el_cliente_ya_esta_cancelando()
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-10 20:00'));
        $payment = $this->agregarPago($booking, externalId: '777002');
        $vieja = Booking::find($booking->id);

        $calls = $this->refundQueDisparaOtraCancelacion(function () use ($vieja) {
            try {
                app(BookingCancellationService::class)->cancel($vieja, BookingCancelledBy::LOCAL, 'Cerramos por corte de luz');
            } catch (BookingNotCancellableException) {
                // esperado
            }
        });

        app(BookingCancellationService::class)->cancel($booking, BookingCancelledBy::CLIENT);

        // Solo el reembolso del cliente (menos de 24 hs: 50%).
        $this->assertSame([['777002', 50.0]], $calls->getArrayCopy());
        $this->assertEquals(PaymentStatus::PARTIALLY_REFUNDED, $payment->fresh()->payment_status);
        $this->assertSame(BookingCancelledBy::CLIENT, $booking->fresh()->cancelled_by);
    }

    // Estado intermedio persistido (p. ej. el proceso se cortó durante la llamada a MP):
    // un pago con reembolso en curso no se vuelve a reembolsar.
    public function test_pago_con_reembolso_en_curso_no_se_reembolsa_otra_vez_desde_la_api()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-13 10:00'));
        $payment = $this->agregarPago($booking, externalId: '777003');
        $vieja = Booking::find($booking->id);

        // Primer request: canceló y marcó el reembolso en curso; todavía no volvió MP.
        $booking->forceFill(['cancelled_by' => BookingCancelledBy::CLIENT])->save();
        $booking->state->transitionTo(BookingCancelled::class);
        $payment->update(['payment_status' => PaymentStatus::REFUND_PENDING]);

        $this->expectException(BookingNotCancellableException::class);

        try {
            app(BookingCancellationService::class)->cancel($vieja, BookingCancelledBy::CLIENT);
        } finally {
            $this->assertCount(0, $calls);
        }
    }

    // CU009: si MP falla, el pago vuelve a "aprobado" (lo reembolsa el admin a mano)
    // y el intento queda registrado como fallido, no como pendiente.
    public function test_si_mp_falla_el_reembolso_en_curso_se_marca_como_fallido()
    {
        User::factory()->create()->assignRole(Role::ADMIN);
        $this->fakeRefunds(RefundOutcome::failure('MP caído'));
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-13 10:00'));
        $payment = $this->agregarPago($booking, externalId: '777004');

        Sanctum::actingAs($this->client);
        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk()->assertJsonPath('refund.status', 'failed');

        $this->assertEquals(PaymentStatus::APPROVED, $payment->fresh()->payment_status);
        $this->assertSame(0, PaymentRefund::where('status', PaymentRefund::STATUS_PENDING)->count());
        $this->assertDatabaseHas('payment_refunds', ['payment_id' => $payment->id, 'status' => PaymentRefund::STATUS_FAILED]);

        // Un segundo pedido del cliente ya no reembolsa (el turno está cancelado).
        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")->assertStatus(422);
        $this->assertSame(1, PaymentRefund::where('payment_id', $payment->id)->count());
    }
}
