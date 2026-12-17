<?php

namespace App\Filament\Concerns;

use App\Models\Local;
use App\Services\Geo\CabaBounds;
use App\Services\Geo\GoogleGeocoder;
use App\Support\BarriosCaba;
use Illuminate\Support\HtmlString;

/**
 * CU013/CU015: ubica la dirección del local en el mapa. Si se eligió en el
 * buscador de Google (y cae en CABA) se usan sus coordenadas y su barrio; si no,
 * se geocodifica. Lo usa la edición del local del panel del admin, que es el
 * único que puede cambiar la dirección (cambio del 17/12/2026).
 */
trait UbicaDireccionDelLocal
{
    /** Coordenadas de la dirección elegida en el buscador de Google (las setea el JS). */
    public ?float $latitudElegida = null;

    public ?float $longitudElegida = null;

    /** Barrio de la dirección elegida en el buscador (lo setea el JS). */
    public ?string $barrioElegido = null;

    /**
     * Actualiza latitud, longitud y barrio si cambió la dirección (o si el local
     * no tenía coordenadas). Devuelve false si no se pudo ubicar en el mapa.
     */
    protected function ubicarDireccion(Local $local): bool
    {
        if (! $local->isDirty('direccion') && $local->latitude) {
            return true;
        }

        $elegida = $this->latitudElegida !== null && $this->longitudElegida !== null
            && CabaBounds::contains($this->latitudElegida, $this->longitudElegida);

        $coords = $elegida
            ? ['lat' => $this->latitudElegida, 'lng' => $this->longitudElegida, 'barrio' => BarriosCaba::match($this->barrioElegido)]
            : app(GoogleGeocoder::class)->geocode($local->direccion, null); // sin el barrio viejo: puede no corresponder

        // Si Google no la encuentra, se borran las coordenadas viejas (eran de otra dirección).
        $local->latitude = $coords['lat'] ?? null;
        $local->longitude = $coords['lng'] ?? null;
        $local->localidad = $coords['barrio'] ?? $local->localidad;

        $this->latitudElegida = $this->longitudElegida = null;
        $this->barrioElegido = null;

        return $coords !== null;
    }

    /** Mapa con la ubicación del local (o la recién elegida en el buscador, antes de guardar). */
    protected function mapaDelLocal(?Local $local): string|HtmlString
    {
        if ($this->latitudElegida !== null && $this->longitudElegida !== null) {
            $lat = $this->latitudElegida;
            $lng = $this->longitudElegida;
        } else {
            $lat = $local?->latitude;
            $lng = $local?->longitude;
        }

        if (! $lat || ! $lng) {
            return 'Todavía no se pudo ubicar el local en el mapa. Revisá que la dirección tenga calle y altura.';
        }

        $q = urlencode($lat.','.$lng);

        return new HtmlString(
            '<iframe title="Ubicación del local" src="https://www.google.com/maps?q='.$q.'&z=16&output=embed" '
            .'style="width:100%;height:260px;border:0;border-radius:12px" loading="lazy"></iframe>'
            .'<p style="margin-top:.5rem;font-size:.85rem;color:#6b7280">Así ven los clientes el local en el mapa de la app.</p>'
        );
    }
}
