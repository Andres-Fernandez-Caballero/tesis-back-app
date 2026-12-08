<?php

namespace Tests\Feature\Api;

use App\Enums\PaymentStatus;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Services\MercadoPagoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use MercadoPago\Resources\Preference;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU008/CU009 — pago de la reserva con Mercado Pago desde la app.
 *
 * - Con credenciales de usuario de prueba (APP_USR-…) MP espera el checkout
 *   normal (init_point); el sandbox_init_point solo sirve con credenciales TEST-
 *   y con las de usuario de prueba termina en "Ups, algo salió mal".
 * - Al aprobarse el pago MP vuelve solo (auto_return) a una back_url https del
 *   backend, que redirige a la app con la URL de retorno que mandó la app
 *   (exp://… en Expo Go, bodyfix://… en un build).
 * - Flujo alternativo: el cliente reintenta el mismo turno que dejó sin pagar →
 *   se retoma esa reserva en vez de responder "ya no está disponible".
 */
class RetornoDelCheckoutALaAppTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mercadopago.public_url' => 'https://bodyfix-test.ngrok-free.dev',
            'mercadopago.sandbox' => true,
        ]);
    }

    private function preference(): Preference
    {
        $p = new Preference;
        $p->id = 'pref-retorno';
        $p->init_point = 'https://www.mercadopago.com.ar/checkout/v1/redirect?pref_id=pref-retorno';
        $p->sandbox_init_point = 'https://sandbox.mercadopago.com.ar/checkout/v1/redirect?pref_id=pref-retorno';
        $p->notification_url = null;
        $p->external_reference = null;

        return $p;
    }

    /** Servicio con el cliente de preferences simulado; guarda el payload enviado. */
    private function serviceCapturando(\ArrayObject $payloads): MercadoPagoService
    {
        $client = Mockery::mock();
        $client->shouldReceive('create')->andReturnUsing(function (array $payload) use ($payloads) {
            $payloads[] = $payload;

            return $this->preference();
        });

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

    private function reservaPendienteDePago(): Booking
    {
        $this->crearEscenario();
        $booking = $this->crearReserva(BookingPendingPayment::$name);
        $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);

        return $booking->fresh();
    }

    public function test_con_credenciales_de_usuario_de_prueba_usa_el_checkout_normal(): void
    {
        config(['mercadopago.access_token' => 'APP_USR-123-test-user']);
        $booking = $this->reservaPendienteDePago();

        $result = $this->serviceCapturando(new \ArrayObject)->createPreference($booking, 'native');

        $this->assertStringStartsWith('https://www.mercadopago.com.ar/', $result['init_point']);
    }

    public function test_con_credenciales_test_en_sandbox_usa_el_checkout_de_sandbox(): void
    {
        config(['mercadopago.access_token' => 'TEST-123']);
        $booking = $this->reservaPendienteDePago();

        $result = $this->serviceCapturando(new \ArrayObject)->createPreference($booking, 'native');

        $this->assertStringStartsWith('https://sandbox.mercadopago.com.ar/', $result['init_point']);
    }

    public function test_las_back_urls_de_la_app_pasan_por_el_backend_publico_con_auto_return(): void
    {
        config(['mercadopago.access_token' => 'APP_USR-123']);
        $booking = $this->reservaPendienteDePago();
        $payloads = new \ArrayObject;

        $this->serviceCapturando($payloads)->createPreference($booking, 'native');

        $payload = $payloads[0];
        $this->assertSame('approved', $payload['auto_return']);
        foreach (['success', 'failure', 'pending'] as $status) {
            // MP solo hace auto_return a URLs https: nada de bodyfix:// directo.
            $this->assertStringStartsWith('https://bodyfix-test.ngrok-free.dev/api/v1/payments/mp-return', $payload['back_urls'][$status]);
            $this->assertStringContainsString("status={$status}", $payload['back_urls'][$status]);
            $this->assertStringContainsString("booking_id={$booking->id}", $payload['back_urls'][$status]);
        }
    }

    /** Fase 4 (revisión #4), CU009: el checkout vence cuando el cron cancela el turno impago. */
    public function test_el_checkout_vence_junto_con_el_turno_impago(): void
    {
        config(['mercadopago.access_token' => 'APP_USR-123']);
        $booking = $this->reservaPendienteDePago();
        $payloads = new \ArrayObject;

        $this->serviceCapturando($payloads)->createPreference($booking, 'native');

        $this->assertTrue($payloads[0]['expires']);
        $this->assertSame(
            $booking->created_at->copy()->addMinutes(\App\Console\Commands\CancelUnpaidBookings::UNPAID_MINUTES)->format('Y-m-d\\TH:i:s.vP'),
            $payloads[0]['expiration_date_to'],
        );
    }

    public function test_el_pago_guarda_la_url_de_retorno_de_la_app(): void
    {
        $booking = $this->reservaPendienteDePago();
        $this->partialMock(MercadoPagoService::class, function (MockInterface $mock) {
            $mock->shouldReceive('createPreference')->once()->andReturn([
                'init_point' => 'https://www.mercadopago.com.ar/checkout/v1/redirect?pref_id=x',
                'preference_id' => 'pref-x',
            ]);
        });
        $booking->transaction->payments()->delete();

        Sanctum::actingAs($this->client);
        $this->postJson('/api/v1/payments/create-payment-intent', [
            'booking_id' => $booking->id,
            'payment_method' => 'mercado_pago',
            'platform' => 'native',
            'return_url' => 'exp://192.168.68.122:8082/--/payment-callback',
        ])->assertSuccessful();

        $payment = $booking->transaction->payments()->latest('id')->first();
        $this->assertSame('exp://192.168.68.122:8082/--/payment-callback', $payment->payment_data['return_url']);
    }

    public function test_reusar_la_preference_actualiza_la_url_de_retorno(): void
    {
        $booking = $this->reservaPendienteDePago();
        $payment = $booking->transaction->payments()->latest('id')->first();
        $payment->update(['payment_data' => [
            'init_point' => 'https://www.mercadopago.com.ar/checkout/v1/redirect?pref_id=pref-123',
            'platform' => 'native',
            'return_url' => 'exp://10.0.0.1:8082/--/payment-callback',
        ]]);
        $this->partialMock(MercadoPagoService::class, fn (MockInterface $m) => $m->shouldNotReceive('createPreference'));

        Sanctum::actingAs($this->client);
        $this->postJson('/api/v1/payments/create-payment-intent', [
            'booking_id' => $booking->id,
            'payment_method' => 'mercado_pago',
            'platform' => 'native',
            'return_url' => 'exp://192.168.68.122:8082/--/payment-callback',
        ])->assertSuccessful();

        $this->assertSame('exp://192.168.68.122:8082/--/payment-callback', $payment->fresh()->payment_data['return_url']);
    }

    public function test_rechaza_una_url_de_retorno_que_no_es_de_la_app(): void
    {
        $booking = $this->reservaPendienteDePago();

        Sanctum::actingAs($this->client);
        foreach (['https://sitio-malicioso.com/x', 'javascript:alert(1)', 'intent://x'] as $url) {
            $this->postJson('/api/v1/payments/create-payment-intent', [
                'booking_id' => $booking->id,
                'payment_method' => 'mercado_pago',
                'platform' => 'native',
                'return_url' => $url,
            ])->assertUnprocessable()->assertJsonValidationErrors('return_url');
        }
    }

    public function test_mp_return_redirige_a_la_app_con_el_resultado(): void
    {
        $booking = $this->reservaPendienteDePago();
        $booking->transaction->payments()->latest('id')->first()->update(['payment_data' => [
            'platform' => 'native',
            'return_url' => 'exp://192.168.68.122:8082/--/payment-callback',
        ]]);

        $this->get("/api/v1/payments/mp-return?status=success&booking_id={$booking->id}")
            ->assertRedirect("exp://192.168.68.122:8082/--/payment-callback?status=success&booking_id={$booking->id}");
    }

    public function test_mp_return_sin_url_de_retorno_va_al_frontend_web(): void
    {
        config(['app.frontend_url' => 'http://localhost:8081']);
        $booking = $this->reservaPendienteDePago();

        $this->get("/api/v1/payments/mp-return?status=failure&booking_id={$booking->id}")
            ->assertRedirect("http://localhost:8081/payment-callback?status=failure&booking_id={$booking->id}");
    }

    public function test_mp_return_no_redirige_a_una_url_guardada_que_no_es_de_la_app(): void
    {
        config(['app.frontend_url' => 'http://localhost:8081']);
        $booking = $this->reservaPendienteDePago();
        $booking->transaction->payments()->latest('id')->first()->update(['payment_data' => [
            'return_url' => 'https://sitio-malicioso.com/x',
        ]]);

        $this->get("/api/v1/payments/mp-return?status=success&booking_id={$booking->id}")
            ->assertRedirect("http://localhost:8081/payment-callback?status=success&booking_id={$booking->id}");
    }

    public function test_reintentar_el_mismo_turno_sin_pagar_retoma_la_reserva_pendiente(): void
    {
        $this->crearEscenario();
        $this->therapist->especialidades()->attach($this->especialidad->id);
        \App\Models\Therapists\Availability::create(['therapist_id' => $this->therapist->id, 'day_of_week' => [1, 2, 3, 4, 5, 6, 7], 'start_time' => '00:00', 'end_time' => '23:59']);
        $pendiente = $this->crearReserva(BookingPendingPayment::$name);
        $pendiente->transaction()->create([
            'client_id' => $this->client->id, 'amount' => 100, 'currency' => 'ARS',
            'status' => \App\Enums\TransactionStatus::PENDING, 'description' => 'x',
        ]);

        Sanctum::actingAs($this->client);
        $this->postJson("/api/v1/locals/{$this->local->id}/bookings", [
            'masajista_id' => $this->therapist->id,
            'especialidad_id' => $this->especialidad->id,
            'date' => $pendiente->date instanceof \DateTimeInterface ? $pendiente->date->format('Y-m-d') : substr((string) $pendiente->date, 0, 10),
            'start_time' => substr((string) $pendiente->start_time, 0, 5),
        ])->assertOk()->assertJsonPath('data.id', $pendiente->id);

        $this->assertSame(1, Booking::count());
    }

    public function test_otro_cliente_no_puede_tomar_un_turno_pendiente_de_pago_ajeno(): void
    {
        $this->crearEscenario();
        $this->therapist->especialidades()->attach($this->especialidad->id);
        \App\Models\Therapists\Availability::create(['therapist_id' => $this->therapist->id, 'day_of_week' => [1, 2, 3, 4, 5, 6, 7], 'start_time' => '00:00', 'end_time' => '23:59']);
        $pendiente = $this->crearReserva(BookingPendingPayment::$name);

        $otro = \App\Models\User::factory()->create(['must_change_password' => false]);
        $otro->assignRole(\App\Enums\Role::CLIENT);
        Sanctum::actingAs($otro);

        $this->postJson("/api/v1/locals/{$this->local->id}/bookings", [
            'masajista_id' => $this->therapist->id,
            'especialidad_id' => $this->especialidad->id,
            'date' => substr((string) $pendiente->date, 0, 10),
            'start_time' => substr((string) $pendiente->start_time, 0, 5),
        ])->assertUnprocessable();
    }
}
