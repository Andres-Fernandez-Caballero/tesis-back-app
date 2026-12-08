<?php

namespace Tests\Feature\Api;

use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * Fase 4 — hallazgos de la auditoría de seguridad final.
 */
class AuditoriaSeguridadFase4Test extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
    }

    /** C1 (CU003/CU009): el método "fake" no puede confirmar un turno sin pagar. */
    public function test_cliente_no_puede_confirmar_turno_con_metodo_fake(): void
    {
        $booking = $this->reservaConTransaccion(BookingPendingPayment::$name);
        Sanctum::actingAs($this->client);

        $this->postJson('/api/v1/payments/create-payment-intent', [
            'booking_id' => $booking->id,
            'payment_method' => 'fake',
        ])->assertUnprocessable()->assertJsonValidationErrors('payment_method');

        $this->assertInstanceOf(BookingPendingPayment::class, $booking->fresh()->state);
        $this->assertSame(0, \App\Models\Payments\Payment::count());
    }

    public function test_el_metodo_fake_solo_existe_si_se_habilita_explicitamente(): void
    {
        config(['payments.allow_fake' => true]);
        $booking = $this->reservaConTransaccion(BookingPendingPayment::$name);
        Sanctum::actingAs($this->client);

        $this->postJson('/api/v1/payments/create-payment-intent', [
            'booking_id' => $booking->id,
            'payment_method' => 'fake',
        ])->assertSuccessful();

        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
    }

    /** CU009 flujo alternativo: no se puede pagar un turno cancelado (p. ej. por el local, ya reembolsado). */
    public function test_cliente_no_puede_pagar_un_turno_que_no_esta_pendiente_de_pago(): void
    {
        $booking = $this->reservaConTransaccion(\App\Models\Therapists\States\Booking\BookingCancelled::$name);
        Sanctum::actingAs($this->client);

        $this->postJson('/api/v1/payments/create-payment-intent', [
            'booking_id' => $booking->id,
            'payment_method' => 'mercado_pago',
        ])->assertUnprocessable()->assertJsonPath('message', 'Este turno ya no se puede pagar.');
    }

    private function reservaConTransaccion(string $state): Booking
    {
        $booking = $this->crearReserva($state);
        $booking->transaction()->create([
            'client_id' => $this->client->id,
            'therapist_id' => $this->therapistUser->id,
            'amount' => 100,
            'currency' => 'ARS',
            'status' => \App\Enums\TransactionStatus::PENDING,
            'description' => 'Test',
        ]);

        return $booking;
    }
}
