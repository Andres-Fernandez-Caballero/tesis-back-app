<?php

namespace Tests\Feature\Filament;

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Panel del admin (cambio del 17/12/2026): la sección de "Gestión de usuarios"
 * que administra las cuentas de los locales se llama "Cuenta de locales", para
 * no confundirla con la sección "Locales" del grupo Locales.
 */
class MenuCuentaDeLocalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_seccion_de_cuentas_se_llama_cuenta_de_locales(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole(Role::ADMIN);

        $this->actingAs($admin)
            ->get('/admin/locales')
            ->assertOk()
            ->assertSee('Cuenta de locales');
    }
}
