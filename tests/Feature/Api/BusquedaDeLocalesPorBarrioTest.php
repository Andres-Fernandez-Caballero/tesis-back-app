<?php

namespace Tests\Feature\Api;

use App\Models\Local;
use App\Models\User;
use App\Support\BarriosCaba;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CU006 — buscar locales. El servicio es solo para CABA: el local elige uno
 * de los 48 barrios oficiales al registrarse y el cliente puede buscar por
 * texto y filtrar por barrio.
 * Flujos alternativos: barrio fuera de CABA → 422; sin resultados → lista vacía.
 */
class BusquedaDeLocalesPorBarrioTest extends TestCase
{
    use RefreshDatabase;

    private function local(string $nombre, string $barrio, string $descripcion = '', string $status = 'active'): Local
    {
        static $cuit = 20000000000;

        return Local::create([
            'nombre_local' => $nombre,
            'direccion' => 'Calle 123',
            'cuit' => (string) $cuit++,
            'telefono' => '1122334455',
            'email' => uniqid().'@test.com',
            'descripcion' => $descripcion,
            'localidad' => $barrio,
            'status' => $status,
            'slot_duration_minutes' => 60,
            'user_id' => User::factory()->create()->id,
        ]);
    }

    public function test_la_lista_oficial_tiene_los_48_barrios_de_caba(): void
    {
        $barrios = BarriosCaba::all();

        $this->assertCount(48, $barrios);
        $this->assertCount(48, array_unique($barrios));
        $this->assertContains('Monserrat', $barrios);
        $this->assertContains('Vélez Sarsfield', $barrios);
    }

    public function test_la_api_expone_los_barrios(): void
    {
        $this->getJson('/api/v1/barrios')->assertOk()->assertJsonCount(48, 'data')
            ->assertJsonPath('data.0', 'Agronomía');
    }

    public function test_cliente_filtra_locales_por_barrio(): void
    {
        $this->local('Relax Palermo', 'Palermo');
        $this->local('Zen Belgrano', 'Belgrano');

        $this->getJson('/api/v1/locals?barrio=Palermo')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.nombre', 'Relax Palermo');
    }

    public function test_cliente_busca_locales_por_nombre_descripcion_o_barrio(): void
    {
        $this->local('Relax Palermo', 'Palermo');
        $this->local('Zen', 'Belgrano', 'Masajes con piedras calientes');
        $this->local('Otro', 'Recoleta');

        $this->getJson('/api/v1/locals?q=relax')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/locals?q=PIEDRAS')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/locals?q=recol')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/locals?q=relax&barrio=Belgrano')->assertJsonCount(0, 'data');
    }

    public function test_la_busqueda_no_devuelve_locales_suspendidos(): void
    {
        $this->local('Cerrado', 'Palermo', status: 'suspended');

        $this->getJson('/api/v1/locals?barrio=Palermo')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_filtrar_por_un_barrio_que_no_es_de_caba_da_422(): void
    {
        $this->getJson('/api/v1/locals?barrio=La%20Plata')->assertUnprocessable()->assertJsonValidationErrors('barrio');
    }

    public function test_el_registro_de_un_local_fuera_de_caba_se_rechaza(): void
    {
        $this->seed(RoleSeeder::class);

        $this->postJson('/registrar-local', [
            'nombre' => 'Ana', 'apellido' => 'Pérez', 'nombre_local' => 'Spa Platense',
            'direccion' => 'Calle 7 123', 'cuit' => '30712345678', 'email' => 'spa-lp@example.com',
            'telefono' => '1122334455', 'localidad' => 'La Plata',
        ])->assertUnprocessable()->assertJsonValidationErrors('localidad');
    }

    public function test_el_formulario_de_registro_ofrece_los_48_barrios(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        foreach (BarriosCaba::all() as $barrio) {
            $this->assertStringContainsString('<option value="'.e($barrio).'">', $html);
        }
    }

    public function test_la_migracion_normaliza_grafias_viejas_de_barrios(): void
    {
        $local = $this->local('Viejo', 'Montserrat');
        $otro = $this->local('Otro', 'Villa Vélez Sarsfield');

        (require database_path('migrations/2026_12_08_000001_normalize_barrios_caba.php'))->up();

        $this->assertSame('Monserrat', $local->fresh()->localidad);
        $this->assertSame('Vélez Sarsfield', $otro->fresh()->localidad);
    }
}
