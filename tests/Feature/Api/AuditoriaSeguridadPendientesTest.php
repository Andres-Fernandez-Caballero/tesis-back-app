<?php

namespace Tests\Feature\Api;

use App\Enums\Role;
use App\Models\Therapists\Booking;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pendientes de la auditoría de seguridad (M6 y B5, ver PLAN.md).
 */
class AuditoriaSeguridadPendientesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    // ── M6: endpoint viejo de reservas por "anuncios" ────────────────────────

    // CU008 (reservar turno): la única vía válida es POST /locals/{local}/bookings,
    // que chequea suscripción del local, conflictos y masajista activo.
    public function test_el_endpoint_viejo_de_reservas_responde_410_y_no_crea_turnos(): void
    {
        $cliente = User::factory()->create()->assignRole(Role::CLIENT);
        Sanctum::actingAs($cliente);

        $this->postJson('/api/v1/bookings', [
            'therapist_id' => $cliente->id,
            'announcement_id' => 1,
            'date' => now()->addDay()->toDateString(),
            'start_time' => '10:00',
            'end_time' => '11:00',
        ])
            ->assertStatus(410)
            ->assertJsonFragment(['message' => 'Este endpoint ya no existe. Usá /locals/{local}/bookings.']);

        $this->assertSame(0, Booking::count());
    }

    public function test_el_endpoint_viejo_de_reservas_sigue_exigiendo_autenticacion(): void
    {
        $this->postJson('/api/v1/bookings', [])->assertUnauthorized();
    }

    // ── B5: contraseñas de al menos 8 caracteres ─────────────────────────────

    private function datosRegistro(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Ana', 'last_name' => 'Gómez', 'phone' => '1136759311',
            'birth_date' => '1998-04-23', 'gender' => 'female', 'email' => 'ana@test.com',
            'password' => 'secreta12', 'password_confirmation' => 'secreta12',
        ], $overrides);
    }

    // CU001 (registrarse), flujo alternativo: contraseña demasiado corta.
    public function test_cliente_no_puede_registrarse_con_contrasena_de_menos_de_8(): void
    {
        $this->postJson('/api/v1/auth/register/client', $this->datosRegistro([
            'password' => 'abc1234', 'password_confirmation' => 'abc1234',
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password' => 'La contraseña debe tener al menos 8 caracteres.']);

        $this->assertDatabaseMissing('users', ['email' => 'ana@test.com']);
    }

    public function test_cliente_puede_registrarse_con_contrasena_de_8(): void
    {
        $this->postJson('/api/v1/auth/register/client', $this->datosRegistro())->assertCreated();
    }

    // CU002 (iniciar sesión): los usuarios existentes con contraseñas de 6 siguen entrando.
    public function test_usuario_con_contrasena_vieja_de_6_puede_loguearse(): void
    {
        $user = User::factory()->create(['password' => bcrypt('123456')]);

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => '123456'])
            ->assertOk();
    }

    // CU003 (editar perfil), flujo alternativo: contraseña nueva demasiado corta.
    public function test_cliente_no_puede_cambiar_su_contrasena_por_una_de_menos_de_8(): void
    {
        $user = User::factory()->create(['password' => bcrypt('actual123')]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/users/me', [
            'name' => $user->name, 'email' => $user->email,
            'current_password' => 'actual123',
            'password' => 'nueva12', 'password_confirmation' => 'nueva12',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password' => 'La nueva contraseña debe tener al menos 8 caracteres.']);
    }

    // ── B5: cambio de email exige contraseña actual ──────────────────────────

    // CU003 (editar perfil), flujo alternativo: cambia el email sin confirmar la contraseña.
    public function test_cliente_no_puede_cambiar_su_email_sin_la_contrasena_actual(): void
    {
        $user = User::factory()->create(['email' => 'viejo@test.com', 'password' => bcrypt('actual123')]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/users/me', ['name' => $user->name, 'email' => 'nuevo@test.com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);

        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'viejo@test.com']);
    }

    public function test_cliente_no_puede_cambiar_su_email_con_contrasena_actual_incorrecta(): void
    {
        $user = User::factory()->create(['email' => 'viejo@test.com', 'password' => bcrypt('actual123')]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/users/me', [
            'name' => $user->name, 'email' => 'nuevo@test.com', 'current_password' => 'otra-cosa',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_password' => 'La contraseña actual es incorrecta.']);

        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'viejo@test.com']);
    }

    public function test_cliente_puede_cambiar_su_email_con_la_contrasena_actual(): void
    {
        $user = User::factory()->create(['email' => 'viejo@test.com', 'password' => bcrypt('actual123')]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/users/me', [
            'name' => $user->name, 'email' => 'nuevo@test.com', 'current_password' => 'actual123',
        ])->assertOk();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'nuevo@test.com']);
    }

    public function test_cliente_no_puede_cambiar_su_email_por_uno_ya_registrado(): void
    {
        User::factory()->create(['email' => 'ocupado@test.com']);
        $user = User::factory()->create(['password' => bcrypt('actual123')]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/users/me', [
            'name' => $user->name, 'email' => 'ocupado@test.com', 'current_password' => 'actual123',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_cliente_puede_editar_su_nombre_sin_contrasena_si_no_cambia_el_email(): void
    {
        $user = User::factory()->create(['email' => 'mismo@test.com']);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/users/me', ['name' => 'Otro Nombre', 'email' => 'MISMO@test.com'])
            ->assertOk();
    }

    // ── B5: vencimiento de tokens Sanctum ────────────────────────────────────

    public function test_los_tokens_de_la_api_vencen_a_los_30_dias(): void
    {
        $this->assertSame(43200, (int) config('sanctum.expiration'));

        $user = User::factory()->create();
        $token = $user->createToken('app')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/users/me')->assertOk();

        $this->travel(31)->days();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/users/me')->assertUnauthorized();
    }

    public function test_los_tokens_vencidos_se_borran_a_diario(): void
    {
        $eventos = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->description, 'sanctum:prune-expired'));

        $this->assertCount(1, $eventos);
        $this->assertSame('0 0 * * *', $eventos->first()->expression);
    }

    // ── register/therapist público (deprecado) ───────────────────────────────

    // Los masajistas los da de alta el local desde /app (CU014), no por la API pública.
    public function test_no_se_puede_registrar_un_masajista_por_la_api_publica(): void
    {
        $response = $this->postJson('/api/v1/auth/register/therapist', $this->datosRegistro([
            'email' => 'masajista-trucho@test.com', 'dni' => '30111222',
        ]));

        $this->assertContains($response->status(), [404, 405]);
        $this->assertDatabaseMissing('users', ['email' => 'masajista-trucho@test.com']);
    }
}
