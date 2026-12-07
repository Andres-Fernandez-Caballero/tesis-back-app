<?php

namespace Tests\Feature\Filament;

use App\Enums\BookingCancelledBy;
use App\Filament\App\Resources\MisTurnosResource\Pages\ListMisTurnos;
use App\Filament\App\Resources\SolicitudesPendientesResource\Pages\ListSolicitudesPendientes;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\User;
use App\Notifications\UserNotification;
use App\Services\Bookings\BookingCancellationService;
use App\Services\Bookings\BookingNotCancellableException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU014 flujo 2A: cuando el local o el masajista cancelan el servicio desde el
 * panel tienen que indicar el motivo (10–500 caracteres). Se guarda en el turno
 * y le llega al cliente en el aviso ("Motivo: ...").
 *
 * CU007 (decisión del dueño, 08/12/2026): un turno cuya hora ya pasó no se puede
 * cancelar; para eso están "finalizar" y la expiración automática.
 */
class CancelacionConMotivoPorLocalYMasajistaTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    private const MOTIVO = 'El masajista tuvo una emergencia familiar.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEscenario();

        Mail::fake();
        Notification::fake();
    }

    private function actingAsPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    // CU014 2A: el local cancela indicando el motivo → se guarda y le llega al cliente.
    public function test_local_cancela_con_motivo_y_se_guarda_y_se_avisa_al_cliente()
    {
        $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name);
        $this->agregarPago($booking);

        $this->actingAsPanel($this->owner);

        Livewire::test(ListSolicitudesPendientes::class)
            ->callTableAction('cancelar', $booking, data: ['reason' => self::MOTIVO])
            ->assertHasNoTableActionErrors();

        $booking->refresh();
        $this->assertInstanceOf(BookingCancelled::class, $booking->state);
        $this->assertSame(self::MOTIVO, $booking->cancellation_reason);
        $this->assertSame(BookingCancelledBy::LOCAL, $booking->cancelled_by);

        Notification::assertSentTo($this->client, UserNotification::class, fn ($n) => $n->title === 'Turno cancelado'
            && str_contains($n->body, 'Motivo: '.self::MOTIVO));
        Notification::assertSentTo($this->therapistUser, UserNotification::class, fn ($n) => str_contains($n->body, 'Motivo: '.self::MOTIVO));
    }

    // CU014 2A: el masajista cancela indicando el motivo.
    public function test_masajista_cancela_con_motivo_y_se_guarda_y_se_avisa_al_cliente()
    {
        $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name);
        $this->agregarPago($booking);

        $this->actingAsPanel($this->therapistUser);

        Livewire::test(ListMisTurnos::class)
            ->callTableAction('cancelar', $booking, data: ['reason' => self::MOTIVO])
            ->assertHasNoTableActionErrors();

        $booking->refresh();
        $this->assertSame(self::MOTIVO, $booking->cancellation_reason);
        $this->assertSame(BookingCancelledBy::THERAPIST, $booking->cancelled_by);

        Notification::assertSentTo($this->client, UserNotification::class, fn ($n) => str_contains($n->body, 'cancelado por el masajista')
            && str_contains($n->body, 'Motivo: '.self::MOTIVO));
    }

    // CU014 2A: el motivo es obligatorio.
    public function test_local_no_puede_cancelar_sin_motivo()
    {
        $booking = $this->crearReserva(BookingConfirmed::$name);

        $this->actingAsPanel($this->owner);

        Livewire::test(ListSolicitudesPendientes::class)
            ->callTableAction('cancelar', $booking, data: ['reason' => ''])
            ->assertHasTableActionErrors(['reason' => 'required']);

        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
        Notification::assertNothingSent();
    }

    // CU014 2A: el motivo tiene que tener entre 10 y 500 caracteres.
    public function test_masajista_no_puede_cancelar_con_motivo_demasiado_corto_o_largo()
    {
        $booking = $this->crearReserva(BookingConfirmed::$name);

        $this->actingAsPanel($this->therapistUser);

        Livewire::test(ListMisTurnos::class)
            ->callTableAction('cancelar', $booking, data: ['reason' => 'Corto'])
            ->assertHasTableActionErrors(['reason' => 'min']);

        Livewire::test(ListMisTurnos::class)
            ->callTableAction('cancelar', $booking, data: ['reason' => str_repeat('a', 501)])
            ->assertHasTableActionErrors(['reason' => 'max']);

        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
    }

    // CU007: la acción "cancelar" no aparece para un turno que ya pasó (local).
    public function test_local_no_ve_cancelar_en_un_turno_que_ya_paso()
    {
        $pasado = $this->crearReserva(BookingConfirmed::$name, now()->subHour());
        $futuro = $this->crearReserva(BookingConfirmed::$name, now()->addDays(2)->setTime(15, 0));

        $this->actingAsPanel($this->owner);

        Livewire::test(ListSolicitudesPendientes::class)
            ->assertTableActionHidden('cancelar', $pasado)
            ->assertTableActionVisible('cancelar', $futuro);
    }

    // CU007: la acción "cancelar" no aparece para un turno que ya pasó (masajista).
    public function test_masajista_no_ve_cancelar_en_un_turno_que_ya_paso()
    {
        $pasado = $this->crearReserva(BookingConfirmed::$name, now()->subDay()->setTime(10, 0));
        $futuro = $this->crearReserva(BookingConfirmed::$name, now()->addDays(2)->setTime(15, 0));

        $this->actingAsPanel($this->therapistUser);

        Livewire::test(ListMisTurnos::class)
            ->assertTableActionHidden('cancelar', $pasado)
            ->assertTableActionVisible('cancelar', $futuro);
    }

    // CU007: el servicio también lo bloquea (por si el turno pasa con el modal abierto).
    public function test_el_servicio_no_permite_que_local_masajista_o_cliente_cancelen_un_turno_pasado()
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, now()->subHour());

        foreach ([BookingCancelledBy::LOCAL, BookingCancelledBy::THERAPIST, BookingCancelledBy::CLIENT] as $by) {
            try {
                app(BookingCancellationService::class)->cancel($booking, $by, self::MOTIVO);
                $this->fail("Se permitió cancelar un turno pasado como {$by->value}.");
            } catch (BookingNotCancellableException $e) {
                $this->assertSame('Este turno ya pasó: no se puede cancelar.', $e->getMessage());
            }
        }

        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
        Notification::assertNothingSent();
    }

    // El sistema (pago tardío con horario ocupado) sí puede cancelar/reembolsar un turno pasado.
    public function test_el_sistema_puede_cancelar_un_turno_pasado()
    {
        $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, now()->subHour());
        $this->agregarPago($booking);

        app(BookingCancellationService::class)->cancel($booking, BookingCancelledBy::SYSTEM);

        $booking->refresh();
        $this->assertInstanceOf(BookingCancelled::class, $booking->state);
        $this->assertSame(BookingCancelledBy::SYSTEM, $booking->cancelled_by);
    }
}
