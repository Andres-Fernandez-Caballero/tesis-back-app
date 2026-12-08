<?php

namespace Tests\Feature\Filament;

use App\Enums\BookingCancelledBy;
use App\Enums\PaymentStatus;
use App\Enums\Role;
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
 * Fase 4 (revisión de código #2 y #3), CU009 y R3:
 * - Si MP procesó el reembolso pero la respuesta no llegó (timeout), el reintento no
 *   puede pedir otro: antes se consulta lo que MP ya devolvió de ese pago.
 * - Un reembolso que quedó "En curso" (se cortó el proceso) tiene que poder resolverse.
 */
class ReembolsoSinDobleDevolucionTest extends TestCase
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

    /** R3: el cliente cancela con menos de 24 hs (50% de $100) y MP "falla". */
    private function reembolsoParcialFallido(): PaymentRefund
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, now()->addHours(5));
        $this->agregarPago($booking);
        $this->fakeRefunds(RefundOutcome::failure('cURL error 28: timeout'));
        app(BookingCancellationService::class)->cancel($booking, BookingCancelledBy::CLIENT);

        return PaymentRefund::sole();
    }

    public function test_si_mp_ya_lo_habia_devuelto_el_reintento_no_pide_otro_reembolso(): void
    {
        $refund = $this->reembolsoParcialFallido();
        $calls = $this->fakeRefunds(RefundOutcome::success('no-deberia'), yaReembolsadoEnMp: 50.0);

        $result = app(BookingCancellationService::class)->retryRefund($refund);

        $this->assertTrue($result->refunded());
        $this->assertSame([], $calls->getArrayCopy(), 'no se pide un segundo reembolso');
        $this->assertSame(PaymentRefund::STATUS_SUCCEEDED, $refund->fresh()->status);
        $this->assertSame(PaymentStatus::PARTIALLY_REFUNDED, $refund->payment->fresh()->payment_status);
    }

    public function test_si_no_se_puede_consultar_mp_el_reintento_no_arriesga_un_doble_reembolso(): void
    {
        $refund = $this->reembolsoParcialFallido();
        $calls = $this->fakeRefunds(RefundOutcome::success('no-deberia'), yaReembolsadoEnMp: null);

        $result = app(BookingCancellationService::class)->retryRefund($refund);

        $this->assertFalse($result->refunded());
        $this->assertSame([], $calls->getArrayCopy());
        $this->assertSame(PaymentRefund::STATUS_FAILED, $refund->fresh()->status);
        $this->assertSame(PaymentStatus::APPROVED, $refund->payment->fresh()->payment_status);
    }

    private function reembolsoTrabado(int $minutos): PaymentRefund
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, now()->addDays(3));
        $this->agregarPago($booking);
        // El proceso se cortó entre el commit y la llamada a MP: quedó "En curso".
        $booking->state->transitionTo(\App\Models\Therapists\States\Booking\BookingCancelled::class);
        $payment = $booking->transaction->payments()->sole();
        $refund = app(BookingCancellationService::class)->startRefund($payment, 100, 100.0, BookingCancelledBy::LOCAL);
        PaymentRefund::whereKey($refund->id)->update(['updated_at' => now()->subMinutes($minutos)]);

        return $refund->fresh();
    }

    public function test_un_reembolso_trabado_en_curso_se_puede_reintentar_y_se_ve_en_el_contador(): void
    {
        $refund = $this->reembolsoTrabado(15);
        $this->assertSame('1', ReembolsoResource::getNavigationBadge());

        $calls = $this->fakeRefunds(RefundOutcome::success('refund-ok'));
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListReembolsos::class)->callTableAction('reintentar', $refund);

        $this->assertSame([['1234567890', null]], $calls->getArrayCopy());
        $this->assertSame(PaymentRefund::STATUS_SUCCEEDED, $refund->fresh()->status);
        $this->assertSame(PaymentStatus::REFUNDED, $refund->payment->fresh()->payment_status);
    }

    public function test_un_reembolso_recien_iniciado_no_se_puede_reintentar(): void
    {
        $refund = $this->reembolsoTrabado(2);

        $this->expectException(RefundNotRetryableException::class);
        app(BookingCancellationService::class)->retryRefund($refund);
    }
}
