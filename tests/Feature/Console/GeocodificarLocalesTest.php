<?php

namespace Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU013 — mapa de locales. `locals:geocode` ubica en el mapa los locales sin
 * coordenadas con el mismo servicio que el registro (dirección + barrio de
 * CABA). Flujo alternativo: si Google lo ubica fuera de CABA, no se guarda.
 */
class GeocodificarLocalesTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.maps_api_key' => 'server-key']);
        $this->crearEscenario();
        $this->local->update(['direccion' => 'Av. Santa Fe 3200', 'localidad' => 'Palermo', 'latitude' => null, 'longitude' => null]);
    }

    private function fakeGoogle(float $lat, float $lng): void
    {
        Http::fake(['maps.googleapis.com/*' => Http::response([
            'status' => 'OK',
            'results' => [['geometry' => ['location' => ['lat' => $lat, 'lng' => $lng]]]],
        ])]);
    }

    public function test_ubica_los_locales_sin_coordenadas(): void
    {
        $this->fakeGoogle(-34.589, -58.410);

        $this->artisan('locals:geocode')->assertSuccessful();

        $this->assertEqualsWithDelta(-34.589, (float) $this->local->fresh()->latitude, 0.0001);
        Http::assertSent(fn ($r) => str_contains(urldecode($r->url()), 'Av. Santa Fe 3200, Palermo, Ciudad Autónoma de Buenos Aires'));
    }

    public function test_no_guarda_una_ubicacion_fuera_de_caba(): void
    {
        $this->fakeGoogle(-34.9214, -57.9545); // La Plata

        $this->artisan('locals:geocode')->assertSuccessful();

        $this->assertNull($this->local->fresh()->latitude);
    }

    public function test_dry_run_no_guarda(): void
    {
        $this->fakeGoogle(-34.589, -58.410);

        $this->artisan('locals:geocode --dry-run')->assertSuccessful();

        $this->assertNull($this->local->fresh()->latitude);
    }
}
