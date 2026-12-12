<?php

namespace Tests\Feature\Api;

use App\Filament\App\Pages\MiPerfilMasajista;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * El portal /app y la app del masajista muestran y cambian los mismos datos.
 * - Foto: lo que se sube en un lado se ve en el otro.
 * - Contraseña: si se cambia en cualquier lado (o el local la resetea, CU024),
 *   las otras sesiones de la app se cierran y hay que entrar con la nueva.
 */
class PerfilDelMasajistaConsistenteEntrePortalYAppTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->therapistUser->update(['password' => Hash::make('password')]);
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    private function tokenDeLaApp(): string
    {
        return $this->therapistUser->createToken('app')->plainTextToken;
    }

    private function meConToken(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson('/api/v1/therapist/me');
    }

    public function test_la_foto_que_sube_en_el_portal_se_ve_en_la_app(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('therapists/photos/desde-el-portal.jpg', UploadedFile::fake()->image('x.jpg')->getContent());
        $token = $this->tokenDeLaApp();
        $this->actingAs($this->therapistUser);

        Livewire::test(MiPerfilMasajista::class)
            ->set('fotoData.foto_url', ['foto' => 'therapists/photos/desde-el-portal.jpg'])
            ->call('saveFoto');

        $this->assertStringEndsWith(
            'therapists/photos/desde-el-portal.jpg',
            $this->meConToken($token)->assertOk()->json('data.fotoUrl')
        );
    }

    /** Mi perfil del portal → cambiar contraseña: la app tiene que volver a pedir el login. */
    public function test_cambiar_la_contrasena_en_el_portal_cierra_la_sesion_de_la_app(): void
    {
        $token = $this->tokenDeLaApp();
        $this->meConToken($token)->assertOk();

        $this->actingAs($this->therapistUser);
        Livewire::test(MiPerfilMasajista::class)
            ->set('passwordData.current_password', 'password')
            ->set('passwordData.password', 'nueva-clave-1')
            ->set('passwordData.password_confirmation', 'nueva-clave-1')
            ->call('savePassword')
            ->assertHasNoErrors();

        $this->assertTrue(Hash::check('nueva-clave-1', $this->therapistUser->fresh()->password));
        $this->meConToken($token)->assertUnauthorized();
    }

    /** CU024: el local le pone una contraseña temporal → la app pide entrar de nuevo y cambiarla. */
    public function test_si_el_local_resetea_la_contrasena_se_cierra_la_sesion_de_la_app(): void
    {
        $token = $this->tokenDeLaApp();

        // Lo mismo que hace la acción "Cambiar contraseña" de Masajistas en el portal del local.
        $this->therapistUser->update(['password' => Hash::make('temporal-123'), 'must_change_password' => true]);

        $this->meConToken($token)->assertUnauthorized();
    }

    /** Cambiar la contraseña desde la app deja esa sesión abierta y cierra las demás. */
    public function test_cambiar_la_contrasena_en_la_app_mantiene_esa_sesion_y_cierra_las_otras(): void
    {
        $esteCelular = $this->tokenDeLaApp();
        $otroCelular = $this->tokenDeLaApp();

        $this->app['auth']->forgetGuards();
        $this->withToken($esteCelular)->postJson('/api/v1/therapist/password', [
            'current_password' => 'password',
            'password' => 'nueva-clave-1',
            'password_confirmation' => 'nueva-clave-1',
        ])->assertOk();

        $this->meConToken($esteCelular)->assertOk();
        $this->meConToken($otroCelular)->assertUnauthorized();
    }

    public function test_cambiar_otros_datos_no_cierra_la_sesion_de_la_app(): void
    {
        $token = $this->tokenDeLaApp();

        $this->therapistUser->update(['name' => 'Otro nombre']);

        $this->meConToken($token)->assertOk();
    }
}
