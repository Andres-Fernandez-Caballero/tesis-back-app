<?php

namespace Tests\Feature\Api;

use App\Enums\Role;
use App\Filament\App\Widgets\CalendarioLocalWidget;
use App\Filament\App\Widgets\MiCalendarioWidget;
use App\Models\Especialidad;
use App\Models\Local;
use App\Models\Subscriptions\Plan;
use App\Models\Subscriptions\Subscription;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\Therapist;
use App\Models\User;
use App\Models\Users\States\BannedUserState;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Fase 2: hallazgos de la auditoría de seguridad (ver PLAN.md).
 */
class AuditoriaSeguridadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function local(string $email = 'spa@test.com', string $cuit = '20304050607'): Local
    {
        $owner = User::factory()->create()->assignRole(Role::SPA_OWNER);
        $local = Local::create([
            'nombre_local' => 'Spa ' . $email, 'direccion' => 'Calle 123', 'cuit' => $cuit,
            'telefono' => '1122334455', 'email' => $email, 'status' => 'active',
            'slot_duration_minutes' => 60, 'user_id' => $owner->id,
        ]);
        $plan = Plan::firstOrCreate(['name' => 'Básico'], ['price' => 1000, 'currency' => 'ARS', 'is_active' => true]);
        Subscription::create([
            'local_id' => $local->id, 'plan_id' => $plan->id, 'status' => 'active',
            'current_period_start' => now()->subDay(), 'current_period_end' => now()->addMonth(),
        ]);

        return $local;
    }

    private function masajista(Local $local, ?User $user = null): Therapist
    {
        return Therapist::create([
            'type' => 'MassageTherapist', 'local_id' => $local->id, 'user_id' => $user?->id,
            'nombre' => 'Masajista', 'activo' => true, 'dni' => '30111222',
            'email' => 'm' . uniqid() . '@test.com', 'telefono_propio' => '1155556666',
        ]);
    }

    private function reserva(Local $local, Therapist $t, User $cliente): Booking
    {
        $esp = Especialidad::create(['local_id' => $local->id, 'nombre' => 'Relajante ' . uniqid(), 'price' => 100]);

        return Booking::create([
            'therapist_id' => $t->id, 'local_id' => $local->id, 'especialidad_id' => $esp->id,
            'user_id' => $cliente->id, 'date' => now()->addDays(3)->toDateString(),
            'start_time' => '10:00', 'end_time' => '11:00', 'price' => 100,
            'state' => BookingConfirmed::$name,
        ]);
    }

    // ── C1: ruta de prueba que validaba contraseñas ───────────────────────────

    public function test_la_ruta_password_test_ya_no_existe(): void
    {
        $this->getJson('/api/v1/password/test?email=admin@gmail.com&password=password')->assertNotFound();
    }

    // ── A1 / A2: masajistas ──────────────────────────────────────────────────

    public function test_el_listado_publico_de_masajistas_no_expone_datos_personales(): void
    {
        $this->masajista($this->local());

        $json = $this->getJson('/api/v1/therapists')->assertOk()->getContent();

        foreach (['30111222', '1155556666', 'telefono_propio', '"dni"', '"email"', 'certificate_file"'] as $dato) {
            $this->assertStringNotContainsString($dato, $json);
        }
    }

    public function test_crear_masajistas_por_api_requiere_ser_admin(): void
    {
        $this->postJson('/api/v1/therapists', [])->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create()->assignRole(Role::CLIENT));
        $this->postJson('/api/v1/therapists', [])->assertForbidden();
    }

    // ── M3: listado global de reservas ───────────────────────────────────────

    public function test_el_listado_global_de_reservas_es_solo_para_admin(): void
    {
        $this->getJson('/api/v1/bookings')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create()->assignRole(Role::CLIENT));
        $this->getJson('/api/v1/bookings')->assertForbidden();
    }

    // ── A5: límite de intentos de login ──────────────────────────────────────

    public function test_el_login_tiene_limite_de_intentos(): void
    {
        $user = User::factory()->create(['email' => 'victima@test.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'incorrecta' . $i])
                ->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'incorrecta-otra'])
            ->assertStatus(429);
    }

    // ── A4: foto de perfil con extensión del cliente ─────────────────────────

    public function test_la_foto_de_perfil_no_usa_la_extension_que_manda_el_cliente(): void
    {
        Storage::fake('public');
        $user = User::factory()->withUserData()->create();
        Sanctum::actingAs($user);

        $archivo = UploadedFile::fake()->image('foto.png');
        $html = new UploadedFile($archivo->getPathname(), 'ataque.html', 'image/png', null, true);

        $this->post('/api/v1/users/me/photo', ['photo' => $html], ['Accept' => 'application/json'])->assertOk();

        $archivos = Storage::disk('public')->allFiles('profile_pictures');
        $this->assertNotEmpty($archivos);
        foreach ($archivos as $f) {
            $this->assertStringEndsNotWith('.html', $f);
        }
    }

    // ── M5 / B1: reservas de otro cliente ────────────────────────────────────

    public function test_no_se_puede_ver_el_estado_de_pago_de_una_reserva_ajena(): void
    {
        $local = $this->local();
        $reserva = $this->reserva($local, $this->masajista($local), User::factory()->create());

        Sanctum::actingAs(User::factory()->create()->assignRole(Role::CLIENT));
        $this->getJson("/api/v1/bookings/{$reserva->id}/payment-status")->assertForbidden();
    }

    public function test_no_se_puede_iniciar_el_pago_de_una_reserva_ajena(): void
    {
        $local = $this->local();
        $reserva = $this->reserva($local, $this->masajista($local), User::factory()->create());

        Sanctum::actingAs(User::factory()->create()->assignRole(Role::CLIENT));
        $this->postJson('/api/v1/payments/create-payment-intent', [
            'booking_id' => $reserva->id, 'payment_method' => 'mercado_pago',
        ])->assertForbidden();
    }

    // ── B3: days_ahead sin tope ──────────────────────────────────────────────

    public function test_slots_limita_days_ahead(): void
    {
        $local = $this->local();
        $this->getJson("/api/v1/locals/{$local->id}/slots?days_ahead=100000")->assertUnprocessable();
    }

    // ── M2: reservar un masajista de otro local ──────────────────────────────

    public function test_no_se_puede_reservar_un_masajista_de_otro_local(): void
    {
        $localA = $this->local('a@test.com', '20111111111');
        $localB = $this->local('b@test.com', '20222222222');
        $masajistaB = $this->masajista($localB);
        $espB = Especialidad::create(['local_id' => $localB->id, 'nombre' => 'X', 'price' => 100]);
        $masajistaB->especialidades()->attach($espB->id);

        Sanctum::actingAs(User::factory()->create()->assignRole(Role::CLIENT));
        $this->postJson("/api/v1/locals/{$localA->id}/bookings", [
            'masajista_id' => $masajistaB->id, 'especialidad_id' => $espB->id,
            'date' => now()->addDay()->toDateString(), 'start_time' => '10:00',
        ])->assertUnprocessable();

        $this->assertSame(0, Booking::count());
    }

    public function test_no_se_puede_reservar_un_masajista_inactivo(): void
    {
        $local = $this->local();
        $m = $this->masajista($local);
        $m->update(['activo' => false]);
        $esp = Especialidad::create(['local_id' => $local->id, 'nombre' => 'X', 'price' => 100]);
        $m->especialidades()->attach($esp->id);

        Sanctum::actingAs(User::factory()->create()->assignRole(Role::CLIENT));
        $this->postJson("/api/v1/locals/{$local->id}/bookings", [
            'masajista_id' => $m->id, 'especialidad_id' => $esp->id,
            'date' => now()->addDay()->toDateString(), 'start_time' => '10:00',
        ])->assertUnprocessable();
    }

    // ── M4: usuarios baneados ────────────────────────────────────────────────

    public function test_un_usuario_baneado_no_puede_loguearse(): void
    {
        $user = User::factory()->withUserData()->create(['email' => 'baneado@test.com']);
        $user->assignRole(Role::CLIENT);
        $user->state->transitionTo(BannedUserState::class);

        $this->postJson('/api/v1/auth/login', ['email' => 'baneado@test.com', 'password' => 'password'])
            ->assertForbidden();
    }

    public function test_un_usuario_baneado_con_token_vigente_no_puede_usar_la_api(): void
    {
        $user = User::factory()->withUserData()->create();
        $user->assignRole(Role::CLIENT);
        $token = $user->createToken('t')->plainTextToken;
        $user->state->transitionTo(BannedUserState::class);

        $this->withToken($token)->getJson('/api/v1/users/me')->assertForbidden();
    }

    // ── A3: calendarios de Filament ──────────────────────────────────────────

    public function test_un_local_no_puede_abrir_turnos_de_otro_local_desde_el_calendario(): void
    {
        $localA = $this->local('a@test.com', '20111111111');
        $localB = $this->local('b@test.com', '20222222222');
        $reservaB = $this->reserva($localB, $this->masajista($localB), User::factory()->create());
        $reservaA = $this->reserva($localA, $this->masajista($localA), User::factory()->create());

        $this->actingAs($localA->user);
        $widget = new CalendarioLocalWidget();

        $this->assertSame($reservaA->id, $widget->resolveRecord($reservaA->id)->id);
        $this->expectException(ModelNotFoundException::class);
        $widget->resolveRecord($reservaB->id);
    }

    public function test_un_masajista_no_puede_abrir_turnos_de_otro_masajista_desde_el_calendario(): void
    {
        $local = $this->local();
        $userM1 = User::factory()->create()->assignRole(Role::MASSAGE_THERAPIST);
        $m1 = $this->masajista($local, $userM1);
        $m2 = $this->masajista($local);
        $propia = $this->reserva($local, $m1, User::factory()->create());
        $ajena = $this->reserva($local, $m2, User::factory()->create());

        $this->actingAs($userM1);
        $widget = new MiCalendarioWidget();

        $this->assertSame($propia->id, $widget->resolveRecord($propia->id)->id);
        $this->expectException(ModelNotFoundException::class);
        $widget->resolveRecord($ajena->id);
    }

    // ── B4: clientes en el panel /app ────────────────────────────────────────

    public function test_un_cliente_no_puede_entrar_al_panel_app(): void
    {
        $cliente = User::factory()->withUserData()->create()->assignRole(Role::CLIENT);
        $this->actingAs($cliente)->get('/app')->assertForbidden();
    }
}
