<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Mail\WelcomeTherapistMail;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * CU002: iniciar sesión en el portal no manda mails. Antes, cada login disparaba el
 * mail de bienvenida al masajista (a cualquier usuario: admin, local o masajista);
 * cuando el servidor de correo rechazaba el envío (p. ej. por el límite de Mailtrap),
 * el login devolvía un error 500. La bienvenida se manda solo al crear al masajista.
 */
class LoginNoMandaMailsTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return [[Role::ADMIN], [Role::SPA_OWNER], [Role::MASSAGE_THERAPIST]];
    }

    /** @dataProvider roles */
    public function test_iniciar_sesion_en_el_portal_no_manda_el_mail_de_bienvenida(Role $rol): void
    {
        $this->seed(RoleSeeder::class);
        Mail::fake();
        $user = User::factory()->create(['password' => Hash::make('password'), 'must_change_password' => false]);
        $user->assignRole($rol);

        Volt::test('auth.login')
            ->set('email', $user->email)->set('password', 'password')
            ->call('login')
            ->assertHasNoErrors()
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
        Mail::assertNothingSent();
        Mail::assertNotSent(WelcomeTherapistMail::class);
    }
}
