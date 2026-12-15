<?php

namespace Tests\Feature\Filament;

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Panel del administrador: la sección "Tags" era del modelo viejo de anuncios
 * (ninguna pantalla de la app ni del portal usa los tags), así que se quita del
 * panel. Las demás secciones del admin siguen funcionando.
 */
class AdminSinSeccionTagsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole(Role::ADMIN);

        return $admin;
    }

    public function test_el_menu_del_admin_no_muestra_la_seccion_tags()
    {
        $this->actingAs($this->admin())
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('/admin/utils/tags/tag-with-images', false)
            ->assertSee('Configuración de turnos');
    }

    public function test_la_url_de_tags_ya_no_existe()
    {
        $this->actingAs($this->admin())
            ->get('/admin/utils/tags/tag-with-images')
            ->assertNotFound();
    }
}
