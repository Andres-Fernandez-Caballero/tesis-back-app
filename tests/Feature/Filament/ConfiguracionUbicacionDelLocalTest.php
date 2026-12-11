<?php

namespace Tests\Feature\Filament;

use App\Filament\App\Pages\LocalConfiguracion;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU015/CU013 — el local edita su dirección en "Configuración". Ya no carga
 * coordenadas a mano: al cambiar la dirección o el barrio se ubica sola en el
 * mapa. Flujo alternativo: Google no la encuentra → quedan sin coordenadas
 * (no se dejan las viejas, que serían de otra dirección) y se avisa.
 */
class ConfiguracionUbicacionDelLocalTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.maps_api_key' => 'server-key']);
        $this->crearEscenario();
        $this->local->update(['localidad' => 'Palermo', 'latitude' => -34.58, 'longitude' => -58.42]);
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    private function fakeGoogle(?array $location): void
    {
        Http::fake(['maps.googleapis.com/*' => Http::response($location
            ? ['status' => 'OK', 'results' => [['geometry' => ['location' => $location]]]]
            : ['status' => 'ZERO_RESULTS', 'results' => []])]);
    }

    public function test_la_pagina_no_pide_latitud_ni_longitud(): void
    {
        Livewire::test(LocalConfiguracion::class)
            ->assertFormFieldDoesNotExist('latitude')
            ->assertFormFieldDoesNotExist('longitude');
    }

    public function test_al_cambiar_la_direccion_se_ubica_sola_en_el_mapa(): void
    {
        $this->fakeGoogle(['lat' => -34.6037, 'lng' => -58.3816]);

        Livewire::test(LocalConfiguracion::class)
            ->fillForm(['direccion' => 'Av. Corrientes 1234', 'localidad' => 'San Nicolás'])
            ->call('save')
            ->assertNotified('Cambios guardados correctamente');

        $this->local->refresh();
        $this->assertEqualsWithDelta(-34.6037, (float) $this->local->latitude, 0.0001);
        $this->assertEqualsWithDelta(-58.3816, (float) $this->local->longitude, 0.0001);
    }

    public function test_si_no_cambia_la_direccion_no_se_llama_a_google(): void
    {
        Http::fake();

        Livewire::test(LocalConfiguracion::class)
            ->fillForm(['descripcion' => 'Nueva descripción'])
            ->call('save');

        Http::assertNothingSent();
        $this->assertEqualsWithDelta(-34.58, (float) $this->local->fresh()->latitude, 0.0001);
    }

    public function test_si_google_no_encuentra_la_direccion_nueva_quedan_sin_coordenadas_y_se_avisa(): void
    {
        $this->fakeGoogle(null);

        Livewire::test(LocalConfiguracion::class)
            ->fillForm(['direccion' => 'Calle Inventada 99999'])
            ->call('save')
            ->assertNotified('Guardado, pero no pudimos ubicar la dirección en el mapa');

        $this->assertNull($this->local->fresh()->latitude);
    }

    // CU015: en "Mi Local" la dirección se elige en el buscador de Google
    // (como en la landing) y el pin usa las coordenadas de la sugerencia.

    public function test_la_direccion_elegida_en_el_buscador_usa_sus_coordenadas_sin_geocodificar(): void
    {
        Http::fake();

        Livewire::test(LocalConfiguracion::class)
            ->fillForm(['direccion' => 'Defensa 900', 'localidad' => 'San Telmo'])
            ->set('latitudElegida', -34.6205)
            ->set('longitudElegida', -58.3712)
            ->call('save')
            ->assertNotified('Cambios guardados correctamente');

        Http::assertNothingSent();
        $this->local->refresh();
        $this->assertEqualsWithDelta(-34.6205, (float) $this->local->latitude, 0.0001);
        $this->assertEqualsWithDelta(-58.3712, (float) $this->local->longitude, 0.0001);
    }

    public function test_coordenadas_elegidas_fuera_de_caba_se_ignoran_y_se_geocodifica(): void
    {
        $this->fakeGoogle(['lat' => -34.6037, 'lng' => -58.3816]);

        Livewire::test(LocalConfiguracion::class)
            ->fillForm(['direccion' => 'Av. Corrientes 1234', 'localidad' => 'San Nicolás'])
            ->set('latitudElegida', -34.4800)   // Vicente López
            ->set('longitudElegida', -58.5000)
            ->call('save');

        $this->assertEqualsWithDelta(-34.6037, (float) $this->local->fresh()->latitude, 0.0001);
    }

    public function test_la_pagina_carga_el_buscador_de_direcciones_si_hay_clave_del_navegador(): void
    {
        config(['services.google.maps_browser_key' => 'browser-key']);

        Livewire::test(LocalConfiguracion::class)
            ->assertSeeHtml('direccion-caba.js')
            ->assertSeeHtml('maps.googleapis.com/maps/api/js?key=browser-key');
    }
}
