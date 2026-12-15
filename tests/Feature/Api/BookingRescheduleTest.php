<?php

namespace Tests\Feature\Api;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\TransactionStatus;
use App\Mail\BookingRefundNoticeMail;
use App\Models\Especialidad;
use App\Models\Local;
use App\Models\Payments\Payment;
use App\Models\Setting;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Models\Therapists\Therapist;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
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

        // Reloj fijo: los turnos de prueba son el 2026-12-10 10:00, así que
        // "ahora" queda 48 hs antes (R4 exige 24 hs o más de anticipación).
        $this->travelTo('2026-12-08 10:00:00');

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
        // M4: el masajista atiende todo el día (la reprogramación valida la disponibilidad).
        \App\Models\Therapists\Availability::create(['therapist_id' => $this->therapist->id, 'day_of_week' => [1, 2, 3, 4, 5, 6, 7], 'start_time' => '00:00', 'end_time' => '23:59']);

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
            'external_id' => 'mp-test-'.$booking->id,
            'preference_id' => 'pref-test-'.$booking->id,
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
        // R4: default de la tabla settings = 1 reprogramación; usó 1 -> queda 0
        // y la app ya no ofrece volver a reprogramar.
        $response->assertJsonPath('data.remainingReschedules', 0);
        $response->assertJsonPath('data.canReschedule', false);
        $response->assertJsonPath('data.rescheduleBlockedReason', 'sin_reprogramaciones');
        // Expone la fecha original (no la reprogramada) y el tope de 14 días desde esa fecha.
        $response->assertJsonPath('data.originalDate', '2026-12-10');
        $response->assertJsonPath('data.originalStartTime', '10:00:00'); // HH:MM:SS, igual que MySQL
        $response->assertJsonPath('data.maxRescheduleAt', '2026-12-24T10:00:00-03:00');

        $booking->refresh();
        $this->assertEquals('14:00:00', $booking->start_time);
        $this->assertEquals(1, $booking->reschedule_count);
        // La fecha/hora original no cambia aunque se reprograme.
        $this->assertEquals('2026-12-10', $booking->original_date);
        $this->assertEquals('10:00:00', $booking->original_start_time);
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
        $response->assertJsonPath('reason', 'estado');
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

    /**
     * CU003 / R4, flujo alternativo: el cliente ya usó su única reprogramación
     * (default del sistema = 1) -> 422 con mensaje claro.
     */
    public function test_cliente_no_puede_reprogramar_por_segunda_vez_con_el_maximo_por_defecto()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        Sanctum::actingAs($client);

        $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '14:00',
        ])->assertStatus(200);

        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '16:00',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Ya usaste tu reprogramación para este turno.');
        $response->assertJsonPath('reason', 'sin_reprogramaciones');
        $booking->refresh();
        $this->assertEquals('14:00:00', $booking->start_time);
        $this->assertEquals(1, $booking->reschedule_count);
    }

    public function test_el_maximo_por_defecto_de_reprogramaciones_es_uno()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        $this->assertEquals('1', Setting::get('booking_max_reschedules'));
        $this->assertEquals(1, $booking->maxReschedules());
        $this->assertEquals(1, $booking->remainingReschedules());
    }

    public function test_respeta_el_maximo_configurable_de_reprogramaciones()
    {
        Setting::set('booking_max_reschedules', '2');

        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00', rescheduleCount: 2);

        Sanctum::actingAs($client);

        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '14:00',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('reason', 'sin_reprogramaciones');
        $this->assertEquals('10:00:00', $booking->fresh()->start_time);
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

    /** R4 (cambio del 12/12/2026): la nueva fecha puede quedar hasta 14 días después de la original. */
    public function test_no_se_puede_reprogramar_mas_de_14_dias_despues_de_la_fecha_original()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        Sanctum::actingAs($client);

        // Original: 2026-12-10 10:00. Límite: 2026-12-24 10:00. Esto lo pasa por 1 minuto.
        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-24',
            'start_time' => '10:01',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'La nueva fecha no puede ser más de 14 días posterior a la fecha original del turno.');
        $this->assertEquals('10:00:00', $booking->fresh()->start_time);
    }

    public function test_el_limite_de_14_dias_se_mide_desde_la_fecha_original_no_la_reprogramada()
    {
        // Se habilitan 2 reprogramaciones para que el 422 venga del tope de
        // +14 días desde la original y no de haber agotado la única reprogramación.
        Setting::set('booking_max_reschedules', '2');

        $client = User::factory()->create();
        // Ya se reprogramó una vez, del 10/12 al 20/12.
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-20', '10:00', rescheduleCount: 1);
        $booking->update(['original_date' => '2026-12-10', 'original_start_time' => '10:00']);

        Sanctum::actingAs($client);

        // Intenta reprogramar al 25/12: son 5 días desde la fecha ACTUAL,
        // pero 15 desde la ORIGINAL -> debe rechazarse.
        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-25',
            'start_time' => '10:00',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'La nueva fecha no puede ser más de 14 días posterior a la fecha original del turno.');
        $this->assertEquals('2026-12-20', $booking->fresh()->date);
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

    public function test_reprogramar_exactamente_al_limite_de_14_dias_esta_permitido()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        Sanctum::actingAs($client);

        // Original: 2026-12-10 10:00. Límite: 2026-12-24 10:00 exacto -> permitido (no es "más de" 14 días).
        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-24',
            'start_time' => '10:00',
        ]);

        $response->assertStatus(200);
        $this->assertEquals('2026-12-24', $booking->fresh()->date);
    }

    // ──────────────────────────────────────────────────────────────────────
    // R4 (cambio del 14/12/2026): se puede reprogramar solo hasta 12 horas
    // antes de que empiece el turno (CU025). Al llegar a las 12 horas ya no.
    // ──────────────────────────────────────────────────────────────────────

    /** CU025 / R4, flujo principal: faltan 48 hs -> se reprograma. */
    public function test_cliente_puede_reprogramar_con_48hs_de_anticipacion()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        Sanctum::actingAs($client);

        $this->getJson('/api/v1/bookings/client')
            ->assertJsonPath('data.0.canReschedule', true)
            ->assertJsonPath('data.0.rescheduleBlockedReason', null)
            ->assertJsonPath('data.0.rescheduleDeadlineAt', '2026-12-09T22:00:00-03:00');

        $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '15:00',
        ])->assertStatus(200);

        $this->assertEquals('15:00:00', $booking->fresh()->start_time);
    }

    /** CU025 / R4: faltando 13 hs (menos de 24 hs pero más de 12) todavía se puede. */
    public function test_cliente_puede_reprogramar_faltando_13_horas()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        $this->travelTo('2026-12-09 21:00:00');
        Sanctum::actingAs($client);

        $this->getJson('/api/v1/bookings/client')
            ->assertJsonPath('data.0.canReschedule', true);

        $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-10',
            'start_time' => '15:00',
        ])->assertStatus(200);

        $this->assertEquals('15:00:00', $booking->fresh()->start_time);
    }

    /** CU025 / R4, borde: faltando 12 horas y 1 minuto todavía se puede. */
    public function test_cliente_puede_reprogramar_un_minuto_antes_del_limite_de_12_horas()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        $this->travelTo('2026-12-09 21:59:00');

        $this->assertTrue($booking->fresh()->canBeRescheduled());
    }

    /** CU025 / R4, flujo alternativo: al llegar a las 12 horas previas -> 422 con mensaje claro. */
    public function test_cliente_no_puede_reprogramar_al_llegar_a_las_12_horas_previas()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        $this->travelTo('2026-12-09 22:00:00');
        Sanctum::actingAs($client);

        $this->getJson('/api/v1/bookings/client')
            ->assertJsonPath('data.0.canReschedule', false)
            ->assertJsonPath('data.0.rescheduleBlockedReason', 'menos_de_12_horas');

        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-11',
            'start_time' => '15:00',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Solo podés reprogramar el turno hasta 12 horas antes de que empiece.');
        $response->assertJsonPath('reason', 'menos_de_12_horas');
        $this->assertEquals('2026-12-10', $booking->fresh()->date);
        $this->assertEquals(0, $booking->fresh()->reschedule_count);
    }

    /** CU025 / R4, flujo alternativo: faltando 1 hora ya no se puede. */
    public function test_cliente_no_puede_reprogramar_faltando_1_hora()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        $this->travelTo('2026-12-10 09:00:00');

        $this->assertEquals('menos_de_12_horas', $booking->fresh()->rescheduleBlockedReason());
    }

    /** CU025 / R4, flujo alternativo: con el turno ya empezado tampoco se puede. */
    public function test_cliente_no_puede_reprogramar_un_turno_ya_empezado()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        $this->travelTo('2026-12-10 10:10:00');

        $this->assertEquals('menos_de_12_horas', $booking->fresh()->rescheduleBlockedReason());
    }

    /** CU025 / R4: un turno ya finalizado no se reprograma (falla por estado). */
    public function test_no_se_puede_reprogramar_un_turno_finalizado()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');
        $booking->update(['state' => \App\Models\Therapists\States\Booking\BookingCompleted::$name]);

        $this->assertEquals('estado', $booking->fresh()->rescheduleBlockedReason());
    }

    /** CU003: la nueva fecha/hora no puede quedar en el pasado. */
    public function test_cliente_no_puede_reprogramar_a_un_horario_que_ya_paso()
    {
        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        Sanctum::actingAs($client);

        // Ahora: 2026-12-08 10:00. "Hoy a las 08:00" pasa la validación de
        // fecha (after_or_equal:today) pero ya es pasado.
        $response = $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-08',
            'start_time' => '08:00',
        ]);

        $response->assertStatus(422);
        $this->assertEquals('2026-12-10', $booking->fresh()->date);
    }

    /**
     * CU007 + R3/R4 (cambio del 12/12/2026): si el cliente cancela un turno que
     * ya reprogramó, se reembolsa el 50% aunque falten 24 hs o más. Así,
     * reprogramar a último momento y después cancelar no da el 100%.
     */
    public function test_cancelar_un_turno_reprogramado_con_mas_de_24hs_reembolsa_el_50_por_ciento()
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole(Role::ADMIN);
        Mail::fake();

        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        Sanctum::actingAs($client);

        $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-11',
            'start_time' => '09:00',
        ])->assertStatus(200);

        // Faltan 47 hs para la nueva fecha: sin reprogramar sería 100%
        $this->getJson('/api/v1/bookings/client')->assertJsonPath('data.0.cancellationRefundPercentage', 50);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")->assertStatus(200);

        Mail::assertSent(BookingRefundNoticeMail::class, fn ($mail) => $mail->refundPercentage === 50);
    }

    /** CU007 + R3/R4: reprogramar sobre el límite (faltando 13 hs) y después cancelar reembolsa el 50%. */
    public function test_reprogramar_a_ultimo_momento_y_cancelar_reembolsa_el_50_por_ciento()
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole(Role::ADMIN);
        Mail::fake();

        $client = User::factory()->create();
        $booking = $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        $this->travelTo('2026-12-09 21:00:00');
        Sanctum::actingAs($client);

        $this->postJson("/api/v1/bookings/{$booking->id}/reschedule", [
            'date' => '2026-12-11',
            'start_time' => '09:00',
        ])->assertStatus(200);

        $this->postJson("/api/v1/bookings/{$booking->id}/cancel")->assertStatus(200);

        Mail::assertSent(BookingRefundNoticeMail::class, fn ($mail) => $mail->refundPercentage === 50);
    }

    /** CU007 + R2: un turno sin reprogramar sigue reembolsando el 100% con 24 hs o más. */
    public function test_un_turno_sin_reprogramar_expone_el_100_por_ciento_con_24hs_o_mas()
    {
        $client = User::factory()->create();
        $this->createConfirmedPaidBooking($client, '2026-12-10', '10:00');

        Sanctum::actingAs($client);

        $this->getJson('/api/v1/bookings/client')->assertJsonPath('data.0.cancellationRefundPercentage', 100);
    }
}
