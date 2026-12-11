<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreLocalRegistrationRequest;
use App\Models\LocalRegistration;
use App\Services\Geo\GoogleGeocoder;
use App\Services\LocalRegistrationAdminNotifier;
use Illuminate\Http\JsonResponse;

class LocalRegistrationController extends Controller
{
    /**
     * CU015 - Registrar local de masajes: crea la solicitud pendiente y avisa a los admins (paso 7).
     */
    public function store(StoreLocalRegistrationRequest $request, LocalRegistrationAdminNotifier $notifier, GoogleGeocoder $geocoder): JsonResponse
    {
        $data = $request->validated();

        // Si no eligió la dirección en el buscador, se ubica en el mapa desde acá.
        if (! isset($data['latitude'], $data['longitude'])) {
            $coords = $geocoder->geocode($data['direccion'], $data['localidad']);
            $data['latitude'] = $coords['lat'] ?? null;
            $data['longitude'] = $coords['lng'] ?? null;
            // El barrio lo define la dirección, no lo que se haya elegido a mano.
            $data['localidad'] = $coords['barrio'] ?? $data['localidad'];
        }

        $registration = LocalRegistration::create($data);

        $notifier->notify($registration);

        return response()->json(['message' => 'Registro exitoso']);
    }
}
