<?php

namespace Tests\Feature\Api;

use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\TransactionStatus;
use App\Mail\BookingRefundNoticeMail;
use App\Models\Payments\PaymentRefund;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\User;
use App\Notifications\UserNotification;
use App\Services\Payments\RefundOutcome;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU007 (cancelar reserva) + CU009 (reembolsos), reglas R2 y R3:
 * el cliente cancela un turno pago y el reembolso se hace solo por Mercado Pago
 * (100% con 24 hs o más de anticipación, 50% con menos).
 */
class CancelacionPorClienteReembolsoTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEscenario();

        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::ADMIN);

        Mail::fake();
        Notification::fake();

        // Momento fijo para los cálculos de anticipación.
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
    }

    // R2: con 24 hs o más se reembolsa el total (refund sin monto = total en MP).
    public function test_cliente_cancela_con_mas_de_24hs_y_se_reembolsa_el_100_por_ciento_automaticamente()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-13 10:00'));
        $payment = $this->agregarPago($booking, externalId: '555001');

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")
            ->assertOk()
            ->assertJsonPath('message', 'El turno fue cancelado. Te reembolsamos el 100% del monto abonado ($100) por Mercado Pago. Puede demorar unos días hábiles en verse reflejado.')
            ->assertJsonPath('refund.percentage', 100)
            ->assertJsonPath('refund.status', 'refunded');

        $this->assertSame([['555001', null]], $calls->getArrayCopy());
        $this->assertInstanceOf(BookingCancelled::class, $booking->fresh()->state);
        $this->assertEquals(PaymentStatus::REFUNDED, $payment->fresh()->payment_status);
        $this->assertEquals(TransactionStatus::REFUNDED, $booking->transaction->fresh()->status);
        $this->assertDatabaseHas('payment_refunds', [
            'payment_id' => $payment->id,
            'percentage' => 100,
            'status' => PaymentRefund::STATUS_SUCCEEDED,
            'cancelled_by' => 'client',
            'mp_refund_id' => 'refund-1',
        ]);

        // Si el reembolso salió bien, no hace falta molestar al admin.
        Mail::assertNotSent(BookingRefundNoticeMail::class);
    }

    // R3: con menos de 24 hs se reembolsa la mitad (refund parcial con monto).
    public function test_cliente_cancela_con_menos_de_24hs_y_se_reembolsa_el_50_por_ciento_con_monto()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-10 14:00'), precio: 15000);
        $payment = $this->agregarPago($booking, externalId: '555002');

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")
            ->assertOk()
            ->assertJsonPath('message', 'El turno fue cancelado. Te reembolsamos el 50% del monto abonado ($7.500) por Mercado Pago. Puede demorar unos días hábiles en verse reflejado.')
            ->assertJsonPath('refund.percentage', 50)
            ->assertJsonPath('refund.amount', 7500);

        $this->assertSame([['555002', 7500.0]], $calls->getArrayCopy());
        $this->assertEquals(PaymentStatus::PARTIALLY_REFUNDED, $payment->fresh()->payment_status);
        $this->assertEquals(TransactionStatus::PARTIALLY_REFUNDED, $booking->transaction->fresh()->status);
        $this->assertDatabaseHas('payment_refunds', ['payment_id' => $payment->id, 'percentage' => 50, 'amount' => 7500]);
    }

    // R2/R3 borde: exactamente 24 hs antes todavía es 100% (decisión del 07/12/2026).
    public function test_cancelar_exactamente_24hs_antes_reembolsa_el_100_por_ciento()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-11 10:00'));
        $this->agregarPago($booking, externalId: '555003');

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk()->assertJsonPath('refund.percentage', 100);
        $this->assertSame([['555003', null]], $calls->getArrayCopy());
    }

    // R3 borde: 23:59 hs antes ya es 50%.
    public function test_cancelar_23_59hs_antes_reembolsa_el_50_por_ciento()
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:01:00'));
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-11 10:00'));
        $this->agregarPago($booking, externalId: '555004');

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk()->assertJsonPath('refund.percentage', 50);
        $this->assertSame([['555004', 50.0]], $calls->getArrayCopy());
    }

    // CU007 (decisión del dueño, 08/12/2026): un turno cuya hora ya pasó no se puede
    // cancelar (para eso están "finalizar" y la expiración automática); no se reembolsa nada.
    public function test_cancelar_un_turno_cuya_hora_ya_paso_esta_bloqueado()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-10 08:00'));
        $payment = $this->agregarPago($booking, externalId: '555005');

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Este turno ya pasó: no se puede cancelar.');

        $this->assertCount(0, $calls);
        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
        $this->assertEquals(PaymentStatus::APPROVED, $payment->fresh()->payment_status);
        $this->assertDatabaseCount('payment_refunds', 0);
        Notification::assertNothingSent();
    }

    // Borde: si el turno empieza justo ahora ya se considera pasado.
    public function test_cancelar_un_turno_que_empieza_justo_ahora_esta_bloqueado()
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-10 10:00'));

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Este turno ya pasó: no se puede cancelar.');
    }

    // Borde: un minuto antes del turno todavía se puede cancelar (50%).
    public function test_cancelar_un_minuto_antes_del_turno_reembolsa_el_50_por_ciento()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-10 10:01'));
        $this->agregarPago($booking, externalId: '555007');

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk()->assertJsonPath('refund.percentage', 50);
        $this->assertSame([['555007', 50.0]], $calls->getArrayCopy());
    }

    // CU009: si Mercado Pago rechaza el reembolso, la cancelación no se pierde,
    // queda registrado el error y el admin recibe el aviso para hacerlo a mano.
    public function test_si_el_reembolso_falla_el_turno_queda_cancelado_y_se_avisa_al_admin()
    {
        $this->fakeRefunds(RefundOutcome::failure('MP: saldo insuficiente'));
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-13 10:00'));
        $payment = $this->agregarPago($booking, externalId: '555006');

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")
            ->assertOk()
            ->assertJsonPath('message', 'El turno fue cancelado. Te corresponde un reembolso del 100% del monto abonado ($100): lo vamos a procesar a la brevedad.')
            ->assertJsonPath('refund.status', 'failed');

        $this->assertInstanceOf(BookingCancelled::class, $booking->fresh()->state);
        $this->assertEquals(PaymentStatus::APPROVED, $payment->fresh()->payment_status);
        $this->assertDatabaseHas('payment_refunds', [
            'payment_id' => $payment->id,
            'status' => PaymentRefund::STATUS_FAILED,
            'error' => 'MP: saldo insuficiente',
        ]);

        Mail::assertSent(BookingRefundNoticeMail::class, fn ($mail) => $mail->hasTo($this->admin->email)
            && $mail->booking->is($booking)
            && $mail->refundPercentage === 100
            && $mail->refundAmount === 100.0);
    }

    // Un pago aprobado sin id de Mercado Pago no se puede reembolsar solo: va al admin.
    public function test_pago_sin_id_de_mercado_pago_queda_para_reembolso_manual()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-10 14:00'));
        $this->agregarPago($booking, externalId: null);

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk()->assertJsonPath('refund.status', 'failed');

        $this->assertCount(0, $calls);
        Mail::assertSent(BookingRefundNoticeMail::class, fn ($mail) => $mail->refundPercentage === 50 && $mail->refundAmount === 50.0);
    }

    public function test_si_falla_el_reembolso_y_no_hay_admins_la_cancelacion_no_falla()
    {
        $this->admin->delete();
        $this->fakeRefunds(RefundOutcome::failure('timeout'));
        $booking = $this->crearReserva(BookingConfirmed::$name);
        $this->agregarPago($booking);

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk();

        $this->assertInstanceOf(BookingCancelled::class, $booking->fresh()->state);
        Mail::assertNothingSent();
    }

    // CU007: cuando cancela el cliente se avisa al dueño del local y al masajista.
    public function test_cliente_cancela_y_se_notifica_al_local_y_al_masajista()
    {
        $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-13 10:00'));
        $this->agregarPago($booking);

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk();

        $esAviso = fn (UserNotification $n) => $n->title === 'Turno cancelado por el cliente'
            && str_contains($n->body, 'Ana Pérez')
            && str_contains($n->body, '13/12/2026')
            && str_contains($n->body, '10:00');

        Notification::assertSentTo($this->owner, UserNotification::class, $esAviso);
        Notification::assertSentTo($this->therapistUser, UserNotification::class, $esAviso);
        // CU007 (12/12/2026): el cliente también recibe la constancia, con el reembolso.
        Notification::assertSentTo($this->client, UserNotification::class, fn (UserNotification $n) => $n->title === 'Turno cancelado'
            && $n->body === 'Cancelaste tu turno del 13/12/2026 a las 10:00. Te reembolsamos el 100% ($100) por Mercado Pago; puede demorar unos días hábiles en verse reflejado.');
    }

    // CU007: si el reembolso automático falla, la constancia del cliente dice que se va a procesar.
    public function test_si_el_reembolso_falla_el_cliente_recibe_la_constancia_con_el_reembolso_pendiente()
    {
        $this->fakeRefunds(RefundOutcome::failure('Unauthorized use of live credentials'));
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-10 14:00'));
        $this->agregarPago($booking);

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk();

        Notification::assertSentTo($this->client, UserNotification::class, fn (UserNotification $n) => $n->title === 'Turno cancelado'
            && $n->body === 'Cancelaste tu turno del 10/12/2026 a las 14:00. Te corresponde el reembolso del 50% ($50): lo vamos a procesar a la brevedad.');
    }

    // CU007 sin pago: la constancia del cliente no menciona reembolso.
    public function test_cliente_cancela_turno_sin_pago_recibe_la_constancia_sin_reembolso()
    {
        $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-13 10:00'));

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk();

        Notification::assertSentTo($this->client, UserNotification::class, fn (UserNotification $n) => $n->title === 'Turno cancelado'
            && $n->body === 'Cancelaste tu turno del 13/12/2026 a las 10:00.');
    }

    // CU007 sin pago: igual se avisa al local y al masajista, sin reembolso.
    public function test_cliente_cancela_turno_sin_pago_avisa_al_local_y_al_masajista_sin_reembolsar()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name);

        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")
            ->assertOk()
            ->assertJsonPath('message', 'El turno fue cancelado.')
            ->assertJsonPath('refund', null);

        $this->assertCount(0, $calls);
        Notification::assertSentTo($this->owner, UserNotification::class);
        Notification::assertSentTo($this->therapistUser, UserNotification::class);
    }
}
