<?php

namespace Tests\Feature\Filament;

use App\Enums\PaymentStatus;
use App\Filament\App\Widgets\CalendarioLocalWidget;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * Cancelar desde el calendario del local tiene que comportarse igual que desde
 * "Turnos": reembolso del 100% (R1), motivo obligatorio (CU014) y avisos.
 * Antes pasaba el turno a cancelado directamente, sin reembolsar.
 */
class CancelacionDesdeCalendarioLocalTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        $this->crearEscenario();
    }

    private function actingAsPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    public function test_cancelar_desde_el_calendario_reembolsa_el_100_y_guarda_el_motivo(): void
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, now()->addHours(5));
        $payment = $this->agregarPago($booking, externalId: '888001');

        $this->actingAsPanel($this->owner);

        Livewire::test(CalendarioLocalWidget::class)
            ->call('onEventClick', ['id' => $booking->id])
            ->callAction(['view', 'cancelar'], data: ['reason' => 'Se cortó la luz en el local.'])
            ->assertHasNoActionErrors();

        $booking->refresh();
        $this->assertInstanceOf(BookingCancelled::class, $booking->state);
        $this->assertSame('Se cortó la luz en el local.', $booking->cancellation_reason);
        $this->assertSame([['888001', null]], $calls->getArrayCopy());
        $this->assertEquals(PaymentStatus::REFUNDED, $payment->fresh()->payment_status);
    }

    public function test_cancelar_desde_el_calendario_exige_motivo(): void
    {
        $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, now()->addHours(5));
        $this->agregarPago($booking);

        $this->actingAsPanel($this->owner);

        Livewire::test(CalendarioLocalWidget::class)
            ->call('onEventClick', ['id' => $booking->id])
            ->callAction(['view', 'cancelar'], data: ['reason' => ''])
            ->assertHasActionErrors(['reason' => 'required']);

        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
    }
}
