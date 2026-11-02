<?php

namespace Tests\Feature\Api;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Especialidad;
use App\Models\Local;
use App\Models\Payments\Payment;
use App\Models\Setting;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Models\Therapists\Therapist;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BookingRescheduleTest extends TestCase
{
    use RefreshDatabase;

    private Local $local;
    private Therapist $therapist;
    private Especialidad $especialidad;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();

        $this->local = Local::create([
            'nombre_local' => 'Spa de Prueba',
            'direccion' => 'Calle Falsa 123',
            'cuit' => '20304050607',
            'telefono' => '1122334455',
            'email' => 'spa@test.com',
            'status' => 'active',
            'slot_duration_minutes' => 60,
            'user_id' => $owner->id,
        ]);

        $this->therapist = Therapist::create([
            'type' => 'MassageTherapist',
            'local_id' => $this->local->id,
            'nombre' => 'Terapeuta de Prueba',
            'activo' => true,
        ]);

        $this->especialidad = Especialidad::create([
            'local_id' => $this->local->id,
            'nombre' => 'Masajes',
            'price' => 100,
        ]);
    }

    private function createConfirmedPaidBooking(User $client, string $date = '2026-12-10', string $startTime = '10:00', int $rescheduleCount = 0): Booking
    {
        $booking = Booking::create([
            'therapist_id' => $this->therapist->id,
            'local_id' => $this->local->id,
            'especialidad_id' => $this->especialidad->id,
            'user_id' => $client->id,
            'date' => $date,
            'start_time' => $startTime,
            'end_time' => '11:00',
            'price' => 100,
            'state' => BookingConfirmed::$name,
            'reschedule_count' => $rescheduleCount,
        ]);

        $transaction = $booking->transaction()->create([
            'client_id' => $client->id,
            'therapist_id' => $client->id,
            'amount' => 100,
            'currency' => 'ARS',
            'status' => TransactionStatus::COMPLETED,
            'description' => 'Seña de prueba',
        ]);

        Payment::create([
            'user_id' => $client->id,
            'transaction_id' => $transaction->id,
            'currency' => 'ARS',
            'payment_status' => PaymentStatus::APPROVED,
            'payment_method' => PaymentMethod::MERCADO_PAGO,
            'amount' => 100,
            'external_id' => 'mp-test-' . $booking->id,
            'preference_id' => 'pref-test-' . $booking->id,
        ]);

        return $booking->fresh();
    }

    public function test_el_cliente_puede_reprogramar_un_turno_confirmado_y_pago()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        Sanctum::actingAs($client);

        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '14:00',
        ]);

        $response->assertStatus(200);
        // Default del seeder de la tabla settings: máximo 2, usó 1 -> queda 1.
        $response->assertJsonPath('data.remainingReschedules', 1);
        // Expone la fecha original (no la reprogramada) y el tope de 24hs desde esa fecha.
        $response->assertJsonPath('data.originalDate', '2026-12-10');
        $response->assertJsonPath('data.originalStartTime', '10:00');
        $response->assertJsonPath('data.maxRescheduleAt', '2026-12-11T10:00:00+00:00');

        $booking->refresh();
        $this->assertEquals('14:00', $booking->start_time);
        $this->assertEquals(1, $booking->reschedule_count);
        // La fecha/hora original no cambia aunque se reprograme.
        $this->assertEquals('2026-12-10', $booking->original_date);
        $this->assertEquals('10:00', $booking->original_start_time);
    }

    public function test_no_se_puede_reprogramar_un_turno_no_confirmado()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');
        $booking->update(['state' => BookingPendingPayment::$name]);

        Sanctum::actingAs($client);

        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '14:00',
        ]);

        $response->assertStatus(422);
    }

    public function test_no_se_puede_reprogramar_un_turno_sin_pago_aprobado()
    {
        $client = User::factory()->create();
        $booking = Booking::create([
            'therapist_id' => $this->therapist->id,
            'local_id' => $this->local->id,
            'especialidad_id' => $this->especialidad->id,
            'user_id' => $client->id,
            'date' => '2026-12-10',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'price' => 100,
            'state' => BookingConfirmed::$name,
        ]);

        Sanctum::actingAs($client);

        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '14:00',
        ]);

        $response->assertStatus(422);
    }

    public function test_respeta_el_maximo_configurable_de_reprogramaciones()
    {
        Setting::set('booking_max_reschedules', '1');

        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00', rescheduleCount: 1);

        Sanctum::actingAs($client);

        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '14:00',
        ]);

        $response->assertStatus(422);
        $this->assertEquals('10:00', $booking->fresh()->start_time);
    }

    public function test_permite_mas_reprogramaciones_si_se_sube_el_maximo_configurado()
    {
        Setting::set('booking_max_reschedules', '5');

        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00', rescheduleCount: 3);

        Sanctum::actingAs($client);

        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '14:00',
        ]);

        $response->assertStatus(200);
        $this->assertEquals(4, $booking->fresh()->reschedule_count);
    }

    public function test_no_se_puede_reprogramar_mas_de_24hs_despues_de_la_fecha_original()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        Sanctum::actingAs($client);

        // Original: 2026-12-10 10:00. Límite: 2026-12-11 10:00. Esto lo pasa por 1 minuto.
        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-11',
            'start_time' => '10:01',
        ]);

        $response->assertStatus(422);
        $this->assertEquals('10:00', $booking->fresh()->start_time);
    }

    public function test_el_limite_de_24hs_se_mide_desde_la_fecha_original_no_la_reprogramada()
    {
        $client = User::factory()->create();
        // Ya se reprogramó una vez, de 10:00 a 15:00 el mismo día.
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '15:00', rescheduleCount: 1);
        $booking->update(['original_date' => '2026-12-10', 'original_start_time' => '10:00']);

        Sanctum::actingAs($client);

        // Intenta reprogramar a 2026-12-11 11:00: son solo 2hs desde la fecha
        // ACTUAL (15:00), pero 25hs desde la ORIGINAL (10:00) -> debe rechazarse.
        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-11',
            'start_time' => '11:00',
        ]);

        $response->assertStatus(422);
    }

    public function test_no_se_puede_reprogramar_a_un_horario_ocupado_por_otro_turno()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        // Otro turno del mismo terapeuta a las 14:00-15:00.
        Booking::create([
            'therapist_id' => $this->therapist->id,
            'local_id' => $this->local->id,
            'especialidad_id' => $this->especialidad->id,
            'user_id' => User::factory()->create()->id,
            'date' => '2026-12-10',
            'start_time' => '14:00',
            'end_time' => '15:00',
            'price' => 100,
            'state' => BookingConfirmed::$name,
        ]);

        Sanctum::actingAs($client);

        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '14:00',
        ]);

        $response->assertStatus(422);
    }

    public function test_un_cliente_no_puede_reprogramar_el_turno_de_otro()
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($owner, '2026-12-10', '10:00');

        Sanctum::actingAs($intruder);

        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '14:00',
        ]);

        $response->assertStatus(403);
    }

    public function test_requiere_autenticacion()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '14:00',
        ]);

        $response->assertStatus(401);
    }

    public function test_valida_que_date_y_start_time_sean_obligatorios_y_con_formato_correcto()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        Sanctum::actingAs($client);

        // Faltan ambos campos.
        $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date', 'start_time']);

        // Formato inválido.
        $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '10-12-2026',
            'start_time' => '2pm',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date', 'start_time']);

        // Fecha pasada.
        $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2020-01-01',
            'start_time' => '10:00',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date']);
    }

    public function test_reprogramar_exactamente_al_limite_de_24hs_esta_permitido()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        Sanctum::actingAs($client);

        // Original: 2026-12-10 10:00. Límite: 2026-12-11 10:00 exacto -> permitido (no es "más de" 24hs).
        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-11',
            'start_time' => '10:00',
        ]);

        $response->assertStatus(200);
        $this->assertEquals('2026-12-11', $booking->fresh()->date);
    }
}
