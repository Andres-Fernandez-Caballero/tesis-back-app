<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RedireccionLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_admin_logueado_que_entra_a_login_va_a_admin(): void
    {
        $admin = User::factory()->withUserData()->create()->assignRole(Role::ADMIN);
        $this->actingAs($admin)->get('/login')->assertRedirect('/admin');
    }

    public function test_dueno_de_local_logueado_que_entra_a_login_va_a_app(): void
    {
        $owner = User::factory()->withUserData()->create()->assignRole(Role::SPA_OWNER);
        $this->actingAs($owner)->get('/login')->assertRedirect('/app');
    }

    public function test_invitado_ve_el_formulario_de_login(): void
    {
        $this->get('/login')->assertOk();
    }
}
