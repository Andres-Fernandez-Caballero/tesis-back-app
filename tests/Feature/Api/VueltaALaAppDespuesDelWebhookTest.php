<?php

namespace Tests\Feature\Api;

use App\Enums\PaymentStatus;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Services\MercadoPagoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU003: el webhook de MP suele llegar ANTES de que el navegador vuelva por
 * /payments/mp-return. Al aprobar el pago se guardan los datos de MP, pero no
 * se tiene que perder la URL de retorno de la app (bodyfix://...): si se
 * pierde, el cliente queda en una página web 404 en vez de volver a la app.
 */
class VueltaALaAppDespuesDelWebhookTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    public function test_si_el_webhook_llega_primero_el_cliente_igual_vuelve_a_la_app()
    {
        config(['mercadopago.access_token' => 'TEST-fake-access-token', 'mercadopago.webhook_secret' => null]);
        $this->crearEscenario();
        Notification::fake();

        $booking = $this->crearReserva(BookingPendingPayment::$name);
        $payment = $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null, preferenceId: 'pref-app');
        $payment->update(['payment_data' => ['init_point' => 'https://mp/checkout', 'platform' => 'native', 'return_url' => 'bodyfix://payment-callback']]);

        $this->partialMock(MercadoPagoService::class, function (MockInterface $mock) use ($booking) {
            $mock->shouldReceive('getPaymentById')->andReturn((object) [
                'id' => 7201, 'status' => 'approved', 'transaction_amount' => (float) $booking->price,
                'currency_id' => 'ARS', 'external_reference' => 'booking:'.$booking->id,
                'date_created' => now()->toIso8601String(),
            ]);
        });

        $this->postJson('/api/v1/payments/webhook/mercado-pago?data.id=7201&type=payment', ['type' => 'payment', 'data' => ['id' => '7201']])
            ->assertJson(['status' => 'processed']);

        $this->get("/api/v1/payments/mp-return?status=approved&booking_id={$booking->id}")
            ->assertRedirect("bodyfix://payment-callback?status=success&booking_id={$booking->id}");

        $this->assertSame('7201', (string) $payment->fresh()->payment_data['id']);
    }
}
