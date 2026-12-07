<?php

namespace Tests\Feature\Filament;

use App\Enums\Role;
use App\Filament\Admin\Resources\UserResource\Pages\EditUser;
use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Filament\App\Resources\DisponibilidadResource\Pages\ListDisponibilidad;
use App\Filament\App\Resources\EspecialidadesResource\Pages\ListEspecialidades;
use App\Filament\App\Resources\MasajistasResource\Pages\EditMasajista;
use App\Filament\App\Resources\MasajistasResource\Pages\ListMasajistas;
use App\Filament\Support\ProtegeBorradoConReservas;
use App\Models\Especialidad;
use App\Models\Local;
use App\Models\Subscriptions\Plan;
use App\Models\Subscriptions\Subscription;
use App\Models\Therapists\Availability;
use App\Models\Therapists\Booking;
use App\Models\Therapists\MassageTherapist;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingCompleted;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Models\Therapists\Therapist;
use App\Models\User;
use App\Services\ActiveBookingsGuard;
use Carbon\Carbon;
use Database\Seeders\RoleSeeder;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Borrados que afectan reservas activas futuras:
 * CU012 flujo 5A, CU017 flujos 5A/6B, CU018 flujos 5A/6B, CU019 flujo 7A.
 */
class BorradoConReservasActivasTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Local $local;

    private Therapist $therapist;

    private Especialidad $especialidad;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->owner = User::factory()->create(['must_change_password' => false]);
        $this->owner->assignRole(Role::SPA_OWNER);

        $this->local = Local::create([
            'nombre_local' => 'Spa de Prueba',
            'direccion' => 'Calle Falsa 123',
            'cuit' => '20304050607',
            'telefono' => '1122334455',
            'email' => 'spa@test.com',
            'status' => 'active',
            'slot_duration_minutes' => 60,
            'user_id' => $this->owner->id,
        ]);

        $plan = Plan::create(['name' => 'Básico', 'price' => 1000, 'currency' => 'ARS', 'is_active' => true]);
        Subscription::create([
            'local_id' => $this->local->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        $this->therapist = $this->createTherapist('Masajista Uno');
        $this->especialidad = Especialidad::create(['local_id' => $this->local->id, 'nombre' => 'Descontracturante', 'price' => 100]);

        $this->client = User::factory()->create(['name' => 'Ana', 'last_name' => 'Pérez', 'must_change_password' => false]);
        $this->client->assignRole(Role::CLIENT);
    }

    private function createTherapist(string $nombre): Therapist
    {
        return Therapist::create([
            'type' => 'MassageTherapist',
            'local_id' => $this->local->id,
            'nombre' => $nombre,
            'apellido' => 'Test',
            'activo' => true,
        ]);
    }

    private function createBooking(string $state, Carbon $date, string $startTime = '10:00', ?Therapist $therapist = null, ?User $client = null): Booking
    {
        return Booking::create([
            'therapist_id' => ($therapist ?? $this->therapist)->id,
            'local_id' => $this->local->id,
            'especialidad_id' => $this->especialidad->id,
            'user_id' => ($client ?? $this->client)->id,
            'date' => $date->toDateString(),
            'start_time' => $startTime,
            'end_time' => Carbon::parse($startTime)->addHour()->format('H:i'),
            'price' => 100,
            'state' => $state,
        ]);
    }

    private function proximoLunes(): Carbon
    {
        return now()->next(Carbon::MONDAY);
    }

    private function lunesPasado(): Carbon
    {
        return now()->previous(Carbon::MONDAY);
    }

    private function actingAsOwner(): void
    {
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    private function actingAsAdmin(): void
    {
        $admin = User::factory()->create(['must_change_password' => false]);
        $admin->assignRole(Role::ADMIN);

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    // ── CU012: eliminar usuario (admin) ──────────────────────────────────────

    public function test_cu012_admin_elimina_cliente_sin_reservas()
    {
        $this->actingAsAdmin();

        Livewire::test(ListUsers::class)->callTableAction('delete', $this->client);

        $this->assertModelMissing($this->client);
    }

    // CU012 flujo 5A
    public function test_cu012_admin_no_puede_eliminar_cliente_con_reserva_futura_confirmada()
    {
        $booking = $this->createBooking(BookingConfirmed::class, $this->proximoLunes());
        $this->actingAsAdmin();

        Livewire::test(ListUsers::class)
            ->mountTableAction('delete', $this->client)
            ->assertSee('Hay 1 turno activo futuro afectado.')
            ->assertSee($this->proximoLunes()->format('d/m/Y').' 10:00 · Ana Pérez')
            ->callMountedTableAction()
            ->assertNotified(ProtegeBorradoConReservas::TITULO_BLOQUEO);

        $this->assertModelExists($this->client);
        $this->assertModelExists($booking);
    }

    // CU012 flujo 5A (pantalla de edición)
    public function test_cu012_admin_no_puede_eliminar_cliente_con_reserva_pendiente_de_pago_desde_edicion()
    {
        $this->createBooking(BookingPendingPayment::class, $this->proximoLunes());
        $this->actingAsAdmin();

        Livewire::test(EditUser::class, ['record' => $this->client->getRouteKey()])
            ->callAction(DeleteAction::class)
            ->assertNotified(ProtegeBorradoConReservas::TITULO_BLOQUEO);

        $this->assertModelExists($this->client);
    }

    public function test_cu012_admin_elimina_cliente_con_reservas_pasadas_o_canceladas()
    {
        $this->createBooking(BookingConfirmed::class, $this->lunesPasado());
        $this->createBooking(BookingCancelled::class, $this->proximoLunes());
        $this->actingAsAdmin();

        Livewire::test(ListUsers::class)->callTableAction('delete', $this->client);

        $this->assertModelMissing($this->client);
    }

    public function test_cu012_admin_bulk_no_elimina_si_algun_cliente_tiene_reservas_activas()
    {
        $otroCliente = User::factory()->create(['must_change_password' => false]);
        $otroCliente->assignRole(Role::CLIENT);
        $this->createBooking(BookingConfirmed::class, $this->proximoLunes());
        $this->actingAsAdmin();

        Livewire::test(ListUsers::class)
            ->callTableBulkAction('delete', [$this->client, $otroCliente])
            ->assertNotified(ProtegeBorradoConReservas::TITULO_BLOQUEO);

        $this->assertModelExists($this->client);
        $this->assertModelExists($otroCliente);
    }

    // CU012: un usuario masajista o dueño de local arrastra las reservas de su masajista/local
    public function test_cu012_reservas_afectadas_incluyen_las_del_masajista_y_del_local_del_usuario()
    {
        $therapistUser = User::factory()->create();
        $this->therapist->update(['user_id' => $therapistUser->id]);
        $booking = $this->createBooking(BookingConfirmed::class, $this->proximoLunes());

        $guard = app(ActiveBookingsGuard::class);

        $this->assertEquals([$booking->id], $guard->forUser($therapistUser)->pluck('id')->all());
        $this->assertEquals([$booking->id], $guard->forUser($this->owner)->pluck('id')->all());
        $this->assertTrue($guard->forUser(User::factory()->create())->isEmpty());
    }

    // ── CU017: eliminar masajista ────────────────────────────────────────────

    public function test_cu017_local_elimina_masajista_sin_reservas()
    {
        $this->actingAsOwner();

        Livewire::test(ListMasajistas::class)
            ->callTableAction('delete', MassageTherapist::find($this->therapist->id));

        $this->assertModelMissing($this->therapist);
    }

    // CU017 flujos 5A / 6B
    public function test_cu017_local_no_puede_eliminar_masajista_con_reserva_futura_confirmada()
    {
        $this->createBooking(BookingConfirmed::class, $this->proximoLunes());
        $this->actingAsOwner();

        Livewire::test(ListMasajistas::class)
            ->mountTableAction('delete', MassageTherapist::find($this->therapist->id))
            ->assertSee('Hay 1 turno activo futuro afectado.')
            ->assertSee('Ana Pérez')
            ->callMountedTableAction()
            ->assertNotified(ProtegeBorradoConReservas::TITULO_BLOQUEO);

        $this->assertModelExists($this->therapist);
    }

    // CU017 flujo 5A (pantalla de edición)
    public function test_cu017_local_no_puede_eliminar_masajista_con_reserva_futura_desde_edicion()
    {
        $this->createBooking(BookingConfirmed::class, $this->proximoLunes());
        $this->actingAsOwner();

        Livewire::test(EditMasajista::class, ['record' => $this->therapist->getRouteKey()])
            ->callAction(DeleteAction::class)
            ->assertNotified(ProtegeBorradoConReservas::TITULO_BLOQUEO);

        $this->assertModelExists($this->therapist);
    }

    public function test_cu017_local_elimina_masajista_con_reservas_pasadas_o_canceladas()
    {
        $this->createBooking(BookingCompleted::class, $this->lunesPasado());
        $this->createBooking(BookingCancelled::class, $this->proximoLunes());
        $this->actingAsOwner();

        Livewire::test(ListMasajistas::class)
            ->callTableAction('delete', MassageTherapist::find($this->therapist->id));

        $this->assertModelMissing($this->therapist);
    }

    // CU017 flujo 6B (baja masiva)
    public function test_cu017_bulk_no_elimina_ningun_masajista_si_alguno_tiene_reservas_activas()
    {
        $otro = $this->createTherapist('Masajista Dos');
        $this->createBooking(BookingConfirmed::class, $this->proximoLunes());
        $this->actingAsOwner();

        Livewire::test(ListMasajistas::class)
            ->callTableBulkAction('delete', [$this->therapist->id, $otro->id])
            ->assertNotified(ProtegeBorradoConReservas::TITULO_BLOQUEO);

        $this->assertModelExists($this->therapist);
        $this->assertModelExists($otro);
    }

    public function test_cu017_bulk_elimina_masajistas_sin_reservas_activas()
    {
        $otro = $this->createTherapist('Masajista Dos');
        $this->createBooking(BookingCancelled::class, $this->proximoLunes());
        $this->actingAsOwner();

        Livewire::test(ListMasajistas::class)
            ->callTableBulkAction('delete', [$this->therapist->id, $otro->id]);

        $this->assertModelMissing($this->therapist);
        $this->assertModelMissing($otro);
    }

    // CU017: un turno de hoy cuya hora ya pasó no bloquea; uno más tarde hoy sí.
    public function test_cu017_turnos_de_hoy_se_evaluan_por_hora()
    {
        $this->travelTo(now()->setTime(15, 0));
        $guard = app(ActiveBookingsGuard::class);

        $this->createBooking(BookingConfirmed::class, now(), '10:00');
        $this->assertTrue($guard->forTherapist($this->therapist)->isEmpty());

        $tarde = $this->createBooking(BookingConfirmed::class, now(), '16:00');
        $this->assertEquals([$tarde->id], $guard->forTherapist($this->therapist)->pluck('id')->all());
    }

    // ── CU018: eliminar especialidad ─────────────────────────────────────────

    public function test_cu018_local_elimina_especialidad_sin_reservas()
    {
        $this->actingAsOwner();

        Livewire::test(ListEspecialidades::class)->callTableAction('delete', $this->especialidad);

        $this->assertModelMissing($this->especialidad);
    }

    // CU018 flujos 5A / 6B
    public function test_cu018_local_no_puede_eliminar_especialidad_con_reserva_futura_confirmada()
    {
        $this->createBooking(BookingConfirmed::class, $this->proximoLunes());
        $this->actingAsOwner();

        Livewire::test(ListEspecialidades::class)
            ->mountTableAction('delete', $this->especialidad)
            ->assertSee('Hay 1 turno activo futuro afectado.')
            ->callMountedTableAction()
            ->assertNotified(ProtegeBorradoConReservas::TITULO_BLOQUEO);

        $this->assertModelExists($this->especialidad);
    }

    public function test_cu018_local_elimina_especialidad_con_reservas_pasadas_o_canceladas()
    {
        $this->createBooking(BookingConfirmed::class, $this->lunesPasado());
        $this->createBooking(BookingCancelled::class, $this->proximoLunes());
        $this->actingAsOwner();

        Livewire::test(ListEspecialidades::class)->callTableAction('delete', $this->especialidad);

        $this->assertModelMissing($this->especialidad);
    }

    public function test_cu018_se_mantiene_el_bloqueo_por_especialidad_asignada_a_masajista()
    {
        $this->therapist->especialidades()->attach($this->especialidad->id);
        $this->actingAsOwner();

        Livewire::test(ListEspecialidades::class)
            ->callTableAction('delete', $this->especialidad)
            ->assertNotified('No se puede eliminar');

        $this->assertModelExists($this->especialidad);
    }

    // ── CU019: eliminar franja horaria ───────────────────────────────────────

    private function createFranjaLunes(): Availability
    {
        return Availability::create([
            'therapist_id' => $this->therapist->id,
            'day_of_week' => [1],
            'start_time' => '09:00',
            'end_time' => '13:00',
        ]);
    }

    public function test_cu019_local_elimina_franja_sin_reservas()
    {
        $franja = $this->createFranjaLunes();
        $this->actingAsOwner();

        Livewire::test(ListDisponibilidad::class)->callTableAction('delete', $franja);

        $this->assertModelMissing($franja);
    }

    // CU019 flujo 7A
    public function test_cu019_local_no_puede_eliminar_franja_con_reserva_confirmada_dentro()
    {
        $franja = $this->createFranjaLunes();
        $this->createBooking(BookingConfirmed::class, $this->proximoLunes(), '10:00');
        $this->actingAsOwner();

        Livewire::test(ListDisponibilidad::class)
            ->mountTableAction('delete', $franja)
            ->assertSee('Hay 1 turno activo futuro afectado.')
            ->callMountedTableAction()
            ->assertNotified(ProtegeBorradoConReservas::TITULO_BLOQUEO);

        $this->assertModelExists($franja);
    }

    public function test_cu019_local_elimina_franja_con_reservas_pasadas_canceladas_o_fuera_de_la_franja()
    {
        $franja = $this->createFranjaLunes();
        $this->createBooking(BookingConfirmed::class, $this->lunesPasado(), '10:00');
        $this->createBooking(BookingCancelled::class, $this->proximoLunes(), '10:00');
        // Mismo día pero fuera del horario, y mismo horario pero otro día
        $this->createBooking(BookingConfirmed::class, $this->proximoLunes(), '14:00');
        $this->createBooking(BookingConfirmed::class, $this->proximoLunes()->addDay(), '10:00');
        // Otro masajista, misma fecha y horario
        $this->createBooking(BookingConfirmed::class, $this->proximoLunes(), '10:00', $this->createTherapist('Masajista Dos'));
        $this->actingAsOwner();

        Livewire::test(ListDisponibilidad::class)->callTableAction('delete', $franja);

        $this->assertModelMissing($franja);
    }

    // CU019 flujo 7A (baja masiva)
    public function test_cu019_bulk_no_elimina_franjas_si_alguna_tiene_reservas_activas()
    {
        $franja = $this->createFranjaLunes();
        $otraFranja = Availability::create([
            'therapist_id' => $this->therapist->id,
            'day_of_week' => [3],
            'start_time' => '09:00',
            'end_time' => '13:00',
        ]);
        $this->createBooking(BookingConfirmed::class, $this->proximoLunes(), '12:00');
        $this->actingAsOwner();

        Livewire::test(ListDisponibilidad::class)
            ->callTableBulkAction('delete', [$franja, $otraFranja])
            ->assertNotified(ProtegeBorradoConReservas::TITULO_BLOQUEO);

        $this->assertModelExists($franja);
        $this->assertModelExists($otraFranja);
    }
}
