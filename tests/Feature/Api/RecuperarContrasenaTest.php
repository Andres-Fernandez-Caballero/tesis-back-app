<?php

namespace Tests\Feature\Api;

use App\Enums\Role;
use App\Mail\PasswordResetCodeMail;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * CU004 "Recuperar contraseña" (app móvil): el cliente pide un código de 6 dígitos
 * por mail y lo usa para elegir una contraseña nueva.
 */
class RecuperarContrasenaTest extends TestCase
{
    use RefreshDatabase;

    private const MENSAJE_GENERICO = 'Si el email está registrado, te enviamos un código para recuperar tu contraseña.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function cliente(string $email = 'cliente@test.com'): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => 'viejaClave123',
        ])->assignRole(Role::CLIENT);
    }

    /** Pide el código y devuelve el que llegó por mail. */
    private function pedirCodigo(string $email): string
    {
        Mail::fake();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $email])->assertOk();

        $codigo = null;
        Mail::assertSent(PasswordResetCodeMail::class, function (PasswordResetCodeMail $mail) use (&$codigo) {
            $codigo = $mail->code;

            return true;
        });

        return $codigo;
    }

    private function resetear(string $email, string $code, string $password = 'nuevaClave123')
    {
        return $this->postJson('/api/v1/auth/reset-password', [
            'email' => $email,
            'code' => $code,
            'password' => $password,
            'password_confirmation' => $password,
        ]);
    }

    // CU004 flujo principal: el cliente pide el código y le llega por mail.
    public function test_cliente_recibe_por_mail_un_codigo_de_6_digitos(): void
    {
        Mail::fake();
        $user = $this->cliente();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJson(['message' => self::MENSAJE_GENERICO]);

        Mail::assertSent(PasswordResetCodeMail::class, function (PasswordResetCodeMail $mail) use ($user) {
            return $mail->hasTo($user->email)
                && preg_match('/^\d{6}$/', $mail->code) === 1
                && str_contains($mail->render(), $mail->code);
        });

        // El código no se guarda en texto plano.
        $fila = DB::table('password_reset_codes')->where('email', $user->email)->first();
        $this->assertNotNull($fila);
        $this->assertNotSame($fila->code_hash, Mail::sent(PasswordResetCodeMail::class)->first()->code);
    }

    // CU004 flujo alternativo: email no registrado → misma respuesta, sin revelar que no existe.
    public function test_email_inexistente_responde_200_generico_y_no_manda_mail(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nadie@test.com'])
            ->assertOk()
            ->assertJson(['message' => self::MENSAJE_GENERICO]);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    // CU004 flujo alternativo: email con formato inválido → 422.
    public function test_email_con_formato_invalido_responde_422(): void
    {
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'no-es-un-mail'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    // CU004 flujo principal: con el código correcto cambia la contraseña y puede loguearse con la nueva.
    public function test_cliente_resetea_la_contrasena_con_el_codigo_y_se_loguea_con_la_nueva(): void
    {
        $user = $this->cliente();
        $codigo = $this->pedirCodigo($user->email);

        $this->resetear($user->email, $codigo)->assertOk()->assertJsonStructure(['message']);

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'nuevaClave123'])
            ->assertOk()
            ->assertJsonStructure(['token']);

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'viejaClave123'])
            ->assertStatus(401);
    }

    // CU004: el código es de un solo uso.
    public function test_el_codigo_no_se_puede_reutilizar(): void
    {
        $user = $this->cliente();
        $codigo = $this->pedirCodigo($user->email);

        $this->resetear($user->email, $codigo)->assertOk();
        $this->resetear($user->email, $codigo, 'otraClave456')
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    // CU004 flujo alternativo: código incorrecto → 422 con mensaje claro y la contraseña no cambia.
    public function test_codigo_incorrecto_responde_422_y_no_cambia_la_contrasena(): void
    {
        $user = $this->cliente();
        $codigo = $this->pedirCodigo($user->email);
        $incorrecto = $codigo === '000000' ? '111111' : '000000';

        $this->resetear($user->email, $incorrecto)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code' => 'El código es incorrecto o venció. Pedí uno nuevo.']);

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'viejaClave123'])
            ->assertOk();
    }

    // CU004 flujo alternativo: código vencido (más de 15 minutos) → 422.
    public function test_codigo_vencido_responde_422(): void
    {
        $user = $this->cliente();
        $codigo = $this->pedirCodigo($user->email);

        $this->travel(16)->minutes();

        $this->resetear($user->email, $codigo)
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    // CU004 flujo alternativo: después de 5 intentos fallidos el código queda invalidado.
    public function test_tras_5_intentos_fallidos_el_codigo_correcto_tampoco_sirve(): void
    {
        // Se desactiva el throttle de la ruta para probar el límite propio del código.
        $this->withoutMiddleware(ThrottleRequests::class);
        $user = $this->cliente();
        $codigo = $this->pedirCodigo($user->email);
        $incorrecto = $codigo === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->resetear($user->email, $incorrecto)->assertStatus(422);
        }

        $this->resetear($user->email, $codigo)->assertStatus(422);
    }

    // CU004: un código nuevo invalida el anterior.
    public function test_pedir_un_codigo_nuevo_invalida_el_anterior(): void
    {
        $user = $this->cliente();
        $primero = $this->pedirCodigo($user->email);
        $segundo = $this->pedirCodigo($user->email);

        if ($primero !== $segundo) {
            $this->resetear($user->email, $primero)->assertStatus(422);
        }
        $this->resetear($user->email, $segundo)->assertOk();
    }

    // CU004 flujo alternativo: email sin código pedido → 422 (mismo mensaje, no revela si existe).
    public function test_reset_con_email_sin_codigo_responde_422(): void
    {
        $this->resetear('nadie@test.com', '123456')
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    // CU004: la contraseña nueva debe tener al menos 8 caracteres y coincidir con la confirmación.
    public function test_contrasena_nueva_corta_o_sin_confirmar_responde_422(): void
    {
        $user = $this->cliente();
        $codigo = $this->pedirCodigo($user->email);

        $this->resetear($user->email, $codigo, 'corta')
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email, 'code' => $codigo,
            'password' => 'nuevaClave123', 'password_confirmation' => 'distinta123',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        // El código sigue sirviendo porque esos intentos no llegaron a validarlo.
        $this->resetear($user->email, $codigo)->assertOk();
    }

    // CU004: al resetear se revocan los tokens Sanctum existentes (cierra sesión en otros dispositivos).
    public function test_los_tokens_viejos_dejan_de_servir_despues_del_reset(): void
    {
        $user = $this->cliente();
        $tokenViejo = $user->createToken('auth_token')->plainTextToken;

        $this->withToken($tokenViejo)->getJson('/api/v1/users/me')->assertOk();

        $codigo = $this->pedirCodigo($user->email);
        $this->resetear($user->email, $codigo)->assertOk();

        $this->assertSame(0, $user->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenViejo)->getJson('/api/v1/users/me')->assertStatus(401);
    }

    // CU004: el endpoint de reset tiene límite de intentos (5 por minuto).
    public function test_reset_password_tiene_throttle(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->resetear('nadie@test.com', '123456')->assertStatus(422);
        }

        $this->resetear('nadie@test.com', '123456')->assertStatus(429);
    }
}
