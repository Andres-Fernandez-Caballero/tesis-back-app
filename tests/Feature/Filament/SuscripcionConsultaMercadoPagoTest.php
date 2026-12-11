<?php

namespace Tests\Feature\Filament;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Filament\App\Pages\Suscripcion;
use App\Models\Subscriptions\Subscription;
use App\Models\Subscriptions\SubscriptionPayment;
use App\Services\MercadoPagoService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * Pago de la suscripción del local (plan B del webhook). Si la notificación de
 * MP no llega, al volver al panel (página Suscripción) se buscan en MP los pagos
 * aprobados con external_reference 'subscription:{id}' y se procesan con el
 * mismo handler idempotente del webhook (valida referencia y monto).
 */
class SuscripcionConsultaMercadoPagoTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    /** @var array<int, object> */
    private array $mpPayments = [];

    /** @var array<int, string> */
    private array $busqueda = [];

    private int $busquedas = 0;

    private Subscription $subscription;

    private SubscriptionPayment $pago;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mercadopago.access_token' => 'TEST-fake-access-token']);
        $this->crearEscenario();
        Notification::fake();

        $this->partialMock(MercadoPagoService::class, function (MockInterface $mock) {
            $mock->shouldReceive('getPaymentById')->andReturnUsing(fn (int $id) => $this->mpPayments[$id] ?? null);
            $mock->shouldReceive('searchApprovedSubscriptionPaymentIds')->andReturnUsing(function (int $id) {
                $this->busquedas++;

                return $this->busqueda;
            });
        });

        $this->subscription = $this->local->subscription;
        $this->subscription->update(['status' => SubscriptionStatus::PENDING_PAYMENT]);
        $this->pago = $this->subscription->payments()->create([
            'amount' => 18000,
            'currency' => 'ARS',
            'status' => PaymentStatus::PENDING,
            'period_start' => now()->startOfMonth(),
            'period_end' => now()->endOfMonth(),
            'preference_id' => 'pref-suscripcion',
        ]);

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->actingAs($this->owner);
    }

    private function pagoAprobadoEnMp(int $id, float $monto = 18000, ?string $referencia = null): void
    {
        $this->mpPayments[$id] = (object) [
            'id' => $id,
            'status' => 'approved',
            'transaction_amount' => $monto,
            'currency_id' => 'ARS',
            'external_reference' => $referencia ?? 'subscription:'.$this->subscription->id,
        ];
        $this->busqueda = [(string) $id];
    }

    public function test_sin_webhook_al_volver_al_panel_se_encuentra_el_pago_y_se_activa_la_suscripcion()
    {
        $this->pagoAprobadoEnMp(7001);

        Livewire::withQueryParams(['status' => 'success'])->test(Suscripcion::class);

        $this->assertEquals(SubscriptionStatus::ACTIVE, $this->subscription->fresh()->status);
        $this->assertEquals(PaymentStatus::APPROVED, $this->pago->fresh()->status);
        $this->assertSame('7001', $this->pago->fresh()->external_id);
    }

    public function test_el_boton_verificar_pago_activa_la_suscripcion()
    {
        Livewire::test(Suscripcion::class)->assertOk();
        $this->pagoAprobadoEnMp(7002);

        Livewire::test(Suscripcion::class)->call('verificarPago');

        $this->assertEquals(SubscriptionStatus::ACTIVE, $this->subscription->fresh()->status);
    }

    public function test_si_mp_no_tiene_pago_aprobado_la_suscripcion_sigue_pendiente()
    {
        Livewire::withQueryParams(['status' => 'success'])->test(Suscripcion::class);

        $this->assertEquals(SubscriptionStatus::PENDING_PAYMENT, $this->subscription->fresh()->status);
    }

    public function test_un_pago_con_monto_menor_no_activa_la_suscripcion()
    {
        $this->pagoAprobadoEnMp(7003, monto: 100);

        Livewire::withQueryParams(['status' => 'success'])->test(Suscripcion::class);

        $this->assertEquals(SubscriptionStatus::PENDING_PAYMENT, $this->subscription->fresh()->status);
    }

    public function test_un_pago_de_otra_suscripcion_no_activa_esta()
    {
        $this->pagoAprobadoEnMp(7004, referencia: 'subscription:999999');

        Livewire::withQueryParams(['status' => 'success'])->test(Suscripcion::class);

        $this->assertEquals(SubscriptionStatus::PENDING_PAYMENT, $this->subscription->fresh()->status);
    }

    public function test_si_mp_no_responde_la_pagina_igual_carga()
    {
        $this->partialMock(MercadoPagoService::class, function (MockInterface $mock) {
            $mock->shouldReceive('searchApprovedSubscriptionPaymentIds')->andThrow(new \RuntimeException('MP caído'));
        });

        Livewire::withQueryParams(['status' => 'success'])->test(Suscripcion::class)->assertOk();

        $this->assertEquals(SubscriptionStatus::PENDING_PAYMENT, $this->subscription->fresh()->status);
    }

    public function test_con_la_suscripcion_activa_no_se_consulta_mp()
    {
        $this->subscription->update(['status' => SubscriptionStatus::ACTIVE]);

        Livewire::test(Suscripcion::class);

        $this->assertSame(0, $this->busquedas);
    }

    public function test_el_retorno_de_mp_con_status_approved_se_toma_como_exito()
    {
        // MP agrega ?status=approved a la back_url y pisa nuestro status=success.
        $this->get('/api/v1/subscriptions/mp-return?status=approved&subscription_id='.$this->subscription->id)
            ->assertRedirectContains('status=success');

        $this->get('/api/v1/subscriptions/mp-return?status=rejected&subscription_id='.$this->subscription->id)
            ->assertRedirectContains('status=failure');
    }
}
