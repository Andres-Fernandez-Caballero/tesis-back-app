<?php

namespace Tests\Feature\Filament;

use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\TransactionStatus;
use App\Filament\App\Resources\MisTurnosResource\Pages\ListMisTurnos;
use App\Filament\App\Resources\SolicitudesPendientesResource\Pages\ListSolicitudesPendientes;
use App\Mail\BookingRefundNoticeMail;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\User;
use App\Notifications\UserNotification;
use App\Services\Payments\RefundOutcome;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU007 / CU009, regla R1: si cancela el local o el masajista se reembolsa el
 * 100% (refund sin monto = total en Mercado Pago), se avisa al cliente y al
 * otro actor (local ↔ masajista).
 */
class CancelacionPorLocalYMasajistaTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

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

    // R1: el local cancela un turno pago a menos de 24 hs → igual se devuelve el 100%.
    public function test_local_cancela_turno_pago_y_se_reembolsa_el_100_por_ciento()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, now()->addHours(3));
        $payment = $this->agregarPago($booking, externalId: '777001');

        $this->actingAsPanel($this->owner);

        Livewire::test(ListSolicitudesPendientes::class)
            ->callTableAction('cancelar', $booking, data: ['reason' => 'Motivo de prueba de la cancelación.'])
            ->assertNotified('Turno cancelado y reembolso emitido');

        $this->assertSame([['777001', null]], $calls->getArrayCopy());
        $this->assertInstanceOf(BookingCancelled::class, $booking->fresh()->state);
        $this->assertEquals(PaymentStatus::REFUNDED, $payment->fresh()->payment_status);
        $this->assertEquals(TransactionStatus::REFUNDED, $booking->transaction->fresh()->status);
        $this->assertDatabaseHas('payment_refunds', ['payment_id' => $payment->id, 'percentage' => 100, 'cancelled_by' => 'local']);
    }

    // R1 + aviso al otro actor: si cancela el local, se avisa al cliente y al masajista.
    public function test_local_cancela_y_se_notifica_al_cliente_y_al_masajista()
    {
        $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name);
        $this->agregarPago($booking);

        $this->actingAsPanel($this->owner);

        Livewire::test(ListSolicitudesPendientes::class)->callTableAction('cancelar', $booking, data: ['reason' => 'Motivo de prueba de la cancelación.']);

        Notification::assertSentTo($this->client, UserNotification::class, fn ($n) => $n->title === 'Turno cancelado'
            && str_contains($n->body, 'cancelado por el local')
            && str_contains($n->body, '100%'));
        Notification::assertSentTo($this->therapistUser, UserNotification::class, fn ($n) => $n->title === 'Turno cancelado por el local'
            && str_contains($n->body, 'Ana Pérez'));
        Notification::assertNotSentTo($this->owner, UserNotification::class);
    }

    // R1: el masajista cancela un turno pago → 100% y aviso al cliente y al local.
    public function test_masajista_cancela_turno_pago_reembolsa_el_100_y_avisa_al_local()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, now()->addHours(2));
        $payment = $this->agregarPago($booking, externalId: '777002');

        $this->actingAsPanel($this->therapistUser);

        Livewire::test(ListMisTurnos::class)
            ->callTableAction('cancelar', $booking, data: ['reason' => 'Motivo de prueba de la cancelación.'])
            ->assertNotified('Turno cancelado y reembolso emitido');

        $this->assertSame([['777002', null]], $calls->getArrayCopy());
        $this->assertEquals(PaymentStatus::REFUNDED, $payment->fresh()->payment_status);
        $this->assertDatabaseHas('payment_refunds', ['payment_id' => $payment->id, 'percentage' => 100, 'cancelled_by' => 'therapist']);

        Notification::assertSentTo($this->client, UserNotification::class, fn ($n) => str_contains($n->body, 'cancelado por el masajista'));
        Notification::assertSentTo($this->owner, UserNotification::class, fn ($n) => $n->title === 'Turno cancelado por el masajista'
            && str_contains($n->body, 'Masajista De Prueba')
            && str_contains($n->body, 'Ana Pérez'));
        Notification::assertNotSentTo($this->therapistUser, UserNotification::class);
    }

    // CU009: si MP rechaza el reembolso del local, el turno igual se cancela y el admin recibe el aviso.
    public function test_si_falla_el_reembolso_del_local_el_turno_queda_cancelado_y_se_avisa_al_admin()
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::ADMIN);
        $this->fakeRefunds(RefundOutcome::failure('MP caído'));
        $booking = $this->crearReserva(BookingConfirmed::$name);
        $payment = $this->agregarPago($booking);

        $this->actingAsPanel($this->owner);

        Livewire::test(ListSolicitudesPendientes::class)
            ->callTableAction('cancelar', $booking, data: ['reason' => 'Motivo de prueba de la cancelación.'])
            ->assertNotified('Turno cancelado (el reembolso falló: se avisó al administrador)');

        $this->assertInstanceOf(BookingCancelled::class, $booking->fresh()->state);
        $this->assertEquals(PaymentStatus::APPROVED, $payment->fresh()->payment_status);
        Mail::assertSent(BookingRefundNoticeMail::class, fn ($mail) => $mail->hasTo($admin->email) && $mail->refundPercentage === 100);
    }

    public function test_local_cancela_turno_sin_pago_no_intenta_reembolsar()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name);

        $this->actingAsPanel($this->owner);

        Livewire::test(ListSolicitudesPendientes::class)
            ->callTableAction('cancelar', $booking, data: ['reason' => 'Motivo de prueba de la cancelación.'])
            ->assertNotified('Turno cancelado');

        $this->assertCount(0, $calls);
        $this->assertInstanceOf(BookingCancelled::class, $booking->fresh()->state);
        Notification::assertSentTo($this->client, UserNotification::class);
        Notification::assertSentTo($this->therapistUser, UserNotification::class);
    }
}
