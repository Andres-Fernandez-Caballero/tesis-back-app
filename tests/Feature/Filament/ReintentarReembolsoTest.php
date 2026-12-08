<?php

namespace Tests\Feature\Filament;

use App\Enums\BookingCancelledBy;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\TransactionStatus;
use App\Filament\Admin\Resources\ReembolsoResource;
use App\Filament\Admin\Resources\ReembolsoResource\Pages\ListReembolsos;
use App\Models\Payments\PaymentRefund;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\User;
use App\Services\Bookings\BookingCancellationService;
use App\Services\Bookings\RefundNotRetryableException;
use App\Services\Payments\RefundOutcome;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU009 — reembolsos. Flujo alternativo: Mercado Pago rechaza el reembolso
 * automático (caído, credenciales, etc.). El turno queda cancelado y el
 * reembolso "fallido"; el admin lo ve en "Reembolsos" y lo reintenta desde
 * el panel. Un reintento exitoso deja el pago reembolsado y avisa al cliente.
 */
class ReintentarReembolsoTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->crearEscenario();
        $this->admin = User::factory()->create(['must_change_password' => false]);
        $this->admin->assignRole(Role::ADMIN);
    }

    /** Cancela un turno pago con MP rechazando el reembolso → reembolso fallido. */
    private function reembolsoFallido(?\Carbon\Carbon $inicio = null): PaymentRefund
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, $inicio ?? now()->addDays(3)->setTime(10, 0));
        $this->agregarPago($booking);
        $this->fakeRefunds(RefundOutcome::failure('MP 401: Unauthorized use of live credentials'));

        app(BookingCancellationService::class)->cancel($booking, BookingCancelledBy::CLIENT);

        $refund = PaymentRefund::sole();
        $this->assertSame(PaymentRefund::STATUS_FAILED, $refund->status);
        $this->assertSame(PaymentStatus::APPROVED, $refund->payment->fresh()->payment_status);

        return $refund;
    }

    public function test_reintento_exitoso_deja_el_pago_reembolsado_y_avisa_al_cliente(): void
    {
        $refund = $this->reembolsoFallido();
        $calls = $this->fakeRefunds(RefundOutcome::success('refund-ok'));

        $result = app(BookingCancellationService::class)->retryRefund($refund);

        $this->assertTrue($result->refunded());
        $this->assertSame([['1234567890', null]], $calls->getArrayCopy(), 'reembolso total (sin monto)');
        $refund->refresh();
        $this->assertSame(PaymentRefund::STATUS_SUCCEEDED, $refund->status);
        $this->assertSame('refund-ok', $refund->mp_refund_id);
        $this->assertNull($refund->error);
        $this->assertSame(PaymentStatus::REFUNDED, $refund->payment->payment_status);
        $this->assertSame(TransactionStatus::REFUNDED, $refund->payment->transaction->fresh()->status);
        Notification::assertSentTo($this->client, \App\Notifications\UserNotification::class);
    }

    public function test_reintento_de_un_reembolso_parcial_manda_el_monto(): void
    {
        // R3: el cliente canceló con menos de 24 hs → 50%
        $refund = $this->reembolsoFallido(now()->addHours(5));
        $this->assertSame(50, $refund->percentage);
        $calls = $this->fakeRefunds(RefundOutcome::success('refund-50'));

        app(BookingCancellationService::class)->retryRefund($refund);

        $this->assertSame([['1234567890', 50.0]], $calls->getArrayCopy());
        $this->assertSame(PaymentStatus::PARTIALLY_REFUNDED, $refund->payment->fresh()->payment_status);
    }

    public function test_reintento_que_vuelve_a_fallar_deja_el_reembolso_fallido_con_el_nuevo_error(): void
    {
        $refund = $this->reembolsoFallido();
        $this->fakeRefunds(RefundOutcome::failure('MP caído'));

        $result = app(BookingCancellationService::class)->retryRefund($refund);

        $this->assertTrue($result->failed());
        $refund->refresh();
        $this->assertSame(PaymentRefund::STATUS_FAILED, $refund->status);
        $this->assertSame('MP caído', $refund->error);
        $this->assertSame(PaymentStatus::APPROVED, $refund->payment->payment_status);
    }

    public function test_no_se_puede_reintentar_un_reembolso_que_ya_salio(): void
    {
        $refund = $this->reembolsoFallido();
        $this->fakeRefunds(RefundOutcome::success('refund-ok'));
        app(BookingCancellationService::class)->retryRefund($refund);

        $calls = $this->fakeRefunds(RefundOutcome::success('refund-2'));
        $this->expectException(RefundNotRetryableException::class);

        try {
            app(BookingCancellationService::class)->retryRefund($refund->fresh());
        } finally {
            $this->assertCount(0, $calls, 'no se pide un segundo reembolso a MP');
        }
    }

    public function test_admin_ve_los_reembolsos_fallidos_y_los_reintenta_desde_el_panel(): void
    {
        $refund = $this->reembolsoFallido();
        $this->fakeRefunds(RefundOutcome::success('refund-ok'));

        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListReembolsos::class)
            ->assertCanSeeTableRecords([$refund])
            ->assertTableActionVisible('reintentar', $refund)
            ->callTableAction('reintentar', $refund)
            ->assertNotified('Reembolso emitido');

        $this->assertSame(PaymentRefund::STATUS_SUCCEEDED, $refund->fresh()->status);
    }

    public function test_el_boton_no_aparece_en_reembolsos_exitosos(): void
    {
        $refund = $this->reembolsoFallido();
        $this->fakeRefunds(RefundOutcome::success('refund-ok'));
        app(BookingCancellationService::class)->retryRefund($refund);

        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListReembolsos::class)
            ->assertTableActionHidden('reintentar', $refund->fresh());
    }

    public function test_solo_el_admin_accede_a_reembolsos(): void
    {
        $this->actingAs($this->client);
        $this->assertFalse(ReembolsoResource::canViewAny());

        $this->actingAs($this->admin);
        $this->assertTrue(ReembolsoResource::canViewAny());
    }
}
