<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Users\PasswordResetCode;
use App\Services\User\PasswordResetCodeService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Fase 4 (M5), CU004 flujo alternativo "superó los intentos": el contador tiene que
 * sumarse de forma atómica. Si no, varios requests en paralelo leen el mismo valor
 * y prueban muchos más códigos que el máximo de 5.
 */
class RecuperarContrasenaIntentosConcurrentesTest extends TestCase
{
    use RefreshDatabase;

    public function test_si_otro_request_agoto_los_intentos_el_codigo_ya_no_sirve(): void
    {
        $user = User::factory()->create(['email' => 'ana@test.com', 'password' => 'vieja-123']);
        PasswordResetCode::create([
            'email' => 'ana@test.com',
            'code_hash' => Hash::make('123456'),
            'attempts' => PasswordResetCodeService::MAX_ATTEMPTS - 1,
            'expires_at' => now()->addMinutes(10),
        ]);

        // Justo después de que el servicio lee el código, otro request gasta el último intento.
        $hecho = false;
        DB::listen(function (QueryExecuted $q) use (&$hecho) {
            if (! $hecho && str_starts_with(strtolower($q->sql), 'select') && str_contains($q->sql, 'password_reset_codes')) {
                $hecho = true;
                DB::table('password_reset_codes')->update(['attempts' => PasswordResetCodeService::MAX_ATTEMPTS]);
            }
        });

        try {
            app(PasswordResetCodeService::class)->resetPassword('ana@test.com', '123456', 'nueva-12345');
            $this->fail('Tenía que rechazar el código: ya no le quedaban intentos.');
        } catch (ValidationException) {
            $this->assertTrue(Hash::check('vieja-123', $user->fresh()->password));
        }
    }
}
