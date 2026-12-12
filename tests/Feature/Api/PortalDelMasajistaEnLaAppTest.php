<?php

namespace Tests\Feature\Api;

use App\Enums\LocalStatus;
use App\Enums\Role;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingCompleted;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\Therapist;
use App\Models\User;
use App\Notifications\UserNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * El masajista puede hacer desde la app lo mismo que en el portal /app, ni más ni menos:
 * - Mis turnos / Mi calendario: ver sus turnos, buscar y filtrar, finalizar (CU010) y cancelar (CU014, R1).
 * - Mi perfil: cambiar la foto y la contraseña.
 * - Contraseña temporal (CU024): la tiene que cambiar antes de usar lo demás.
 * - Local suspendido: no puede gestionar turnos.
 * - Campanita: ver, marcar como leídos y borrar avisos.
 */
class PortalDelMasajistaEnLaAppTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        Sanctum::actingAs($this->therapistUser);
    }

    private function otroMasajista(): Therapist
    {
        $user = User::factory()->create(['must_change_password' => false]);
        $user->assignRole(Role::MASSAGE_THERAPIST);

        return Therapist::create(['type' => 'MassageTherapist', 'local_id' => $this->local->id, 'user_id' => $user->id, 'nombre' => 'Otro', 'activo' => true]);
    }

    // ── Acceso ───────────────────────────────────────────────────────────────

    public function test_solo_los_masajistas_usan_estas_rutas(): void
    {
        Sanctum::actingAs($this->client);
        $this->getJson('/api/v1/therapist/bookings')->assertForbidden();

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/therapist/bookings')->assertForbidden();
    }

    public function test_el_perfil_devuelve_los_datos_del_masajista(): void
    {
        $this->getJson('/api/v1/therapist/me')
            ->assertOk()
            ->assertJsonPath('data.nombre', 'Masajista')
            ->assertJsonPath('data.apellido', 'De Prueba')
            ->assertJsonPath('data.localNombre', 'Spa de Prueba')
            ->assertJsonPath('data.mustChangePassword', false)
            ->assertJsonPath('data.localSuspendido', false);
    }

    /** CU024: con la contraseña temporal solo puede cambiarla (y ver su perfil). */
    public function test_con_la_contrasena_temporal_no_puede_gestionar_turnos(): void
    {
        $this->therapistUser->update(['must_change_password' => true]);

        $this->getJson('/api/v1/therapist/me')->assertOk()->assertJsonPath('data.mustChangePassword', true);
        $this->getJson('/api/v1/therapist/bookings')
            ->assertForbidden()
            ->assertJsonPath('reason', 'cambio_de_contrasena');
    }

    /** Local suspendido: igual que en el portal, no gestiona turnos. */
    public function test_con_el_local_suspendido_no_puede_gestionar_turnos(): void
    {
        $this->local->update(['status' => LocalStatus::SUSPENDED]);

        $this->getJson('/api/v1/therapist/me')->assertOk()->assertJsonPath('data.localSuspendido', true);
        $this->getJson('/api/v1/therapist/bookings')
            ->assertForbidden()
            ->assertJsonPath('reason', 'local_suspendido');
    }

    // ── Mis turnos ───────────────────────────────────────────────────────────

    public function test_lista_solo_sus_turnos_con_los_datos_del_portal(): void
    {
        $mio = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-12 15:00'), 25000);
        $this->agregarPago($mio);

        $ajeno = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-12 16:00'));
        $ajeno->update(['therapist_id' => $this->otroMasajista()->id]);

        $this->getJson('/api/v1/therapist/bookings')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mio->id)
            ->assertJsonPath('data.0.clientName', 'Ana Pérez')
            ->assertJsonPath('data.0.date', '2026-12-12')
            ->assertJsonPath('data.0.startTime', '15:00')
            ->assertJsonPath('data.0.endTime', '16:00')
            ->assertJsonPath('data.0.especialidad', 'Descontracturante')
            ->assertJsonPath('data.0.price', 25000)
            ->assertJsonPath('data.0.paid', true)
            ->assertJsonPath('data.0.state.name', 'confirmed')
            ->assertJsonPath('data.0.state.label', 'Confirmado')
            ->assertJsonPath('data.0.canComplete', false)
            ->assertJsonPath('data.0.canCancel', true);
    }

    public function test_filtra_por_estado_busca_por_cliente_y_ordena_por_fecha_descendente(): void
    {
        $viejo = $this->crearReserva(BookingCompleted::$name, Carbon::parse('2026-12-01 10:00'));
        $nuevo = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-15 10:00'));

        $this->getJson('/api/v1/therapist/bookings')
            ->assertJsonPath('data.0.id', $nuevo->id)
            ->assertJsonPath('data.1.id', $viejo->id);

        $this->getJson('/api/v1/therapist/bookings?state=completed')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $viejo->id);

        $this->getJson('/api/v1/therapist/bookings?search=pérez')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/therapist/bookings?search=gonzalez')->assertJsonCount(0, 'data');
    }

    /** Mi calendario: los turnos de un rango de fechas. */
    public function test_filtra_por_rango_de_fechas_para_el_calendario(): void
    {
        $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-11-30 10:00'));
        $diciembre = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-20 10:00'));

        $this->getJson('/api/v1/therapist/bookings?from=2026-12-01&to=2026-12-31')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $diciembre->id);
    }

    // ── Finalizar (CU010) ────────────────────────────────────────────────────

    public function test_finaliza_un_turno_que_ya_empezo_y_avisa_al_cliente(): void
    {
        Notification::fake();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-10 09:30'));

        $this->getJson('/api/v1/therapist/bookings')->assertJsonPath('data.0.canComplete', true);

        $this->postJson("/api/v1/therapist/bookings/{$booking->id}/complete")
            ->assertOk()
            ->assertJsonPath('message', 'Turno finalizado')
            ->assertJsonPath('data.state.name', 'completed');

        $this->assertInstanceOf(BookingCompleted::class, $booking->fresh()->state);
        Notification::assertSentTo($this->client, UserNotification::class, fn (UserNotification $n) => $n->title === '¡Turno finalizado! ⭐'
            && $n->data === ['screen' => 'review', 'bookingId' => $booking->id]);
    }

    public function test_no_finaliza_un_turno_que_todavia_no_empezo(): void
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-10 11:00'));

        $this->postJson("/api/v1/therapist/bookings/{$booking->id}/complete")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Solo se puede finalizar un turno que ya empezó');

        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
    }

    public function test_no_puede_tocar_turnos_de_otro_masajista(): void
    {
        $ajeno = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-10 09:00'));
        $ajeno->update(['therapist_id' => $this->otroMasajista()->id]);

        $this->postJson("/api/v1/therapist/bookings/{$ajeno->id}/complete")->assertNotFound();
        $this->postJson("/api/v1/therapist/bookings/{$ajeno->id}/cancel", ['reason' => 'Motivo suficientemente largo'])->assertNotFound();
    }

    // ── Cancelar (CU014, R1) ─────────────────────────────────────────────────

    public function test_cancela_con_motivo_y_reembolsa_el_100_por_ciento(): void
    {
        Notification::fake();
        $calls = $this->fakeRefunds();
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-12 10:00'));
        $this->agregarPago($booking, externalId: '777001');

        $this->postJson("/api/v1/therapist/bookings/{$booking->id}/cancel", ['reason' => 'Tengo un problema de salud'])
            ->assertOk()
            ->assertJsonPath('message', 'Turno cancelado y reembolso emitido')
            ->assertJsonPath('data.state.name', 'cancelled');

        $booking->refresh();
        $this->assertInstanceOf(BookingCancelled::class, $booking->state);
        $this->assertSame('therapist', $booking->cancelled_by->value);
        $this->assertSame('Tengo un problema de salud', $booking->cancellation_reason);
        $this->assertSame([['777001', null]], $calls->getArrayCopy());
    }

    public function test_el_motivo_es_obligatorio_y_tiene_entre_10_y_500_caracteres(): void
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-12 10:00'));

        $this->postJson("/api/v1/therapist/bookings/{$booking->id}/cancel", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/therapist/bookings/{$booking->id}/cancel", ['reason' => 'corto'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/therapist/bookings/{$booking->id}/cancel", ['reason' => str_repeat('a', 501)])->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
    }

    /** CU007: un turno que ya empezó no se cancela (se finaliza). */
    public function test_no_cancela_un_turno_que_ya_empezo(): void
    {
        $booking = $this->crearReserva(BookingConfirmed::$name, Carbon::parse('2026-12-10 09:30'));

        $this->getJson('/api/v1/therapist/bookings')->assertJsonPath('data.0.canCancel', false);
        $this->postJson("/api/v1/therapist/bookings/{$booking->id}/cancel", ['reason' => 'Motivo suficientemente largo'])->assertStatus(422);

        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
    }

    // ── Mi perfil ────────────────────────────────────────────────────────────

    public function test_cambia_la_foto_que_ven_los_clientes(): void
    {
        Storage::fake('public');

        $this->post('/api/v1/therapist/photo', ['photo' => UploadedFile::fake()->image('yo.jpg', 600, 600)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('message', 'Foto actualizada correctamente');

        $foto = $this->therapist->fresh()->foto_url;
        $this->assertStringStartsWith('therapists/photos/', $foto);
        Storage::disk('public')->assertExists($foto);
    }

    public function test_la_foto_tiene_que_ser_una_imagen_de_hasta_2_mb(): void
    {
        Storage::fake('public');

        $this->post('/api/v1/therapist/photo', ['photo' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->post('/api/v1/therapist/photo', ['photo' => UploadedFile::fake()->image('grande.jpg')->size(3000)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('photo');
    }

    public function test_cambia_la_contrasena_con_la_actual(): void
    {
        $this->therapistUser->update(['password' => Hash::make('actual-123')]);

        $this->postJson('/api/v1/therapist/password', ['current_password' => 'otra-cosa', 'password' => 'nueva-1234', 'password_confirmation' => 'nueva-1234'])
            ->assertStatus(422)->assertJsonPath('message', 'La contraseña actual es incorrecta');
        $this->postJson('/api/v1/therapist/password', ['current_password' => 'actual-123', 'password' => 'corta', 'password_confirmation' => 'corta'])
            ->assertStatus(422)->assertJsonValidationErrors('password');

        $this->postJson('/api/v1/therapist/password', ['current_password' => 'actual-123', 'password' => 'nueva-1234', 'password_confirmation' => 'nueva-1234'])
            ->assertOk()->assertJsonPath('message', 'Contraseña actualizada correctamente');

        $this->assertTrue(Hash::check('nueva-1234', $this->therapistUser->fresh()->password));
    }

    /** CU024: al cambiar la contraseña temporal se libera el resto de la app. */
    public function test_cambiar_la_contrasena_temporal_libera_la_app(): void
    {
        $this->therapistUser->update(['password' => Hash::make('temporal-1'), 'must_change_password' => true]);

        $this->postJson('/api/v1/therapist/password', ['current_password' => 'temporal-1', 'password' => 'temporal-1', 'password_confirmation' => 'temporal-1'])
            ->assertStatus(422)->assertJsonValidationErrors('password');

        $this->postJson('/api/v1/therapist/password', ['current_password' => 'temporal-1', 'password' => 'mia-12345', 'password_confirmation' => 'mia-12345'])
            ->assertOk();

        $this->assertFalse($this->therapistUser->fresh()->must_change_password);
        $this->getJson('/api/v1/therapist/bookings')->assertOk();
    }

    // ── Campanita ────────────────────────────────────────────────────────────

    public function test_borra_un_aviso_y_todos_los_avisos(): void
    {
        $this->therapistUser->notify(new UserNotification(title: 'Uno', body: 'a'));
        $this->therapistUser->notify(new UserNotification(title: 'Dos', body: 'b'));
        $this->client->notify(new UserNotification(title: 'Del cliente', body: 'c'));
        $id = $this->therapistUser->notifications()->first()->id;

        $this->deleteJson("/api/v1/notifications/{$id}")->assertOk();
        $this->assertSame(1, $this->therapistUser->notifications()->count());

        $this->deleteJson('/api/v1/notifications')->assertOk();
        $this->assertSame(0, $this->therapistUser->notifications()->count());
        $this->assertSame(1, $this->client->notifications()->count());
    }
}
