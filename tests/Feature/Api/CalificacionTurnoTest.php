<?php

namespace Tests\Feature\Api;

use App\Enums\BookingReviewStatus;
use App\Models\Especialidad;
use App\Models\Local;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingCompleted;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\Therapist;
use App\Models\User;
use App\Notifications\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * CU010 (Calificación): el cliente puede calificar un turno finalizado una sola
 * vez y solo dentro de las 48 hs posteriores a la finalización. Flujo 4A: al
 * vencer el plazo sin calificación, el turno queda "no calificado".
 */
class CalificacionTurnoTest extends TestCase
{
    use RefreshDatabase;

    private Local $local;

    private Therapist $therapist;

    private Especialidad $especialidad;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->travelTo('2026-12-10 11:00:00');

        $owner = User::factory()->create();
        $this->client = User::factory()->create();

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

    /** Crea un turno confirmado y lo finaliza "ahora" (como desde Filament). */
    private function finalizarTurno(?User $client = null): Booking
    {
        $booking = Booking::create([
            'therapist_id' => $this->therapist->id,
            'local_id' => $this->local->id,
            'especialidad_id' => $this->especialidad->id,
            'user_id' => ($client ?? $this->client)->id,
            'date' => '2026-12-10',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'price' => 100,
            'state' => BookingConfirmed::$name,
        ]);

        $booking->state->transitionTo(BookingCompleted::class);

        return $booking->fresh();
    }

    private function calificar(Booking $booking)
    {
        Sanctum::actingAs($this->client);

        return $this->postJson("/api/v1/bookings/{$booking->id}/review", [
            'local_score' => 5,
            'therapist_score' => 4,
            'comment' => 'Excelente',
        ]);
    }

    public function test_al_finalizar_el_turno_se_registra_el_momento_y_queda_pendiente_de_calificar()
    {
        $booking = $this->finalizarTurno();

        $this->assertEquals('2026-12-10 11:00:00', $booking->completed_at->format('Y-m-d H:i:s'));
        $this->assertSame(BookingReviewStatus::PENDING, $booking->review_status);
        $this->assertEquals('2026-12-12 11:00:00', $booking->reviewDeadline()->format('Y-m-d H:i:s'));
    }

    public function test_cliente_puede_calificar_dentro_de_las_48_hs()
    {
        $booking = $this->finalizarTurno();
        $this->travelTo('2026-12-11 09:00:00');

        $this->calificar($booking)->assertStatus(201);

        $this->assertDatabaseHas('reviews', ['booking_id' => $booking->id, 'local_score' => 5]);
        $this->assertSame(BookingReviewStatus::RATED, $booking->fresh()->review_status);
    }

    public function test_cliente_puede_calificar_a_las_48_hs_exactas()
    {
        $booking = $this->finalizarTurno();
        $this->travelTo('2026-12-12 11:00:00');

        $this->calificar($booking)->assertStatus(201);
    }

    public function test_cliente_no_puede_calificar_pasadas_las_48_hs()
    {
        // CU010: fuera de la ventana de 48 hs → 422.
        $booking = $this->finalizarTurno();
        $this->travelTo('2026-12-12 11:00:01');

        $this->calificar($booking)
            ->assertStatus(422)
            ->assertJsonPath('message', 'El plazo para calificar este turno venció (48 hs).');

        $this->assertDatabaseMissing('reviews', ['booking_id' => $booking->id]);
    }

    public function test_turno_historico_sin_completed_at_usa_fecha_y_hora_de_fin()
    {
        // Turnos finalizados antes de registrar completed_at: el plazo corre
        // desde la fecha + hora de fin del turno.
        $booking = $this->finalizarTurno();
        $booking->forceFill(['completed_at' => null])->save();

        $this->assertEquals('2026-12-12 11:00:00', $booking->fresh()->reviewDeadline()->format('Y-m-d H:i:s'));

        $this->travelTo('2026-12-12 11:00:01');
        $this->calificar($booking)->assertStatus(422);
    }

    public function test_cliente_no_puede_calificar_dos_veces_el_mismo_turno()
    {
        $booking = $this->finalizarTurno();

        $this->calificar($booking)->assertStatus(201);
        $this->calificar($booking)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Este turno ya fue calificado.');
    }

    public function test_comando_marca_no_calificado_solo_los_turnos_vencidos_sin_resena()
    {
        // CU010 flujo 4A.
        $vencido = $this->finalizarTurno();

        $calificado = $this->finalizarTurno();
        $this->calificar($calificado)->assertStatus(201);

        $this->travelTo('2026-12-11 12:00:00');
        $reciente = $this->finalizarTurno(); // finalizado hace menos de 48 hs al correr el comando

        $confirmado = Booking::create([
            'therapist_id' => $this->therapist->id,
            'local_id' => $this->local->id,
            'especialidad_id' => $this->especialidad->id,
            'user_id' => $this->client->id,
            'date' => '2026-12-10',
            'start_time' => '12:00',
            'end_time' => '13:00',
            'price' => 100,
            'state' => BookingConfirmed::$name,
        ]);

        $this->travelTo('2026-12-12 12:00:00');
        $this->artisan('bookings:mark-not-rated')->assertSuccessful();

        $this->assertSame(BookingReviewStatus::NOT_RATED, $vencido->fresh()->review_status);
        $this->assertSame(BookingReviewStatus::RATED, $calificado->fresh()->review_status);
        $this->assertSame(BookingReviewStatus::PENDING, $reciente->fresh()->review_status);
        $this->assertNull($confirmado->fresh()->review_status);
    }

    public function test_comando_no_marca_a_las_48_hs_exactas()
    {
        $booking = $this->finalizarTurno();
        $this->travelTo('2026-12-12 11:00:00');

        $this->artisan('bookings:mark-not-rated')->assertSuccessful();

        $this->assertSame(BookingReviewStatus::PENDING, $booking->fresh()->review_status);
    }

    public function test_comando_es_idempotente()
    {
        $booking = $this->finalizarTurno();
        $this->travelTo('2026-12-13 12:00:00');

        $this->artisan('bookings:mark-not-rated')->assertSuccessful();
        $updatedAt = $booking->fresh()->updated_at;

        $this->travelTo('2026-12-13 13:00:00');
        $this->artisan('bookings:mark-not-rated')
            ->expectsOutputToContain('Turnos marcados como no calificados: 0')
            ->assertSuccessful();

        $fresh = $booking->fresh();
        $this->assertSame(BookingReviewStatus::NOT_RATED, $fresh->review_status);
        $this->assertEquals($updatedAt, $fresh->updated_at);
        $this->assertSame(1, Booking::where('review_status', BookingReviewStatus::NOT_RATED->value)->count());
    }

    public function test_comando_envia_recordatorio_a_las_24_hs_una_sola_vez()
    {
        $booking = $this->finalizarTurno();

        $this->travelTo('2026-12-11 10:59:00');
        $this->artisan('bookings:mark-not-rated')->assertSuccessful();
        Notification::assertNothingSent();

        $this->travelTo('2026-12-11 11:00:00');
        $this->artisan('bookings:mark-not-rated')->assertSuccessful();
        $this->artisan('bookings:mark-not-rated')->assertSuccessful();

        Notification::assertSentToTimes($this->client, UserNotification::class, 1);
        Notification::assertSentTo(
            $this->client,
            UserNotification::class,
            fn (UserNotification $n) => $n->title === 'Te quedan 24 hs para calificar tu masaje'
                && $n->data === ['screen' => 'review', 'bookingId' => $booking->id],
        );
        $this->assertNotNull($booking->fresh()->review_reminder_sent_at);
    }

    public function test_no_se_envia_recordatorio_si_ya_califico()
    {
        $booking = $this->finalizarTurno();
        $this->calificar($booking)->assertStatus(201);

        $this->travelTo('2026-12-11 12:00:00');
        $this->artisan('bookings:mark-not-rated')->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_el_resource_expone_can_review_plazo_y_estado()
    {
        $booking = $this->finalizarTurno();
        Sanctum::actingAs($this->client);

        $this->getJson('/api/v1/bookings/client')
            ->assertOk()
            ->assertJsonPath('data.0.id', $booking->id)
            ->assertJsonPath('data.0.canReview', true)
            ->assertJsonPath('data.0.reviewDeadlineAt', '2026-12-12T11:00:00-03:00')
            ->assertJsonPath('data.0.reviewStatus', 'pending');

        // Vencido aunque el comando todavía no haya corrido: se calcula en tiempo real.
        $this->travelTo('2026-12-12 11:00:01');
        $this->getJson('/api/v1/bookings/client')
            ->assertJsonPath('data.0.canReview', false)
            ->assertJsonPath('data.0.reviewStatus', 'not_rated');
    }

    public function test_el_resource_indica_que_no_se_puede_calificar_un_turno_ya_calificado_o_no_finalizado()
    {
        $booking = $this->finalizarTurno();
        $this->calificar($booking)->assertStatus(201);

        $this->getJson('/api/v1/bookings/client')
            ->assertJsonPath('data.0.canReview', false)
            ->assertJsonPath('data.0.reviewStatus', 'rated');

        $booking->review()->delete();
        $booking->forceFill(['state' => BookingConfirmed::$name, 'review_status' => null, 'completed_at' => null])->save();

        $this->getJson('/api/v1/bookings/client')
            ->assertJsonPath('data.0.canReview', false)
            ->assertJsonPath('data.0.reviewDeadlineAt', null)
            ->assertJsonPath('data.0.reviewStatus', null);
    }
}
