<?php

namespace Tests\Feature\Api;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Subscriptions\Subscription;
use App\Models\Subscriptions\SubscriptionPayment;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Services\MercadoPagoService;
use App\Services\Payments\RefundOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * Pagos de Mercado Pago que no corresponden a un checkout pendiente:
 *  - CU003/CU013: un pago creado ANTES del checkout local (por ejemplo, de otra
 *    base de datos con los mismos ids, como un entorno de desarrollo) no
 *    confirma un turno ni activa una suscripción.
 *  - Suscripción pagada dos veces (el local volvió a pagar porque el primero
 *    tardó en verse): el pago extra se devuelve al 100%, una sola vez.
 */
class PagosDuplicadosOAnterioresAlCheckoutTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    /** @var array<int, object> */
    private array $mpPayments = [];

    /** @var array<int, string> */
    private array $reembolsados = [];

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
            $mock->shouldReceive('refund')->andReturnUsing(function (string $id) {
                $this->reembolsados[] = $id;

                return RefundOutcome::success('ref-'.$id);
            });
        });

        $this->subscription = $this->local->subscription;
        $this->subscription->update(['status' => SubscriptionStatus::PENDING_PAYMENT]);
        $this->subscriptionPayment = $this->subscription->payments()->create([
            'amount' => 1000, 'currency' => 'ARS', 'status' => PaymentStatus::PENDING,
            'period_start' => now()->startOfMonth(), 'period_end' => now()->endOfMonth(),
            'preference_id' => 'pref-suscripcion',
        ]);

        $this->booking = $this->crearReserva(BookingPendingPayment::$name);
        $this->agregarPago($this->booking, PaymentStatus::PENDING, externalId: null, preferenceId: 'pref-reserva');
    }

    private function pagoEnMp(int $id, string $reference, float $amount, string $creado): void
    {
        $this->mpPayments[$id] = (object) [
            'id' => $id, 'status' => 'approved', 'transaction_amount' => $amount, 'currency_id' => 'ARS',
            'external_reference' => $reference, 'date_created' => $creado,
        ];
    }

    private function webhook(string $ruta, int $id)
    {
        return $this->postJson("/api/v1/{$ruta}/webhook/mercado-pago?data.id={$id}&type=payment", [
            'type' => 'payment', 'data' => ['id' => (string) $id],
        ]);
    }

    public function test_un_pago_de_dias_antes_del_checkout_no_confirma_el_turno()
    {
        $this->pagoEnMp(7101, 'booking:'.$this->booking->id, 100_000, now()->subDays(5)->toIso8601String());

        $this->webhook('payments', 7101)->assertOk()->assertJson(['status' => 'payment_before_checkout']);

        $this->assertInstanceOf(BookingPendingPayment::class, $this->booking->fresh()->state);
    }

    public function test_un_pago_de_dias_antes_del_checkout_no_activa_la_suscripcion()
    {
        $this->pagoEnMp(7102, 'subscription:'.$this->subscription->id, 1000, now()->subDays(5)->toIso8601String());

        $this->webhook('subscriptions', 7102)->assertOk()->assertJson(['status' => 'payment_before_checkout']);

        $this->assertEquals(SubscriptionStatus::PENDING_PAYMENT, $this->subscription->fresh()->status);
    }

    public function test_un_pago_recien_hecho_si_activa_la_suscripcion()
    {
        $this->pagoEnMp(7103, 'subscription:'.$this->subscription->id, 1000, now()->toIso8601String());

        $this->webhook('subscriptions', 7103)->assertJson(['status' => 'processed']);

        $this->assertEquals(SubscriptionStatus::ACTIVE, $this->subscription->fresh()->status);
    }

    public function test_si_la_suscripcion_se_paga_dos_veces_el_segundo_pago_se_devuelve_una_sola_vez()
    {
        $this->pagoEnMp(7104, 'subscription:'.$this->subscription->id, 1000, now()->toIso8601String());
        $this->pagoEnMp(7105, 'subscription:'.$this->subscription->id, 1000, now()->addMinutes(15)->toIso8601String());

        $this->webhook('subscriptions', 7104)->assertJson(['status' => 'processed']);
        $this->webhook('subscriptions', 7105)->assertJson(['status' => 'duplicate_refunded']);
        $this->webhook('subscriptions', 7105)->assertJson(['status' => 'duplicate']);

        $this->assertSame(['7105'], $this->reembolsados);
        $this->assertEquals(SubscriptionStatus::ACTIVE, $this->subscription->fresh()->status);
        $this->assertSame('7104', $this->subscriptionPayment->fresh()->external_id);
    }

    public function test_un_pago_viejo_de_una_suscripcion_ya_paga_no_se_devuelve()
    {
        $this->pagoEnMp(7106, 'subscription:'.$this->subscription->id, 1000, now()->toIso8601String());
        $this->pagoEnMp(7107, 'subscription:'.$this->subscription->id, 1000, now()->subDays(5)->toIso8601String());

        $this->webhook('subscriptions', 7106)->assertJson(['status' => 'processed']);
        $this->webhook('subscriptions', 7107)->assertJson(['status' => 'payment_before_checkout']);

        $this->assertSame([], $this->reembolsados);
    }
}
