<?php

namespace App\Services\Geo;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Dirección + barrio de CABA → coordenadas, con la Geocoding API de Google
 * (clave del servidor, GOOGLE_MAPS_API_KEY). Devuelve null si no hay clave,
 * si Google no responde o si el resultado cae fuera de CABA: nunca corta el
 * flujo que lo llama.
 */
class GoogleGeocoder
{
    /** @return array{lat: float, lng: float, barrio: ?string}|null */
    public function geocode(?string $direccion, ?string $barrio): ?array
    {
        $key = config('services.google.maps_api_key');

        if (! $key || blank($direccion)) {
            return null;
        }

        $address = implode(', ', array_filter([
            trim($direccion), $barrio, 'Ciudad Autónoma de Buenos Aires', 'Argentina',
        ]));

        try {
            $data = Http::timeout(8)->get('https://maps.googleapis.com/maps/api/geocode/json', [
                'address' => $address,
                'components' => 'country:AR',
                'key' => $key,
            ])->json();
        } catch (\Throwable $e) {
            Log::warning('Geocoding: Google no respondió', ['address' => $address, 'error' => $e->getMessage()]);

            return null;
        }

        $result = ($data['status'] ?? null) === 'OK' ? ($data['results'][0] ?? null) : null;
        $location = $result['geometry']['location'] ?? null;

        if (! $location || ! CabaBounds::contains((float) $location['lat'], (float) $location['lng'])
            || ! $this->isCaba($result['address_components'] ?? [])) {
            Log::info('Geocoding: sin resultado en CABA', ['address' => $address, 'status' => $data['status'] ?? null]);

            return null;
        }

        return [
            'lat' => (float) $location['lat'],
            'lng' => (float) $location['lng'],
            'barrio' => $this->barrio($result['address_components'] ?? []),
        ];
    }

    /** Barrio oficial de CABA según Google (sublocality o neighborhood), o null. */
    private function barrio(array $components): ?string
    {
        foreach (['sublocality_level_1', 'sublocality', 'neighborhood'] as $type) {
            foreach ($components as $component) {
                if (in_array($type, $component['types'] ?? [], true)
                    && ($barrio = \App\Support\BarriosCaba::match($component['long_name'] ?? null))) {
                    return $barrio;
                }
            }
        }

        return null;
    }

    /**
     * El rectángulo de CABA incluye partes del conurbano (Avellaneda, Vicente López):
     * si Google informa la provincia, tiene que ser la Ciudad.
     */
    private function isCaba(array $components): bool
    {
        foreach ($components as $component) {
            if (in_array('administrative_area_level_1', $component['types'] ?? [], true)) {
                return str_contains(mb_strtolower($component['long_name'] ?? ''), 'ciudad autónoma');
            }
        }

        return true; // sin provincia en la respuesta, alcanza con el rectángulo
    }
}
