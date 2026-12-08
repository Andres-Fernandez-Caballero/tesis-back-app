<?php

namespace Tests\Feature\Api;

use App\Enums\BookingCancelledBy;
use App\Enums\PaymentStatus;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingExpired;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Notifications\UserNotification;
use App\Services\MercadoPagoService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU003 (reservar y pagar): al aprobarse el pago el turno queda CONFIRMADO y se
 * avisa al cliente, al dueño del local y al masajista. Incluye la auditoría M1:
 * idempotencia por id de pago de MP y re-chequeo del horario al reactivar.
 */
class PagoAprobadoTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mercadopago.access_token' => 'TEST-fake-access-token']);
        $this->crearEscenario();
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
    }

    private function mpPayment(string $id = '999001', float $amount = 100): object
    {
        return (object) [
            'id' => (int) $id,
            'status' => 'approved',
            'transaction_amount' => $amount,
            'currency_id' => 'ARS',
            'external_reference' => 'booking:1',
        ];
    }

    // CU003 flujo principal: el turno queda confirmado y el texto al cliente lo dice.
    public function test_pago_aprobado_confirma_el_turno_y_avisa_al_cliente_que_esta_confirmado()
    {
        $booking = $this->crearReserva(BookingPendingPayment::$name, Carbon::parse('2026-12-12 15:00'));
        $payment = $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);

        app(MercadoPagoService::class)->processPayment($booking, $payment, $this->mpPayment('999001'));

        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
        $this->assertEquals(PaymentStatus::APPROVED, $payment->fresh()->payment_status);
        // El id de pago de MP queda guardado: es el que se usa después para reembolsar.
        $this->assertSame('999001', $payment->fresh()->external_id);

        Notification::assertSentTo($this->client, UserNotification::class, fn ($n) => $n->title === 'Pago Aprobado'
            && $n->body === '¡Listo! Tu pago fue aprobado y tu turno del 12/12/2026 a las 15:00 está confirmado.');
    }

    // CU003: se avisa al dueño del local y al masajista del nuevo turno confirmado.
    public function test_pago_aprobado_avisa_al_local_y_al_masajista_del_nuevo_turno()
    {
        $booking = $this->crearReserva(BookingPendingPayment::$name, Carbon::parse('2026-12-12 15:00'));
        $payment = $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);

        app(MercadoPagoService::class)->processPayment($booking, $payment, $this->mpPayment());

        $esAviso = fn ($n) => $n->title === 'Nuevo turno confirmado'
            && str_contains($n->body, 'Ana Pérez')
            && str_contains($n->body, '12/12/2026')
            && str_contains($n->body, '15:00');

        Notification::assertSentTo($this->owner, UserNotification::class, $esAviso);
        Notification::assertSentTo($this->therapistUser, UserNotification::class, $esAviso);
    }

    // M1 idempotencia: el mismo pago de MP notificado dos veces se procesa una sola vez.
    public function test_el_mismo_pago_de_mp_se_procesa_una_sola_vez()
    {
        $booking = $this->crearReserva(BookingPendingPayment::$name);
        $payment = $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);
        $service = app(MercadoPagoService::class);

        $this->assertSame(MercadoPagoService::PAYMENT_CONFIRMED, $service->processPayment($booking, $payment, $this->mpPayment('999002')));
        $this->assertSame(MercadoPagoService::PAYMENT_DUPLICATE, $service->processPayment($booking->fresh(), $payment->fresh(), $this->mpPayment('999002')));

        Notification::assertSentToTimes($this->client, UserNotification::class, 1);
        $this->assertDatabaseCount('mercado_pago_processed_payments', 1);
    }

    // M1: un pago de MP ya usado para un turno no se puede aplicar a otro turno.
    public function test_un_pago_de_mp_ya_procesado_no_confirma_otro_turno()
    {
        $booking = $this->crearReserva(BookingPendingPayment::$name);
        $payment = $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);
        $otro = $this->crearReserva(BookingPendingPayment::$name, Carbon::parse('2026-12-14 18:00'));
        $otroPago = $this->agregarPago($otro, PaymentStatus::PENDING, externalId: null, preferenceId: 'pref-otro');
        $service = app(MercadoPagoService::class);

        $service->processPayment($booking, $payment, $this->mpPayment('999003'));
        $service->processPayment($otro, $otroPago, $this->mpPayment('999003'));

        $this->assertInstanceOf(BookingPendingPayment::class, $otro->fresh()->state);
        $this->assertEquals(PaymentStatus::PENDING, $otroPago->fresh()->payment_status);
    }

    // M1: pago tardío de un turno cancelado por timeout de pago (bookings:cancel-unpaid)
    // cuyo horario sigue libre → se reactiva y se limpia quién canceló y el motivo.
    public function test_pago_tardio_con_horario_libre_reactiva_el_turno_cancelado_por_timeout_y_avisa_al_local_y_al_masajista()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingCancelled::$name, Carbon::parse('2026-12-12 15:00'));
        $booking->forceFill([
            'cancelled_by' => BookingCancelledBy::SYSTEM,
            'cancellation_reason' => Booking::CANCELLATION_REASON_PAYMENT_TIMEOUT,
        ])->save();
        $payment = $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);

        $outcome = app(MercadoPagoService::class)->processPayment($booking, $payment, $this->mpPayment('999004'));

        $this->assertSame(MercadoPagoService::PAYMENT_REACTIVATED, $outcome);
        $fresh = $booking->fresh();
        $this->assertInstanceOf(BookingConfirmed::class, $fresh->state);
        $this->assertNull($fresh->cancelled_by);
        $this->assertNull($fresh->cancellation_reason);
        $this->assertCount(0, $calls);
        Notification::assertSentTo($this->therapistUser, UserNotification::class, fn ($n) => str_contains($n->title, 'reactivado'));
        Notification::assertSentTo($this->owner, UserNotification::class, fn ($n) => str_contains($n->title, 'reactivado'));
    }

    // M1: turno cancelado sin registro de quién canceló (datos viejos) → también se reactiva.
    public function test_pago_tardio_reactiva_un_turno_cancelado_sin_cancelled_by()
    {
        $this->fakeRefunds();
        $booking = $this->crearReserva(BookingCancelled::$name, Carbon::parse('2026-12-12 15:00'));
        $payment = $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);

        $outcome = app(MercadoPagoService::class)->processPayment($booking, $payment, $this->mpPayment('999014'));

        $this->assertSame(MercadoPagoService::PAYMENT_REACTIVATED, $outcome);
    }

    // CU007: el cliente cerró el checkout (cancel-pending) pero el pago se aprobó igual:
    // no fue una cancelación explícita, así que se reactiva si el horario sigue libre.
    public function test_pago_tardio_reactiva_un_turno_cancelado_al_cerrar_el_checkout()
    {
        $this->fakeRefunds();
        $booking = $this->crearReserva(BookingPendingPayment::$name, Carbon::parse('2026-12-12 15:00'));
        $payment = $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);

        Sanctum::actingAs($this->client);
        $this->postJson("/api/v1/bookings/{$booking->id}/cancel-pending")->assertOk();
        $this->assertSame(BookingCancelledBy::SYSTEM, $booking->fresh()->cancelled_by);

        $outcome = app(MercadoPagoService::class)->processPayment($booking->fresh(), $payment, $this->mpPayment('999015'));

        $this->assertSame(MercadoPagoService::PAYMENT_REACTIVATED, $outcome);
    }

    /** @return array<string, array{BookingCancelledBy}> */
    public static function cancelacionesIntencionales(): array
    {
        return [
            'el cliente' => [BookingCancelledBy::CLIENT],
            'el local' => [BookingCancelledBy::LOCAL],
            'el masajista' => [BookingCancelledBy::THERAPIST],
        ];
    }

    // CU007 / R1: un turno cancelado a propósito (cliente, local o masajista) NO se
    // reactiva con un pago tardío aunque el horario esté libre: se reembolsa el 100%.
    #[\PHPUnit\Framework\Attributes\DataProvider('cancelacionesIntencionales')]
    public function test_pago_tardio_de_un_turno_cancelado_intencionalmente_no_lo_reactiva_y_reembolsa_el_100(BookingCancelledBy $por)
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingCancelled::$name, Carbon::parse('2026-12-12 15:00'));
        $booking->forceFill(['cancelled_by' => $por, 'cancellation_reason' => 'Ya no puedo ir'])->save();
        $payment = $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);

        $outcome = app(MercadoPagoService::class)->processPayment($booking, $payment, $this->mpPayment('999016'));

        $this->assertSame(MercadoPagoService::PAYMENT_CANCELLED_REFUNDED, $outcome);
        $fresh = $booking->fresh();
        $this->assertInstanceOf(BookingCancelled::class, $fresh->state);
        $this->assertSame($por, $fresh->cancelled_by);
        $this->assertSame('Ya no puedo ir', $fresh->cancellation_reason);
        $this->assertSame([['999016', null]], $calls->getArrayCopy());
        $this->assertEquals(PaymentStatus::REFUNDED, $payment->fresh()->payment_status);

        Notification::assertSentTo($this->client, UserNotification::class, fn ($n) => $n->title === 'Pago reembolsado'
            && str_contains($n->body, 'la reserva ya estaba cancelada')
            && str_contains($n->body, 'reembolsamos el 100%'));
        Notification::assertNotSentTo($this->client, UserNotification::class, fn ($n) => $n->title === 'Pago Aprobado');
        Notification::assertNotSentTo($this->owner, UserNotification::class);
    }

    // M1 / carrera con bookings:cancel-unpaid: el webhook trae una instancia vieja del
    // turno (pending_payment) pero el cron ya lo canceló y otro cliente tomó el horario.
    // Se re-lee el turno bloqueado y no se pisa la cancelación.
    public function test_pago_con_instancia_vieja_relee_el_turno_y_no_confirma_si_el_cron_ya_lo_cancelo()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingPendingPayment::$name, Carbon::parse('2026-12-12 15:00'));
        $payment = $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);
        $vieja = Booking::find($booking->id);

        Booking::whereKey($booking->id)->update([
            'state' => BookingCancelled::$name,
            'cancelled_by' => BookingCancelledBy::SYSTEM->value,
            'cancellation_reason' => Booking::CANCELLATION_REASON_PAYMENT_TIMEOUT,
        ]);
        Booking::create([
            'therapist_id' => $this->therapist->id,
            'local_id' => $this->local->id,
            'especialidad_id' => $this->especialidad->id,
            'user_id' => $this->owner->id,
            'date' => '2026-12-12',
            'start_time' => '15:00:00',
            'end_time' => '16:00:00',
            'price' => 100,
            'state' => BookingConfirmed::$name,
        ]);

        $outcome = app(MercadoPagoService::class)->processPayment($vieja, $payment, $this->mpPayment('999017'));

        $this->assertSame(MercadoPagoService::PAYMENT_SLOT_TAKEN, $outcome);
        $this->assertInstanceOf(BookingCancelled::class, $booking->fresh()->state);
        $this->assertCount(1, $calls);
    }

    // M1: pago tardío pero el horario ya lo tomó otra reserva → no se reactiva y se reembolsa el 100%.
    public function test_pago_tardio_con_horario_ocupado_no_reactiva_y_reembolsa_el_100_por_ciento()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingCancelled::$name, Carbon::parse('2026-12-12 15:00'));
        $payment = $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);

        // Otro cliente reservó el mismo horario con el mismo masajista mientras tanto.
        Booking::create([
            'therapist_id' => $this->therapist->id,
            'local_id' => $this->local->id,
            'especialidad_id' => $this->especialidad->id,
            'user_id' => $this->owner->id,
            'date' => '2026-12-12',
            'start_time' => '15:00:00',
            'end_time' => '16:00:00',
            'price' => 100,
            'state' => BookingConfirmed::$name,
        ]);

        $outcome = app(MercadoPagoService::class)->processPayment($booking, $payment, $this->mpPayment('999005'));

        $this->assertSame(MercadoPagoService::PAYMENT_SLOT_TAKEN, $outcome);
        $this->assertInstanceOf(BookingCancelled::class, $booking->fresh()->state);
        $this->assertSame([['999005', null]], $calls->getArrayCopy());
        $this->assertEquals(PaymentStatus::REFUNDED, $payment->fresh()->payment_status);
        $this->assertDatabaseHas('payment_refunds', ['payment_id' => $payment->id, 'percentage' => 100, 'cancelled_by' => 'system']);

        Notification::assertSentTo($this->client, UserNotification::class, fn ($n) => str_contains($n->body, 'reembolsamos el 100%'));
        Notification::assertNotSentTo($this->client, UserNotification::class, fn ($n) => $n->title === 'Pago Aprobado');
        Notification::assertNotSentTo($this->therapistUser, UserNotification::class);
    }

    // M1: pago tardío de un turno expirado cuya fecha ya pasó → tampoco se reactiva.
    public function test_pago_tardio_de_turno_expirado_ya_pasado_se_reembolsa()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingExpired::$name, Carbon::parse('2026-12-09 15:00'));
        $payment = $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null);

        $outcome = app(MercadoPagoService::class)->processPayment($booking, $payment, $this->mpPayment('999006'));

        $this->assertSame(MercadoPagoService::PAYMENT_SLOT_TAKEN, $outcome);
        $this->assertInstanceOf(BookingExpired::class, $booking->fresh()->state);
        $this->assertCount(1, $calls);
    }
}
