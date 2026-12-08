<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * CU015 5B: la migración que agrega unique a locals.cuit y locals.email tiene
 * que abortar con un mensaje claro (y sin tocar datos) si la base de un
 * compañero ya tiene locales duplicados, en vez de normalizar a medias y
 * romper al crear el índice.
 */
class MigracionCuitEmailUnicosTest extends TestCase
{
    use RefreshDatabase;

    private function migracion(): Migration
    {
        return require database_path('migrations/2026_12_07_000000_add_unique_cuit_and_email_to_locals_table.php');
    }

    /** Vuelve la tabla al estado previo a la migración (sin los índices únicos). */
    private function sinIndicesUnicos(): Migration
    {
        $migracion = $this->migracion();
        $migracion->down();

        return $migracion;
    }

    private function local(string $cuit, string $email): int
    {
        return DB::table('locals')->insertGetId([
            'nombre_local' => 'Local '.$cuit,
            'direccion' => 'Calle 1',
            'cuit' => $cuit,
            'telefono' => '1122334455',
            'email' => $email,
            'status' => 'active',
            'user_id' => User::factory()->create()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_aborta_si_hay_cuits_duplicados_una_vez_normalizados_y_no_modifica_datos()
    {
        $migracion = $this->sinIndicesUnicos();
        $a = $this->local('20-30405060-7', 'a@test.com');
        $b = $this->local('20304050607', 'b@test.com');
        $c = $this->local('27-11111111-1', 'c@test.com');

        try {
            $migracion->up();
            $this->fail('La migración tenía que abortar.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('CUIT', $e->getMessage());
            $this->assertStringContainsString("ids {$a}, {$b}", $e->getMessage());
        }

        // No se normalizó nada (ni siquiera el CUIT que no estaba duplicado).
        $this->assertSame('20-30405060-7', DB::table('locals')->where('id', $a)->value('cuit'));
        $this->assertSame('27-11111111-1', DB::table('locals')->where('id', $c)->value('cuit'));
    }

    public function test_aborta_si_hay_emails_duplicados_sin_distinguir_mayusculas()
    {
        $migracion = $this->sinIndicesUnicos();
        $a = $this->local('20111111111', 'Spa@Test.com');
        $b = $this->local('20222222222', 'spa@test.com');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches("/email.*ids {$a}, {$b}/s");

        $migracion->up();
    }

    public function test_sin_duplicados_normaliza_los_cuits_y_crea_los_indices()
    {
        $migracion = $this->sinIndicesUnicos();
        $a = $this->local('20-30405060-7', 'a@test.com');
        $this->local('27 11111111 1', 'b@test.com');

        $migracion->up();

        $this->assertSame('20304050607', DB::table('locals')->where('id', $a)->value('cuit'));

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $this->local('20304050607', 'otro@test.com');
    }
}
