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
    /** @return array{lat: float, lng: float}|null */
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

        $location = ($data['status'] ?? null) === 'OK' ? ($data['results'][0]['geometry']['location'] ?? null) : null;

        if (! $location || ! CabaBounds::contains((float) $location['lat'], (float) $location['lng'])) {
            Log::info('Geocoding: sin resultado en CABA', ['address' => $address, 'status' => $data['status'] ?? null]);

            return null;
        }

        return ['lat' => (float) $location['lat'], 'lng' => (float) $location['lng']];
    }
}
