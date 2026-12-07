<?php

namespace Tests\Unit\Services;

use App\Enums\PaymentStatus;
use App\Models\Subscriptions\SubscriptionPayment;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Services\MercadoPagoService;
use App\Services\Payments\MercadoPagoReference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MercadoPago\Resources\PaymentRefund;
use MercadoPago\Resources\Preference;
use Mockery;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * R1–R3 (CU009): refund() sin monto pide el reembolso TOTAL a MP y con monto
 * uno PARCIAL. C4: las preferences nuevas llevan prefijo en external_reference.
 * Los clientes del SDK están simulados: nunca se llama a la API real.
 */
class MercadoPagoRefundYReferenciaTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mercadopago.access_token' => 'TEST-fake-access-token']);
    }

    private function serviceWithRefundClient(object $client): MercadoPagoService
    {
        return new class($client) extends MercadoPagoService
        {
            public function __construct(private object $fakeClient)
            {
                parent::__construct();
            }

            protected function refundClient(): object
            {
                return $this->fakeClient;
            }
        };
    }

    private function serviceWithPreferenceClient(object $client): MercadoPagoService
    {
        return new class($client) extends MercadoPagoService
        {
            public function __construct(private object $fakeClient)
            {
                parent::__construct();
            }

            protected function preferenceClient(): object
            {
                return $this->fakeClient;
            }
        };
    }

    private function refundResource(int $id): PaymentRefund
    {
        $refund = new PaymentRefund;
        $refund->id = $id;

        return $refund;
    }

    private function preferenceResource(string $id): Preference
    {
        $preference = new Preference;
        $preference->id = $id;
        $preference->init_point = 'https://mp/init';
        $preference->sandbox_init_point = 'https://mp/sandbox';
        $preference->notification_url = null;
        $preference->external_reference = null;

        return $preference;
    }

    public function test_refund_sin_monto_pide_el_reembolso_total()
    {
        $client = Mockery::mock();
        $client->shouldReceive('refundTotal')->once()->with(123456)->andReturn($this->refundResource(99));
        $client->shouldNotReceive('refund');

        $outcome = $this->serviceWithRefundClient($client)->refund('123456');

        $this->assertTrue($outcome->successful);
        $this->assertSame('99', $outcome->refundId);
    }

    public function test_refund_con_monto_pide_un_reembolso_parcial()
    {
        $client = Mockery::mock();
        $client->shouldReceive('refund')->once()->with(123456, 50.0)->andReturn($this->refundResource(100));
        $client->shouldNotReceive('refundTotal');

        $outcome = $this->serviceWithRefundClient($client)->refund('123456', 50.0);

        $this->assertTrue($outcome->successful);
    }

    public function test_refund_que_falla_en_mp_devuelve_el_error_sin_lanzar_excepcion()
    {
        $client = Mockery::mock();
        $client->shouldReceive('refundTotal')->andThrow(new \RuntimeException('boom'));

        $outcome = $this->serviceWithRefundClient($client)->refund('123456');

        $this->assertFalse($outcome->successful);
        $this->assertStringContainsString('boom', $outcome->error);
    }

    public function test_refund_con_id_que_no_es_de_mercado_pago_falla_sin_llamar_a_la_api()
    {
        $client = Mockery::mock();
        $client->shouldNotReceive('refundTotal');
        $client->shouldNotReceive('refund');

        $outcome = $this->serviceWithRefundClient($client)->refund('fake_abc');

        $this->assertFalse($outcome->successful);
    }

    public function test_c4_la_preference_de_una_reserva_lleva_el_prefijo_booking()
    {
        $this->crearEscenario();
        $booking = $this->crearReserva(BookingPendingPayment::$name);
        $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);

        $client = Mockery::mock();
        $client->shouldReceive('create')->once()
            ->withArgs(fn (array $payload) => $payload['external_reference'] === 'booking:'.$booking->id)
            ->andReturn($this->preferenceResource('pref-1'));

        $result = $this->serviceWithPreferenceClient($client)->createPreference($booking->fresh());

        $this->assertSame('pref-1', $result['preference_id']);
    }

    public function test_c4_la_preference_de_una_suscripcion_lleva_el_prefijo_subscription()
    {
        $this->crearEscenario();
        $subscription = $this->local->subscription;
        $payment = SubscriptionPayment::create([
            'subscription_id' => $subscription->id,
            'amount' => 1000,
            'currency' => 'ARS',
            'status' => PaymentStatus::PENDING,
            'period_start' => now()->startOfMonth(),
            'period_end' => now()->endOfMonth(),
        ]);

        $client = Mockery::mock();
        $client->shouldReceive('create')->once()
            ->withArgs(fn (array $payload) => $payload['external_reference'] === 'subscription:'.$subscription->id)
            ->andReturn($this->preferenceResource('pref-2'));

        $this->serviceWithPreferenceClient($client)->createSubscriptionPreference($payment);
    }

    public function test_parseo_de_external_reference()
    {
        $this->assertSame('booking', MercadoPagoReference::parse('booking:12')->kind);
        $this->assertSame(12, MercadoPagoReference::parse('booking:12')->id);
        $this->assertSame('subscription', MercadoPagoReference::parse('subscription:3')->kind);
        $this->assertTrue(MercadoPagoReference::parse('7')->isLegacy());
        $this->assertNull(MercadoPagoReference::parse('booking:abc'));
        $this->assertNull(MercadoPagoReference::parse(''));
        $this->assertNull(MercadoPagoReference::parse(null));
        $this->assertFalse(MercadoPagoReference::parse('subscription:3')->mayBeBooking());
        $this->assertFalse(MercadoPagoReference::parse('booking:3')->mayBeSubscription());
    }
}
