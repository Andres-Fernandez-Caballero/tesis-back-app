<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Filament\Admin\Pages\Auth\EditarPerfilAdmin;
use App\Models\User;
use App\Models\Users\States\BannedUserState;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Pruebas en bodyfixtesis.com:
 * - Un cliente que entra al login web (paneles) recibía un 403 sin explicación: los
 *   clientes usan la app. El login lo tiene que frenar con un mensaje claro (CU002).
 * - El admin no tenía dónde cambiar su contraseña (los locales y masajistas sí).
 */
class LoginWebYPerfilDelAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function usuario(Role $rol, string $password = 'password'): User
    {
        $user = User::factory()->create(['password' => Hash::make($password), 'must_change_password' => false]);
        $user->assignRole($rol);

        return $user;
    }

    public function test_un_cliente_no_entra_a_los_paneles_y_ve_que_tiene_que_usar_la_app(): void
    {
        $cliente = $this->usuario(Role::CLIENT);

        Volt::test('auth.login')
            ->set('email', $cliente->email)->set('password', 'password')
            ->call('login')
            ->assertHasErrors(['email'])
            ->assertSee('app');

        $this->assertGuest();
    }

    public function test_un_usuario_bloqueado_no_entra_por_el_login_web(): void
    {
        $local = $this->usuario(Role::SPA_OWNER);
        $local->state->transitionTo(BannedUserState::class);

        Volt::test('auth.login')
            ->set('email', $local->email)->set('password', 'password')
            ->call('login')
            ->assertHasErrors(['email']);

        $this->assertGuest();
    }

    public function test_el_local_sigue_entrando_a_su_panel(): void
    {
        $local = $this->usuario(Role::SPA_OWNER);

        Volt::test('auth.login')
            ->set('email', $local->email)->set('password', 'password')
            ->call('login')
            ->assertHasNoErrors()
            ->assertRedirect(route('filament.app.pages.dashboard'));
    }

    public function test_el_admin_tiene_una_pagina_de_perfil(): void
    {
        $this->actingAs($this->usuario(Role::ADMIN))->get('/admin/profile')->assertOk();
    }

    public function test_el_admin_cambia_su_contrasena_con_la_actual(): void
    {
        $admin = $this->usuario(Role::ADMIN, 'vieja-1234');
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(EditarPerfilAdmin::class)
            ->fillForm(['current_password' => 'vieja-1234', 'password' => 'nueva-1234', 'passwordConfirmation' => 'nueva-1234'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue(Hash::check('nueva-1234', $admin->fresh()->password));
    }

    public function test_sin_la_contrasena_actual_correcta_o_con_menos_de_8_no_la_cambia(): void
    {
        $admin = $this->usuario(Role::ADMIN, 'vieja-1234');
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(EditarPerfilAdmin::class)
            ->fillForm(['current_password' => 'otra-cosa', 'password' => 'nueva-1234', 'passwordConfirmation' => 'nueva-1234'])
            ->call('save')
            ->assertHasFormErrors(['current_password']);

        Livewire::test(EditarPerfilAdmin::class)
            ->fillForm(['current_password' => 'vieja-1234', 'password' => 'corta1', 'passwordConfirmation' => 'corta1'])
            ->call('save')
            ->assertHasFormErrors(['password']);

        $this->assertTrue(Hash::check('vieja-1234', $admin->fresh()->password));
    }
}
