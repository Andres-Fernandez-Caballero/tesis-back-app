<?php

namespace Tests\Feature\Api;

use App\Enums\PaymentStatus;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Notifications\UserNotification;
use App\Services\MercadoPagoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU003 (plan B del webhook): GET /bookings/{id}/payment-status, que la app
 * consulta al volver del checkout. Si la reserva sigue pending_payment se
 * buscan en MP los pagos de esa reserva (external_reference 'booking:{id}') y
 * uno aprobado se procesa con el mismo handler idempotente del webhook. Así el
 * turno se confirma aunque la notificación de MP no llegue (o llegue tarde).
 * Para no consultar a MP en cada poll hay un límite de una consulta cada 15 s.
 */
class EstadoDePagoConsultaMercadoPagoTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    /** @var array<int, object> */
    private array $mpPayments = [];

    /** @var array<int, array<int, string>> ids devueltos por la búsqueda, por reserva */
    private array $busqueda = [];

    private int $busquedas = 0;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mercadopago.access_token' => 'TEST-fake-access-token']);
        $this->crearEscenario();
        Notification::fake();

        $this->partialMock(MercadoPagoService::class, function (MockInterface $mock) {
            $mock->shouldReceive('getPaymentById')->andReturnUsing(fn (int $id) => $this->mpPayments[$id] ?? null);
            $mock->shouldReceive('searchApprovedBookingPaymentIds')->andReturnUsing(function (int $bookingId) {
                $this->busquedas++;

                return $this->busqueda[$bookingId] ?? [];
            });
            $mock->shouldNotReceive('refund');
        });

        $this->booking = $this->crearReserva(BookingPendingPayment::$name);
        $this->agregarPago($this->booking, PaymentStatus::PENDING, externalId: null, preferenceId: 'pref-reserva');

        Sanctum::actingAs($this->client);
    }

    private function pagoAprobadoEnMp(int $id, float $amount = 100): void
    {
        $this->mpPayments[$id] = (object) [
            'id' => $id,
            'status' => 'approved',
            'transaction_amount' => $amount,
            'currency_id' => 'ARS',
            'external_reference' => 'booking:'.$this->booking->id,
        ];
        $this->busqueda[$this->booking->id] = [(string) $id];
    }

    public function test_sin_webhook_el_polling_encuentra_el_pago_aprobado_en_mp_y_confirma_el_turno()
    {
        $this->pagoAprobadoEnMp(6001);

        $this->getJson("/api/v1/bookings/{$this->booking->id}/payment-status")
            ->assertOk()
            ->assertJson(['state' => BookingConfirmed::$name, 'payment_status' => 'approved']);

        $this->assertInstanceOf(BookingConfirmed::class, $this->booking->fresh()->state);
        $this->assertSame('6001', $this->booking->transaction->payments()->first()->external_id);
        Notification::assertSentToTimes($this->client, UserNotification::class, 1);
    }

    public function test_si_mp_todavia_no_tiene_pago_aprobado_sigue_pendiente()
    {
        $this->getJson("/api/v1/bookings/{$this->booking->id}/payment-status")
            ->assertOk()
            ->assertJson(['state' => BookingPendingPayment::$name, 'payment_status' => 'pending']);

        $this->assertSame(1, $this->busquedas);
    }

    // Límite: polls seguidos (cada 3 s en la app) consultan a MP como máximo cada 15 s.
    public function test_no_consulta_a_mp_en_cada_poll()
    {
        $url = "/api/v1/bookings/{$this->booking->id}/payment-status";

        $this->getJson($url)->assertOk();
        $this->getJson($url)->assertOk();
        $this->travel(5)->seconds();
        $this->getJson($url)->assertOk();
        $this->assertSame(1, $this->busquedas);

        $this->travel(16)->seconds();
        $this->getJson($url)->assertOk();
        $this->assertSame(2, $this->busquedas);
    }

    // Idempotente: si después llega el webhook del mismo pago, no se avisa de nuevo.
    public function test_el_webhook_posterior_del_mismo_pago_no_se_procesa_dos_veces()
    {
        $this->pagoAprobadoEnMp(6002);

        $this->getJson("/api/v1/bookings/{$this->booking->id}/payment-status")->assertJson(['payment_status' => 'approved']);

        $this->postJson('/api/v1/payments/webhook/mercado-pago?data.id=6002&type=payment', ['type' => 'payment', 'data' => ['id' => '6002']])
            ->assertJson(['status' => 'duplicate']);

        Notification::assertSentToTimes($this->client, UserNotification::class, 1);
    }

    // Un turno ya confirmado no consulta a MP.
    public function test_reserva_ya_confirmada_no_consulta_a_mp()
    {
        $this->booking->update(['state' => BookingConfirmed::$name]);

        $this->getJson("/api/v1/bookings/{$this->booking->id}/payment-status")->assertOk();

        $this->assertSame(0, $this->busquedas);
    }

    // Las validaciones del handler aplican igual: un pago con monto menor no confirma.
    public function test_pago_encontrado_con_monto_menor_no_confirma()
    {
        $this->pagoAprobadoEnMp(6003, amount: 10);

        $this->getJson("/api/v1/bookings/{$this->booking->id}/payment-status")
            ->assertOk()
            ->assertJson(['payment_status' => 'pending']);

        $this->assertInstanceOf(BookingPendingPayment::class, $this->booking->fresh()->state);
    }

    // Si MP falla, el polling no rompe.
    public function test_si_la_consulta_a_mp_falla_responde_igual()
    {
        $this->partialMock(MercadoPagoService::class, function (MockInterface $mock) {
            $mock->shouldReceive('searchApprovedBookingPaymentIds')->andThrow(new \RuntimeException('MP caído'));
        });

        $this->getJson("/api/v1/bookings/{$this->booking->id}/payment-status")
            ->assertOk()
            ->assertJson(['payment_status' => 'pending']);
    }

    /**
     * Fase 4 (revisión #4): el cron canceló el turno por falta de pago a los 8 minutos,
     * el cliente pagó a los 9 y el webhook no llegó. El polling igual tiene que encontrar
     * el pago, para reactivar el turno (o devolver la plata), en vez de ignorarlo.
     */
    public function test_el_polling_encuentra_un_pago_tardio_de_un_turno_cancelado_por_falta_de_pago()
    {
        $this->booking->forceFill(['cancelled_by' => \App\Enums\BookingCancelledBy::SYSTEM])->save();
        $this->booking->state->transitionTo(\App\Models\Therapists\States\Booking\BookingCancelled::class);
        $this->pagoAprobadoEnMp(6100);

        $this->getJson("/api/v1/bookings/{$this->booking->id}/payment-status")
            ->assertOk()
            ->assertJson(['state' => 'confirmed', 'payment_status' => 'approved']);
    }

    /** Fase 4 (revisión #7): si el pago se devolvió (turno cancelado), la app lo tiene que saber. */
    public function test_informa_reembolsado_si_el_turno_se_cancelo_y_se_devolvio_el_pago()
    {
        $this->booking->transaction->payments()->update(['payment_status' => PaymentStatus::REFUNDED, 'external_id' => '6200']);
        $this->booking->forceFill(['cancelled_by' => \App\Enums\BookingCancelledBy::LOCAL])->save();
        $this->booking->state->transitionTo(\App\Models\Therapists\States\Booking\BookingCancelled::class);

        $this->getJson("/api/v1/bookings/{$this->booking->id}/payment-status")
            ->assertOk()
            ->assertJson(['state' => 'cancelled', 'payment_status' => 'refunded']);
    }
}
