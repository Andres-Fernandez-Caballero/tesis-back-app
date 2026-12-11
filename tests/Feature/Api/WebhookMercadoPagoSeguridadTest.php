<?php

namespace Tests\Feature\Api;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Subscriptions\Subscription;
use App\Models\Subscriptions\SubscriptionPayment;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Notifications\UserNotification;
use App\Services\MercadoPagoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * Auditoría de seguridad, hallazgos C4 y M1 sobre los webhooks de Mercado Pago
 * (CU003 pago de reserva, CU009 pagos, suscripción de locales). Nunca se llama
 * a la API real: getPaymentById / getMerchantOrderById están simulados.
 */
class WebhookMercadoPagoSeguridadTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    private const SECRET = 'secreto-de-prueba';

    /** @var array<int, object> */
    private array $mpPayments = [];

    /** @var array<int, object> */
    private array $mpOrders = [];

    private Subscription $subscription;

    private SubscriptionPayment $subscriptionPayment;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mercadopago.access_token' => 'TEST-fake-access-token', 'mercadopago.webhook_secret' => null]);
        $this->crearEscenario();
        Notification::fake();

        $this->partialMock(MercadoPagoService::class, function (MockInterface $mock) {
            $mock->shouldReceive('getPaymentById')->andReturnUsing(fn (int $id) => $this->mpPayments[$id] ?? null);
            $mock->shouldReceive('getMerchantOrderById')->andReturnUsing(fn (int $id) => $this->mpOrders[$id] ?? null);
            $mock->shouldNotReceive('refund');
        });

        $this->subscription = $this->local->subscription;
        $this->subscription->update(['status' => SubscriptionStatus::PENDING_PAYMENT]);
        $this->subscriptionPayment = $this->subscription->payments()->create([
            'amount' => 1000,
            'currency' => 'ARS',
            'status' => PaymentStatus::PENDING,
            'period_start' => now()->startOfMonth(),
            'period_end' => now()->endOfMonth(),
            'preference_id' => 'pref-suscripcion',
        ]);

        $this->booking = $this->crearReserva(BookingPendingPayment::$name);
        $this->agregarPago($this->booking, PaymentStatus::PENDING, externalId: null, preferenceId: 'pref-reserva');
    }

    private function fakeMpPayment(int $id, string $reference, float $amount, ?int $orderId = null, string $status = 'approved'): void
    {
        $this->mpPayments[$id] = (object) [
            'id' => $id,
            'status' => $status,
            'transaction_amount' => $amount,
            'currency_id' => 'ARS',
            'external_reference' => $reference,
            'order' => $orderId ? (object) ['id' => $orderId, 'type' => 'mercadopago'] : null,
        ];
    }

    private function fakeOrder(int $id, string $preferenceId, array $paymentIds): void
    {
        $this->mpOrders[$id] = (object) [
            'id' => $id,
            'status' => 'closed',
            'preference_id' => $preferenceId,
            'payments' => array_map(fn ($pid) => (object) ['id' => $pid, 'status' => 'approved'], $paymentIds),
        ];
    }

    private function subscriptionWebhook(int $paymentId, array $headers = [])
    {
        return $this->postJson("/api/v1/subscriptions/webhook/mercado-pago?data.id={$paymentId}&type=payment", [
            'type' => 'payment',
            'data' => ['id' => (string) $paymentId],
        ], $headers);
    }

    private function bookingWebhook(int $paymentId, array $headers = [])
    {
        return $this->postJson("/api/v1/payments/webhook/mercado-pago?data.id={$paymentId}&type=payment", [
            'type' => 'payment',
            'data' => ['id' => (string) $paymentId],
        ], $headers);
    }

    private function signedHeaders(int $dataId, string $requestId = 'req-abc', ?string $ts = null, ?string $secret = self::SECRET): array
    {
        $ts ??= (string) now()->timestamp;
        $manifest = "id:{$dataId};request-id:{$requestId};ts:{$ts};";

        return [
            'x-request-id' => $requestId,
            'x-signature' => "ts={$ts},v1=".hash_hmac('sha256', $manifest, $secret),
        ];
    }

    // ── C4: pagos de reserva usados para activar suscripciones ───────────────

    public function test_c4_un_pago_de_reserva_no_activa_una_suscripcion()
    {
        $this->fakeMpPayment(5001, 'booking:'.$this->subscription->id, 1000);

        $this->subscriptionWebhook(5001)->assertOk();

        $this->assertEquals(SubscriptionStatus::PENDING_PAYMENT, $this->subscription->fresh()->status);
        $this->assertEquals(PaymentStatus::PENDING, $this->subscriptionPayment->fresh()->status);
    }

    public function test_c4_referencia_vieja_numerica_de_una_reserva_no_activa_la_suscripcion()
    {
        // La reserva tiene la misma numeración que la suscripción, pero la orden de MP
        // pertenece a la preference de la reserva.
        $this->fakeOrder(80, 'pref-reserva', [5002]);
        $this->fakeMpPayment(5002, (string) $this->subscription->id, 1000, orderId: 80);

        $this->subscriptionWebhook(5002)->assertOk();

        $this->assertEquals(SubscriptionStatus::PENDING_PAYMENT, $this->subscription->fresh()->status);
    }

    public function test_c4_referencia_vieja_numerica_se_acepta_si_coincide_la_preference_de_la_suscripcion()
    {
        $this->fakeOrder(81, 'pref-suscripcion', [5003]);
        $this->fakeMpPayment(5003, (string) $this->subscription->id, 1000, orderId: 81);

        $this->subscriptionWebhook(5003)->assertOk()->assertJson(['status' => 'processed']);

        $this->assertEquals(SubscriptionStatus::ACTIVE, $this->subscription->fresh()->status);
        $this->assertEquals(PaymentStatus::APPROVED, $this->subscriptionPayment->fresh()->status);
        $this->assertSame('5003', $this->subscriptionPayment->fresh()->external_id);
    }

    public function test_c4_pago_de_suscripcion_con_prefijo_activa_la_suscripcion()
    {
        $this->fakeMpPayment(5004, 'subscription:'.$this->subscription->id, 1000);

        $this->subscriptionWebhook(5004)->assertOk()->assertJson(['status' => 'processed']);

        $this->assertEquals(SubscriptionStatus::ACTIVE, $this->subscription->fresh()->status);
    }

    public function test_c4_pago_de_suscripcion_con_monto_menor_no_activa_la_suscripcion()
    {
        $this->fakeMpPayment(5005, 'subscription:'.$this->subscription->id, 1);

        $this->subscriptionWebhook(5005)->assertOk()->assertJson(['status' => 'amount_mismatch']);

        $this->assertEquals(SubscriptionStatus::PENDING_PAYMENT, $this->subscription->fresh()->status);
    }

    public function test_c4_un_pago_de_suscripcion_no_confirma_una_reserva()
    {
        $this->fakeMpPayment(5006, 'subscription:'.$this->booking->id, 1000);

        $this->bookingWebhook(5006)->assertOk();

        $this->assertInstanceOf(BookingPendingPayment::class, $this->booking->fresh()->state);
    }

    public function test_un_pago_de_suscripcion_que_llega_al_webhook_de_pagos_activa_la_suscripcion()
    {
        // La URL configurada en el panel de MP es la de pagos: los avisos de
        // pagos de suscripción también llegan ahí y se derivan a su handler.
        $this->fakeMpPayment(5010, 'subscription:'.$this->subscription->id, 1000);

        $this->bookingWebhook(5010)->assertOk()->assertJson(['status' => 'processed']);

        $this->assertEquals(SubscriptionStatus::ACTIVE, $this->subscription->fresh()->status);
        $this->assertInstanceOf(BookingPendingPayment::class, $this->booking->fresh()->state);
    }

    public function test_c4_orden_de_una_suscripcion_no_confirma_una_reserva()
    {
        $this->fakeOrder(82, 'pref-suscripcion', [5007]);
        $this->fakeMpPayment(5007, (string) $this->booking->id, 1000, orderId: 82);

        $this->postJson('/api/v1/payments/webhook/mercado-pago?topic=merchant_order&id=82')->assertOk();

        $this->assertInstanceOf(BookingPendingPayment::class, $this->booking->fresh()->state);
    }

    public function test_pago_de_reserva_con_prefijo_confirma_la_reserva()
    {
        $this->fakeMpPayment(5008, 'booking:'.$this->booking->id, 100);

        $this->bookingWebhook(5008)->assertOk()->assertJson(['status' => 'processed']);

        $this->assertInstanceOf(BookingConfirmed::class, $this->booking->fresh()->state);
        $this->assertSame('5008', $this->booking->transaction->payments()->first()->external_id);
    }

    public function test_pago_de_reserva_con_monto_menor_no_confirma_la_reserva()
    {
        $this->fakeMpPayment(5009, 'booking:'.$this->booking->id, 99.5);

        $this->bookingWebhook(5009)->assertOk()->assertJson(['status' => 'amount_mismatch']);

        $this->assertInstanceOf(BookingPendingPayment::class, $this->booking->fresh()->state);
    }

    public function test_merchant_order_cerrada_de_la_reserva_confirma_con_referencia_vieja()
    {
        $this->fakeOrder(83, 'pref-reserva', [5010]);
        $this->fakeMpPayment(5010, (string) $this->booking->id, 100, orderId: 83);

        $this->postJson('/api/v1/payments/webhook/mercado-pago?topic=merchant_order&id=83')
            ->assertOk()
            ->assertJson(['status' => 'processed']);

        $this->assertInstanceOf(BookingConfirmed::class, $this->booking->fresh()->state);
    }

    public function test_pago_no_aprobado_no_confirma_la_reserva()
    {
        $this->fakeMpPayment(5011, 'booking:'.$this->booking->id, 100, status: 'pending');

        $this->bookingWebhook(5011)->assertOk()->assertJson(['status' => 'not_approved']);

        $this->assertInstanceOf(BookingPendingPayment::class, $this->booking->fresh()->state);
    }

    // ── M1: idempotencia ──────────────────────────────────────────────────────

    public function test_m1_webhook_repetido_por_payment_y_merchant_order_avisa_al_cliente_una_sola_vez()
    {
        $this->fakeOrder(84, 'pref-reserva', [5012]);
        $this->fakeMpPayment(5012, 'booking:'.$this->booking->id, 100, orderId: 84);

        $this->bookingWebhook(5012)->assertJson(['status' => 'processed']);
        $this->bookingWebhook(5012)->assertJson(['status' => 'duplicate']);
        $this->postJson('/api/v1/payments/webhook/mercado-pago?topic=merchant_order&id=84')->assertJson(['status' => 'duplicate']);

        Notification::assertSentToTimes($this->client, UserNotification::class, 1);
    }

    public function test_m1_webhook_de_suscripcion_repetido_avisa_una_sola_vez()
    {
        $this->fakeMpPayment(5013, 'subscription:'.$this->subscription->id, 1000);

        $this->subscriptionWebhook(5013)->assertJson(['status' => 'processed']);
        $this->subscriptionWebhook(5013)->assertJson(['status' => 'duplicate']);

        Notification::assertSentToTimes($this->owner, UserNotification::class, 1);
    }

    // ── M1: firma x-signature ─────────────────────────────────────────────────

    public function test_m1_con_secret_configurado_se_rechaza_una_notificacion_sin_firma()
    {
        config(['mercadopago.webhook_secret' => self::SECRET]);
        $this->fakeMpPayment(5014, 'booking:'.$this->booking->id, 100);

        $this->bookingWebhook(5014)->assertStatus(401);
        $this->subscriptionWebhook(5014)->assertStatus(401);

        $this->assertInstanceOf(BookingPendingPayment::class, $this->booking->fresh()->state);
    }

    public function test_m1_con_secret_configurado_se_rechaza_una_firma_invalida()
    {
        config(['mercadopago.webhook_secret' => self::SECRET]);
        $this->fakeMpPayment(5015, 'booking:'.$this->booking->id, 100);

        $this->bookingWebhook(5015, $this->signedHeaders(5015, secret: 'otro-secreto'))->assertStatus(401);
        // Firma válida pero de otro pago: tampoco sirve.
        $this->bookingWebhook(5015, $this->signedHeaders(1))->assertStatus(401);

        $this->assertInstanceOf(BookingPendingPayment::class, $this->booking->fresh()->state);
    }

    public function test_m1_con_firma_valida_se_procesa_la_notificacion()
    {
        config(['mercadopago.webhook_secret' => self::SECRET]);
        $this->fakeMpPayment(5016, 'booking:'.$this->booking->id, 100);

        $this->bookingWebhook(5016, $this->signedHeaders(5016))->assertOk()->assertJson(['status' => 'processed']);

        $this->assertInstanceOf(BookingConfirmed::class, $this->booking->fresh()->state);
    }

    public function test_m1_con_firma_valida_se_procesa_el_webhook_de_suscripcion()
    {
        config(['mercadopago.webhook_secret' => self::SECRET]);
        $this->fakeMpPayment(5017, 'subscription:'.$this->subscription->id, 1000);

        $this->subscriptionWebhook(5017, $this->signedHeaders(5017))->assertOk()->assertJson(['status' => 'processed']);

        $this->assertEquals(SubscriptionStatus::ACTIVE, $this->subscription->fresh()->status);
    }

    public function test_m1_sin_secret_configurado_se_procesa_igual_para_no_romper_el_desarrollo()
    {
        $this->fakeMpPayment(5018, 'booking:'.$this->booking->id, 100);

        $this->bookingWebhook(5018)->assertOk()->assertJson(['status' => 'processed']);
    }

    // ── M1 / IPN: las notificaciones ?topic=...&id=... no traen x-signature ────

    // CU003: con secret configurado, la IPN de merchant_order sin firma se acepta
    // (el handler re-consulta la orden y el pago en la API de MP).
    public function test_con_secret_configurado_la_ipn_de_merchant_order_sin_firma_se_procesa()
    {
        config(['mercadopago.webhook_secret' => self::SECRET]);
        $this->fakeOrder(85, 'pref-reserva', [5019]);
        $this->fakeMpPayment(5019, 'booking:'.$this->booking->id, 100, orderId: 85);

        $this->postJson('/api/v1/payments/webhook/mercado-pago?topic=merchant_order&id=85')
            ->assertOk()
            ->assertJson(['status' => 'processed']);

        $this->assertInstanceOf(BookingConfirmed::class, $this->booking->fresh()->state);
    }

    public function test_con_secret_configurado_la_ipn_de_payment_sin_firma_se_procesa()
    {
        config(['mercadopago.webhook_secret' => self::SECRET]);
        $this->fakeMpPayment(5020, 'booking:'.$this->booking->id, 100);

        $this->postJson('/api/v1/payments/webhook/mercado-pago?topic=payment&id=5020')
            ->assertOk()
            ->assertJson(['status' => 'processed']);
    }

    // La IPN sin firma igual pasa por las validaciones del handler (monto, referencia).
    public function test_ipn_sin_firma_con_monto_menor_no_confirma_la_reserva()
    {
        config(['mercadopago.webhook_secret' => self::SECRET]);
        $this->fakeMpPayment(5021, 'booking:'.$this->booking->id, 1);

        $this->postJson('/api/v1/payments/webhook/mercado-pago?topic=payment&id=5021')
            ->assertOk()
            ->assertJson(['status' => 'amount_mismatch']);

        $this->assertInstanceOf(BookingPendingPayment::class, $this->booking->fresh()->state);
    }

    // Un webhook (type=payment) no se puede disfrazar de IPN agregando topic para saltear la firma.
    public function test_webhook_con_data_id_y_topic_sin_firma_se_rechaza()
    {
        config(['mercadopago.webhook_secret' => self::SECRET]);
        $this->fakeMpPayment(5022, 'booking:'.$this->booking->id, 100);

        $this->postJson('/api/v1/payments/webhook/mercado-pago?data.id=5022&type=payment&topic=payment', [
            'type' => 'payment',
            'data' => ['id' => '5022'],
        ])->assertStatus(401);
    }

    // ── M1 / bajo: el id firmado es el que se procesa, y ts no puede ser viejo ──

    // La firma es del data.id del query; un body con otro id no puede usar esa firma.
    public function test_el_id_procesado_es_el_firmado_del_query_aunque_el_body_traiga_otro()
    {
        config(['mercadopago.webhook_secret' => self::SECRET]);
        $this->fakeMpPayment(5023, 'booking:'.$this->booking->id, 100);
        $this->fakeMpPayment(5024, 'booking:'.$this->booking->id, 100);

        $this->postJson('/api/v1/payments/webhook/mercado-pago?data.id=5023&type=payment', [
            'type' => 'payment',
            'data' => ['id' => '5024'],
        ], $this->signedHeaders(5023))->assertOk()->assertJson(['status' => 'processed']);

        $this->assertSame('5023', $this->booking->transaction->payments()->first()->external_id);
        $this->assertDatabaseMissing('mercado_pago_processed_payments', ['mp_payment_id' => '5024']);
    }

    public function test_firma_con_ts_de_mas_de_10_minutos_se_rechaza()
    {
        config(['mercadopago.webhook_secret' => self::SECRET]);
        $this->fakeMpPayment(5025, 'booking:'.$this->booking->id, 100);

        $viejo = (string) now()->subMinutes(11)->timestamp;

        $this->bookingWebhook(5025, $this->signedHeaders(5025, ts: $viejo))->assertStatus(401);
        $this->assertInstanceOf(BookingPendingPayment::class, $this->booking->fresh()->state);
    }

    public function test_firma_con_ts_reciente_en_milisegundos_se_acepta()
    {
        config(['mercadopago.webhook_secret' => self::SECRET]);
        $this->fakeMpPayment(5026, 'booking:'.$this->booking->id, 100);

        $ms = (string) (now()->subMinutes(2)->timestamp * 1000);

        $this->bookingWebhook(5026, $this->signedHeaders(5026, ts: $ms))->assertOk()->assertJson(['status' => 'processed']);
    }

    public function test_la_antiguedad_maxima_del_ts_es_configurable()
    {
        config(['mercadopago.webhook_secret' => self::SECRET, 'mercadopago.webhook_max_age_seconds' => 3600]);
        $this->fakeMpPayment(5027, 'booking:'.$this->booking->id, 100);

        $ts = (string) now()->subMinutes(30)->timestamp;

        $this->bookingWebhook(5027, $this->signedHeaders(5027, ts: $ts))->assertOk()->assertJson(['status' => 'processed']);
    }
}
