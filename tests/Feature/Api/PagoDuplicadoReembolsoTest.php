<?php

namespace Tests\Feature\Api;

use App\Enums\BookingCancelledBy;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\TransactionStatus;
use App\Mail\BookingRefundNoticeMail;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentRefund;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Models\User;
use App\Notifications\UserNotification;
use App\Services\MercadoPagoService;
use App\Services\Payments\RefundOutcome;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU003 / CU009: si llega un segundo pago aprobado para una reserva que ya
 * estaba paga (otra preference o el mismo checkout pagado dos veces), ese pago
 * extra se registra y se devuelve al 100% automáticamente. Si MP rechaza el
 * reembolso se avisa al admin para hacerlo a mano.
 * También: no se genera una preference nueva si ya hay una pendiente vigente.
 */
class PagoDuplicadoReembolsoTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mercadopago.access_token' => 'TEST-fake-access-token']);
        $this->crearEscenario();
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::ADMIN);
        Mail::fake();
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
    }

    private function mpPayment(string $id, float $amount = 100): object
    {
        return (object) [
            'id' => (int) $id,
            'status' => 'approved',
            'transaction_amount' => $amount,
            'currency_id' => 'ARS',
            'external_reference' => 'booking:1',
        ];
    }

    // Mismo checkout pagado dos veces: el segundo pago se devuelve entero.
    public function test_segundo_pago_aprobado_de_la_misma_preference_se_reembolsa_al_100()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-12 15:00'));
        $original = $this->agregarPago($booking, PaymentStatus::APPROVED, externalId: '888001', preferenceId: 'pref-a');

        $outcome = app(MercadoPagoService::class)->processPayment($booking, $original, $this->mpPayment('888002'));

        $this->assertSame(MercadoPagoService::PAYMENT_EXTRA_REFUNDED, $outcome);
        $this->assertSame([['888002', null]], $calls->getArrayCopy());

        // El pago original sigue aprobado y el turno confirmado.
        $this->assertEquals(PaymentStatus::APPROVED, $original->fresh()->payment_status);
        $this->assertSame('888001', $original->fresh()->external_id);
        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
        $this->assertEquals(TransactionStatus::COMPLETED, $booking->transaction->fresh()->status);

        // El pago extra queda registrado y reembolsado.
        $extra = Payment::where('external_id', '888002')->firstOrFail();
        $this->assertSame($original->transaction_id, $extra->transaction_id);
        $this->assertEquals(PaymentStatus::REFUNDED, $extra->payment_status);
        $this->assertDatabaseHas('payment_refunds', [
            'payment_id' => $extra->id,
            'percentage' => 100,
            'status' => PaymentRefund::STATUS_SUCCEEDED,
            'cancelled_by' => BookingCancelledBy::SYSTEM->value,
        ]);

        Notification::assertSentTo($this->client, UserNotification::class, fn ($n) => $n->title === 'Pago duplicado reembolsado'
            && str_contains($n->body, 'Te devolvimos el 100%'));
        Notification::assertNotSentTo($this->owner, UserNotification::class);
        Mail::assertNotSent(BookingRefundNoticeMail::class);
    }

    // Pago de una preference anterior (ya reemplazada) cuando la reserva ya se pagó con otra.
    public function test_pago_de_otra_preference_para_una_reserva_ya_pagada_se_reembolsa_al_100()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-12 15:00'));
        $vigente = $this->agregarPago($booking, PaymentStatus::APPROVED, externalId: '888003', preferenceId: 'pref-nueva');
        $vieja = Payment::create([
            'user_id' => $booking->user_id,
            'transaction_id' => $vigente->transaction_id,
            'currency' => 'ARS',
            'payment_status' => PaymentStatus::FAILED,
            'payment_method' => $vigente->payment_method,
            'amount' => 100,
            'preference_id' => 'pref-vieja',
        ]);

        $outcome = app(MercadoPagoService::class)->processPayment($booking, $vieja, $this->mpPayment('888004'));

        $this->assertSame(MercadoPagoService::PAYMENT_EXTRA_REFUNDED, $outcome);
        $this->assertSame([['888004', null]], $calls->getArrayCopy());
        $this->assertEquals(PaymentStatus::REFUNDED, $vieja->fresh()->payment_status);
        $this->assertSame('888004', $vieja->fresh()->external_id);
        $this->assertEquals(PaymentStatus::APPROVED, $vigente->fresh()->payment_status);
        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
    }

    // Reserva cancelada y ya reembolsada: un pago posterior tampoco la reactiva, se devuelve.
    public function test_pago_nuevo_para_una_reserva_ya_reembolsada_se_devuelve_y_no_reactiva()
    {
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingCancelled::$name, Carbon::parse('2026-12-12 15:00'));
        $pagado = $this->agregarPago($booking, PaymentStatus::REFUNDED, externalId: '888005');

        $outcome = app(MercadoPagoService::class)->processPayment($booking, $pagado, $this->mpPayment('888006'));

        $this->assertSame(MercadoPagoService::PAYMENT_EXTRA_REFUNDED, $outcome);
        $this->assertSame([['888006', null]], $calls->getArrayCopy());
        $this->assertInstanceOf(BookingCancelled::class, $booking->fresh()->state);
    }

    // Si MP rechaza el reembolso del pago extra: se avisa al admin y el pago queda
    // como "reembolso pendiente" (no cuenta como pago aprobado de la reserva).
    public function test_si_falla_el_reembolso_del_pago_duplicado_se_avisa_al_admin()
    {
        $this->fakeRefunds(RefundOutcome::failure('MP caído'));
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-12 15:00'));
        $original = $this->agregarPago($booking, PaymentStatus::APPROVED, externalId: '888007');

        app(MercadoPagoService::class)->processPayment($booking, $original, $this->mpPayment('888008'));

        $extra = Payment::where('external_id', '888008')->firstOrFail();
        $this->assertEquals(PaymentStatus::REFUND_PENDING, $extra->payment_status);
        $this->assertDatabaseHas('payment_refunds', ['payment_id' => $extra->id, 'status' => PaymentRefund::STATUS_FAILED, 'error' => 'MP caído']);

        Mail::assertSent(BookingRefundNoticeMail::class, fn ($mail) => $mail->hasTo($this->admin->email)
            && $mail->duplicatePayment
            && $mail->refundPercentage === 100
            && $mail->refundAmount === 100.0);
        Notification::assertSentTo($this->client, UserNotification::class, fn ($n) => str_contains($n->body, 'lo vamos a procesar a la brevedad'));

        // Una cancelación posterior reembolsa el pago original, no el extra.
        $calls = $this->fakeRefunds();
        Sanctum::actingAs($this->client);
        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk();
        $this->assertSame([['888007', null]], $calls->getArrayCopy());
    }

    public function test_el_mail_de_reembolso_de_pago_duplicado_renderiza_sin_errores()
    {
        $booking = $this->crearReserva(BookingConfirmed::$name);

        $html = (new BookingRefundNoticeMail($booking, 100, 100.0, 'MP caído', duplicatePayment: true))->render();

        $this->assertStringContainsString('pago duplicado', $html);
    }

    // ── createPaymentIntent: no generar otra preference si hay una pendiente vigente ──

    private function fakePreferences(): \ArrayObject
    {
        $calls = new \ArrayObject;

        $this->partialMock(MercadoPagoService::class, function (MockInterface $mock) use ($calls) {
            $mock->shouldReceive('createPreference')->andReturnUsing(function ($booking, string $platform = 'web') use ($calls) {
                $calls[] = $platform;
                $n = count($calls);

                return ['init_point' => "https://mp.test/checkout/{$n}", 'preference_id' => "pref-{$n}"];
            });
        });

        return $calls;
    }

    private function reservaPendiente()
    {
        $booking = $this->crearReserva(BookingPendingPayment::$name, Carbon::parse('2026-12-12 15:00'));
        $booking->transaction()->create([
            'client_id' => $booking->user_id,
            'therapist_id' => $this->therapistUser->id,
            'amount' => 100,
            'currency' => 'ARS',
            'status' => TransactionStatus::PENDING,
            'description' => 'Monto de prueba',
        ]);

        return $booking;
    }

    public function test_iniciar_el_pago_dos_veces_reutiliza_la_preference_pendiente_vigente()
    {
        $calls = $this->fakePreferences();
        $booking = $this->reservaPendiente();
        Sanctum::actingAs($this->client);

        $payload = ['booking_id' => $booking->id, 'payment_method' => 'mercado_pago', 'platform' => 'native'];

        $this->postJson('/api/v1/payments/create-payment-intent', $payload)->assertOk()->assertJsonPath('payment_url', 'https://mp.test/checkout/1');
        $this->postJson('/api/v1/payments/create-payment-intent', $payload)->assertOk()->assertJsonPath('payment_url', 'https://mp.test/checkout/1');

        $this->assertCount(1, $calls);
        $this->assertSame(1, Payment::where('payment_status', PaymentStatus::PENDING)->count());
    }

    public function test_con_otra_plataforma_o_preference_vencida_se_crea_una_nueva()
    {
        $calls = $this->fakePreferences();
        $booking = $this->reservaPendiente();
        Sanctum::actingAs($this->client);

        $this->postJson('/api/v1/payments/create-payment-intent', ['booking_id' => $booking->id, 'payment_method' => 'mercado_pago', 'platform' => 'native'])->assertOk();
        // Las back_urls de web y native son distintas.
        $this->postJson('/api/v1/payments/create-payment-intent', ['booking_id' => $booking->id, 'payment_method' => 'mercado_pago', 'platform' => 'web'])
            ->assertOk()->assertJsonPath('payment_url', 'https://mp.test/checkout/2');

        $this->travel(31)->minutes();
        $this->postJson('/api/v1/payments/create-payment-intent', ['booking_id' => $booking->id, 'payment_method' => 'mercado_pago', 'platform' => 'web'])
            ->assertOk()->assertJsonPath('payment_url', 'https://mp.test/checkout/3');

        $this->assertCount(3, $calls);
    }
}
