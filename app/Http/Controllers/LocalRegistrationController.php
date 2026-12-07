<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreLocalRegistrationRequest;
use App\Models\LocalRegistration;
use App\Services\LocalRegistrationAdminNotifier;
use Illuminate\Http\JsonResponse;

class LocalRegistrationController extends Controller
{
    /**
     * CU015 - Registrar local de masajes: crea la solicitud pendiente y avisa a los admins (paso 7).
     */
    public function store(StoreLocalRegistrationRequest $request, LocalRegistrationAdminNotifier $notifier): JsonResponse
    {
        $registration = LocalRegistration::create($request->validated());

        $notifier->notify($registration);

        return response()->json(['message' => 'Registro exitoso']);
    }
}
