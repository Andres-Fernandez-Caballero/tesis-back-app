<?php

namespace Tests\Feature;

use App\Models\LocalRegistration;
use App\Services\Geo\CabaBounds;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * CU015 — registrar local. El dueño ya no carga latitud/longitud a mano:
 * elige la dirección en un buscador (Google Places) que manda las
 * coordenadas, o escribe la dirección y el backend la geocodifica.
 * Flujos alternativos: ubicación fuera de CABA → 422; Google no responde →
 * la solicitud se guarda igual, sin coordenadas.
 */
class UbicacionDelLocalSinCoordenadasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        config(['services.google.maps_api_key' => 'server-key']);
    }

    private function registrar(array $overrides = [])
    {
        return $this->postJson('/registrar-local', array_merge([
            'nombre' => 'Ana', 'apellido' => 'Pérez', 'nombre_local' => 'Spa Nuevo',
            'direccion' => 'Av. Santa Fe 3200', 'cuit' => '30712345678',
            'email' => 'spa-nuevo@example.com', 'telefono' => '1122334455', 'localidad' => 'Palermo',
        ], $overrides));
    }

    private function fakeGoogle(float $lat = -34.588, float $lng = -58.411): void
    {
        Http::fake(['maps.googleapis.com/*' => Http::response([
            'status' => 'OK',
            'results' => [['geometry' => ['location' => ['lat' => $lat, 'lng' => $lng]]]],
        ])]);
    }

    public function test_sin_coordenadas_el_backend_geocodifica_la_direccion(): void
    {
        $this->fakeGoogle();

        $this->registrar()->assertOk();

        $registro = LocalRegistration::sole();
        $this->assertEqualsWithDelta(-34.588, (float) $registro->latitude, 0.0001);
        $this->assertEqualsWithDelta(-58.411, (float) $registro->longitude, 0.0001);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'geocode')
            && str_contains(urldecode($r->url()), 'Av. Santa Fe 3200, Palermo, Ciudad Autónoma de Buenos Aires, Argentina'));
    }

    public function test_con_coordenadas_del_buscador_no_se_llama_a_google(): void
    {
        Http::fake();

        $this->registrar(['latitude' => -34.6037, 'longitude' => -58.3816])->assertOk();

        Http::assertNothingSent();
        $this->assertEqualsWithDelta(-34.6037, (float) LocalRegistration::sole()->latitude, 0.0001);
    }

    public function test_una_ubicacion_fuera_de_caba_se_rechaza(): void
    {
        // La Plata
        $this->registrar(['latitude' => -34.9214, 'longitude' => -57.9545])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('direccion')
            ->assertJsonPath('errors.direccion.0', 'La dirección tiene que estar en CABA.');
    }

    public function test_si_google_ubica_la_direccion_fuera_de_caba_se_guarda_sin_coordenadas(): void
    {
        $this->fakeGoogle(-34.9214, -57.9545);

        $this->registrar()->assertOk();

        $this->assertNull(LocalRegistration::sole()->latitude);
    }

    public function test_si_google_no_responde_la_solicitud_se_guarda_igual(): void
    {
        Http::fake(['maps.googleapis.com/*' => Http::response(null, 500)]);

        $this->registrar()->assertOk();

        $this->assertNull(LocalRegistration::sole()->latitude);
    }

    public function test_coordenada_sola_sin_la_otra_se_rechaza(): void
    {
        $this->registrar(['latitude' => -34.6037])->assertUnprocessable()->assertJsonValidationErrors('longitude');
    }

    public function test_limites_de_caba(): void
    {
        $this->assertTrue(CabaBounds::contains(-34.6037, -58.3816)); // Obelisco
        $this->assertTrue(CabaBounds::contains(-34.5453, -58.4498)); // Núñez
        $this->assertFalse(CabaBounds::contains(-34.9214, -57.9545)); // La Plata
        $this->assertFalse(CabaBounds::contains(-34.4708, -58.5286)); // San Isidro
    }

    public function test_el_formulario_no_pide_latitud_ni_longitud(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringNotContainsString('>Latitud<', $html);
        $this->assertStringNotContainsString('>Longitud<', $html);
        $this->assertStringNotContainsString('Coordenadas GPS', $html);
        $this->assertStringContainsString('<input type="hidden" id="f-latitude"', $html);
    }

    public function test_con_clave_web_el_formulario_carga_el_buscador_de_google(): void
    {
        config(['services.google.maps_browser_key' => 'browser-key-123']);

        $this->get('/')->assertOk()
            ->assertSee('maps.googleapis.com/maps/api/js', false)
            ->assertSee('browser-key-123', false);
    }

    public function test_sin_clave_web_el_formulario_funciona_sin_buscador(): void
    {
        config(['services.google.maps_browser_key' => null]);

        $this->get('/')->assertOk()->assertDontSee('maps.googleapis.com/maps/api/js', false);
    }

    public function test_si_google_la_ubica_en_provincia_aunque_sea_al_lado_de_caba_se_guarda_sin_coordenadas(): void
    {
        // Piñeyro (Avellaneda) cae dentro del rectángulo de CABA: se usa la provincia que informa Google.
        Http::fake(['maps.googleapis.com/*' => Http::response([
            'status' => 'OK',
            'results' => [[
                'geometry' => ['location' => ['lat' => -34.668, 'lng' => -58.383]],
                'address_components' => [['long_name' => 'Provincia de Buenos Aires', 'types' => ['administrative_area_level_1', 'political']]],
            ]],
        ])]);

        $this->registrar(['direccion' => 'Avenida Santa Fe 3200'])->assertOk();

        $this->assertNull(LocalRegistration::sole()->latitude);
    }

    public function test_con_buscador_el_barrio_no_se_elige_a_mano(): void
    {
        config(['services.google.maps_browser_key' => 'browser-key-123']);

        $this->get('/')->assertOk()->assertSee('<select id="f-localidad" name="localidad" disabled', false);
    }

    public function test_sin_buscador_el_barrio_se_elige_a_mano(): void
    {
        config(['services.google.maps_browser_key' => null]);

        $this->get('/')->assertOk()->assertSee('<select id="f-localidad" name="localidad">', false);
    }

    public function test_si_se_geocodifica_el_barrio_lo_define_google(): void
    {
        Http::fake(['maps.googleapis.com/*' => Http::response(['status' => 'OK', 'results' => [[
            'geometry' => ['location' => ['lat' => -34.6254, 'lng' => -58.4122]],
            'address_components' => [
                ['long_name' => 'Boedo', 'types' => ['sublocality_level_1', 'sublocality', 'political']],
                ['long_name' => 'Ciudad Autónoma de Buenos Aires', 'types' => ['administrative_area_level_1', 'political']],
            ],
        ]]])]);

        $this->registrar(['direccion' => 'Av. San Juan 3500', 'localidad' => 'Palermo'])->assertOk();

        $this->assertSame('Boedo', LocalRegistration::first()->localidad);
    }

    public function test_el_pin_del_mapa_no_se_puede_arrastrar(): void
    {
        // La ubicación sale solo de la dirección elegida: mover el pin a mano
        // dejaría coordenadas que no coinciden con la dirección ni el barrio.
        config(['services.google.maps_browser_key' => 'browser-key-123']);

        $this->get('/')->assertOk()
            ->assertDontSee('gmpDraggable: true', false)
            ->assertDontSee('arrastralo', false);
    }
}
