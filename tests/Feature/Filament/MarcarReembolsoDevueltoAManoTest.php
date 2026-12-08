<?php

namespace Tests\Feature\Filament;

use App\Enums\BookingCancelledBy;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\TransactionStatus;
use App\Filament\Admin\Resources\ReembolsoResource\Pages\ListReembolsos;
use App\Models\Payments\PaymentRefund;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\User;
use App\Notifications\UserNotification;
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
 * CU009 — reembolsos. Flujo alternativo: Mercado Pago no permite el reembolso
 * por API (p. ej. cuentas de prueba) y el admin devuelve la plata por fuera
 * (desde la actividad de MP o por transferencia). Lo registra en BodyFix con
 * "Marcar como devuelto a mano": queda emitido, con quién y cuándo, y se
 * avisa al cliente. No se llama a Mercado Pago.
 */
class MarcarReembolsoDevueltoAManoTest extends TestCase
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

    private function reembolsoFallido(?\Carbon\Carbon $inicio = null): PaymentRefund
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, $inicio ?? now()->addDays(3)->setTime(10, 0));
        $this->agregarPago($booking);
        $this->fakeRefunds(RefundOutcome::failure('MP 401: Unauthorized use of live credentials'));
        app(BookingCancellationService::class)->cancel($booking, BookingCancelledBy::CLIENT);

        return PaymentRefund::sole();
    }

    public function test_marcar_a_mano_deja_el_reembolso_emitido_sin_llamar_a_mercado_pago(): void
    {
        $refund = $this->reembolsoFallido();
        $calls = $this->fakeRefunds();

        $result = app(BookingCancellationService::class)
            ->markRefundedManually($refund, $this->admin, 'Devuelto desde la actividad de MP');

        $this->assertTrue($result->refunded());
        $this->assertCount(0, $calls, 'no se llama a Mercado Pago');
        $refund->refresh();
        $this->assertSame(PaymentRefund::STATUS_SUCCEEDED, $refund->status);
        $this->assertNotNull($refund->resolved_manually_at);
        $this->assertSame($this->admin->id, $refund->resolved_by);
        $this->assertSame('Devuelto desde la actividad de MP', $refund->manual_note);
        $this->assertSame(PaymentStatus::REFUNDED, $refund->payment->payment_status);
        $this->assertSame(TransactionStatus::REFUNDED, $refund->payment->transaction->fresh()->status);
        Notification::assertSentTo($this->client, UserNotification::class);
    }

    public function test_marcar_a_mano_un_reembolso_parcial_deja_el_pago_parcialmente_reembolsado(): void
    {
        $refund = $this->reembolsoFallido(now()->addHours(5));
        $this->assertSame(50, $refund->percentage);

        app(BookingCancellationService::class)->markRefundedManually($refund, $this->admin);

        $this->assertSame(PaymentStatus::PARTIALLY_REFUNDED, $refund->payment->fresh()->payment_status);
    }

    public function test_no_se_puede_marcar_a_mano_un_reembolso_que_ya_salio(): void
    {
        $refund = $this->reembolsoFallido();
        app(BookingCancellationService::class)->markRefundedManually($refund, $this->admin);

        $this->expectException(RefundNotRetryableException::class);
        app(BookingCancellationService::class)->markRefundedManually($refund->fresh(), $this->admin);
    }

    public function test_admin_lo_marca_desde_el_panel_con_una_nota(): void
    {
        $refund = $this->reembolsoFallido();

        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListReembolsos::class)
            ->assertTableActionVisible('marcarDevuelto', $refund)
            ->callTableAction('marcarDevuelto', $refund, data: ['nota' => 'Devuelto por transferencia'])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Reembolso marcado como devuelto');

        $refund->refresh();
        $this->assertSame(PaymentRefund::STATUS_SUCCEEDED, $refund->status);
        $this->assertSame('Devuelto por transferencia', $refund->manual_note);

        Livewire::test(ListReembolsos::class)
            ->assertTableActionHidden('marcarDevuelto', $refund)
            ->assertTableActionHidden('reintentar', $refund);
    }
}
