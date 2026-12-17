<?php

namespace Tests\Feature\Filament;

use App\Enums\Role;
use App\Filament\Admin\Resources\LocalResource\Pages\EditLocal;
use App\Filament\Admin\Resources\LocalResource\Pages\ListLocals;
use App\Filament\App\Pages\LocalConfiguracion;
use App\Models\Local;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU015/CU013 (cambio del 17/12/2026): la dirección, el piso y el correo de
 * contacto del local solo los modifica el administrador. En "Mi local" quedan
 * bloqueados, con un aviso para pedir el cambio a soporte@bodyfix.com.
 * El correo con el que el local inicia sesión no cambia.
 */
class SoloElAdminEditaDireccionCorreoYPisoTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
        $this->local->update([
            'direccion' => 'Av. Santa Fe 3200', 'piso' => '1° A', 'email' => 'contacto@relax.com',
            'localidad' => 'Palermo', 'latitude' => -34.58, 'longitude' => -58.42,
        ]);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::ADMIN);
    }

    private function comoLocal(): void
    {
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    private function comoAdmin(): void
    {
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    // ── Local: "Mi local" ────────────────────────────────────────────────────

    public function test_en_mi_local_la_direccion_el_piso_y_el_correo_estan_bloqueados(): void
    {
        $this->comoLocal();

        Livewire::test(LocalConfiguracion::class)
            ->assertFormFieldIsDisabled('direccion')
            ->assertFormFieldIsDisabled('piso')
            ->assertFormFieldIsDisabled('email')
            ->assertFormSet(['direccion' => 'Av. Santa Fe 3200', 'piso' => '1° A', 'email' => 'contacto@relax.com'])
            ->assertSee('soporte@bodyfix.com');
    }

    public function test_el_local_no_puede_cambiarlos_aunque_mande_los_datos(): void
    {
        $this->comoLocal();
        Http::fake();

        Livewire::test(LocalConfiguracion::class)
            ->set('data.direccion', 'Defensa 900')
            ->set('data.piso', '9° Z')
            ->set('data.email', 'otro@mail.com')
            ->set('data.descripcion', 'Descripción nueva')
            ->call('save')
            ->assertNotified('Cambios guardados correctamente');

        $local = $this->local->fresh();
        $this->assertSame('Av. Santa Fe 3200', $local->direccion);
        $this->assertSame('1° A', $local->piso);
        $this->assertSame('contacto@relax.com', $local->email);
        // El resto de los datos se sigue guardando.
        $this->assertSame('Descripción nueva', $local->descripcion);
        Http::assertNothingSent();
    }

    // ── Admin: editar el local ───────────────────────────────────────────────

    public function test_el_listado_de_locales_del_admin_tiene_el_boton_editar(): void
    {
        $this->comoAdmin();

        Livewire::test(ListLocals::class)->assertTableActionExists('editar');
    }

    public function test_el_admin_cambia_la_direccion_elegida_en_el_buscador_el_piso_y_el_correo(): void
    {
        $this->comoAdmin();
        Http::fake();
        $correoDeIngreso = $this->owner->email;

        Livewire::test(EditLocal::class, ['record' => $this->local->getKey()])
            ->assertFormSet(['direccion' => 'Av. Santa Fe 3200', 'piso' => '1° A', 'email' => 'contacto@relax.com'])
            ->fillForm(['direccion' => 'Defensa 900', 'piso' => '2° B', 'email' => 'nuevo@relax.com'])
            ->set('latitudElegida', -34.6205)
            ->set('longitudElegida', -58.3712)
            ->set('barrioElegido', 'San Telmo')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Cambios guardados correctamente');

        $local = $this->local->fresh();
        $this->assertSame('Defensa 900', $local->direccion);
        $this->assertSame('2° B', $local->piso);
        $this->assertSame('nuevo@relax.com', $local->email);
        $this->assertSame('San Telmo', $local->localidad);
        $this->assertEqualsWithDelta(-34.6205, (float) $local->latitude, 0.0001);
        Http::assertNothingSent();
        // El correo con el que el local inicia sesión no cambia.
        $this->assertSame($correoDeIngreso, $this->owner->fresh()->email);
    }

    public function test_el_admin_puede_borrar_el_piso(): void
    {
        $this->comoAdmin();

        Livewire::test(EditLocal::class, ['record' => $this->local->getKey()])
            ->fillForm(['piso' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($this->local->fresh()->piso);
    }

    public function test_el_correo_tiene_que_ser_valido_y_no_estar_usado_por_otro_local(): void
    {
        $this->comoAdmin();
        Local::query()->create(['user_id' => User::factory()->create()->id, 'nombre_local' => 'Otro', 'direccion' => 'Calle 1', 'email' => 'ocupado@mail.com', 'cuit' => '30799999999', 'telefono' => '1100000000', 'localidad' => 'Palermo']);

        Livewire::test(EditLocal::class, ['record' => $this->local->getKey()])
            ->fillForm(['email' => 'no-es-un-mail'])
            ->call('save')
            ->assertHasFormErrors(['email']);

        Livewire::test(EditLocal::class, ['record' => $this->local->getKey()])
            ->fillForm(['email' => 'ocupado@mail.com'])
            ->call('save')
            ->assertHasFormErrors(['email']);

        $this->assertSame('contacto@relax.com', $this->local->fresh()->email);
    }

    public function test_si_no_se_elige_del_buscador_la_direccion_se_geocodifica(): void
    {
        config(['services.google.maps_api_key' => 'server-key']);
        Http::fake(['maps.googleapis.com/*' => Http::response(['status' => 'OK', 'results' => [[
            'geometry' => ['location' => ['lat' => -34.5632, 'lng' => -58.4561]],
            'address_components' => [
                ['long_name' => 'Belgrano', 'types' => ['sublocality_level_1', 'sublocality', 'political']],
            ],
        ]]])]);
        $this->comoAdmin();

        Livewire::test(EditLocal::class, ['record' => $this->local->getKey()])
            ->fillForm(['direccion' => 'Av. Cabildo 2000'])
            ->call('save')
            ->assertNotified('Cambios guardados correctamente');

        $local = $this->local->fresh();
        $this->assertSame('Belgrano', $local->localidad);
        $this->assertEqualsWithDelta(-34.5632, (float) $local->latitude, 0.0001);
    }

    public function test_si_google_no_encuentra_la_direccion_queda_sin_coordenadas_y_se_avisa(): void
    {
        config(['services.google.maps_api_key' => 'server-key']);
        Http::fake(['maps.googleapis.com/*' => Http::response(['status' => 'ZERO_RESULTS', 'results' => []])]);
        $this->comoAdmin();

        Livewire::test(EditLocal::class, ['record' => $this->local->getKey()])
            ->fillForm(['direccion' => 'Calle Inventada 99999'])
            ->call('save')
            ->assertNotified('Guardado, pero no pudimos ubicar la dirección en el mapa');

        $this->assertNull($this->local->fresh()->latitude);
    }

    public function test_coordenadas_elegidas_fuera_de_caba_se_ignoran(): void
    {
        config(['services.google.maps_api_key' => 'server-key']);
        Http::fake(['maps.googleapis.com/*' => Http::response(['status' => 'OK', 'results' => [[
            'geometry' => ['location' => ['lat' => -34.6037, 'lng' => -58.3816]],
        ]]])]);
        $this->comoAdmin();

        Livewire::test(EditLocal::class, ['record' => $this->local->getKey()])
            ->fillForm(['direccion' => 'Av. Corrientes 1234'])
            ->set('latitudElegida', -34.4800)   // Vicente López
            ->set('longitudElegida', -58.5000)
            ->call('save');

        $this->assertEqualsWithDelta(-34.6037, (float) $this->local->fresh()->latitude, 0.0001);
    }

    public function test_la_pagina_del_admin_carga_el_buscador_de_direcciones_de_caba(): void
    {
        config(['services.google.maps_browser_key' => 'browser-key']);
        $this->comoAdmin();

        Livewire::test(EditLocal::class, ['record' => $this->local->getKey()])
            ->assertSeeHtml('direccion-caba.js')
            ->assertSeeHtml('maps.googleapis.com/maps/api/js?key=browser-key');
    }

    public function test_un_local_no_puede_entrar_a_la_edicion_del_admin(): void
    {
        $this->actingAs($this->owner)
            ->get("/admin/locals/{$this->local->getKey()}/edit")
            ->assertForbidden();
    }
}
