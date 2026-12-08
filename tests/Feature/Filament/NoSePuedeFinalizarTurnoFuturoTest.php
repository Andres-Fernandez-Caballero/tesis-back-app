<?php

namespace Tests\Feature\Filament;

use App\Filament\App\Resources\MisTurnosResource\Pages\ListMisTurnos;
use App\Filament\App\Resources\SolicitudesPendientesResource\Pages\ListSolicitudesPendientes;
use App\Filament\App\Widgets\CalendarioLocalWidget;
use App\Filament\App\Widgets\MiCalendarioWidget;
use App\Models\Therapists\States\Booking\BookingCompleted;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * Fase 4 (M1): el local o el masajista no pueden "Finalizar" un turno que todavía
 * no empezó. Si pudieran, el cliente perdería el reembolso (R2: no se cancela un
 * turno finalizado) y arrancaría antes de tiempo la ventana para calificar (CU010).
 */
class NoSePuedeFinalizarTurnoFuturoTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->crearEscenario();
    }

    private function actingAsPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    public function test_el_local_no_ve_finalizar_en_un_turno_futuro(): void
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, now()->addDays(3));
        $this->actingAsPanel($this->owner);

        Livewire::test(ListSolicitudesPendientes::class)->assertTableActionHidden('finalizar', $booking);
        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
    }

    public function test_el_masajista_no_ve_finalizar_en_un_turno_futuro(): void
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, now()->addDays(3));
        $this->actingAsPanel($this->therapistUser);

        Livewire::test(ListMisTurnos::class)->assertTableActionHidden('finalizar', $booking);
    }

    public function test_desde_los_calendarios_tampoco_se_finaliza_un_turno_futuro(): void
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, now()->addDays(3));

        $this->actingAsPanel($this->owner);
        Livewire::test(CalendarioLocalWidget::class)
            ->call('onEventClick', ['id' => $booking->id])
            ->assertActionHidden(['view', 'completar']);

        $this->actingAsPanel($this->therapistUser);
        Livewire::test(MiCalendarioWidget::class)
            ->call('onEventClick', ['id' => $booking->id])
            ->assertActionHidden(['view', 'finalizar']);

        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
    }

    public function test_un_turno_que_ya_empezo_si_se_puede_finalizar(): void
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, now()->subMinutes(30));
        $this->actingAsPanel($this->owner);

        Livewire::test(ListSolicitudesPendientes::class)->callTableAction('finalizar', $booking);

        $this->assertInstanceOf(BookingCompleted::class, $booking->fresh()->state);
    }
}
