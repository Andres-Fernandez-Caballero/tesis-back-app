<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Users\ForgotPasswordRequest;
use App\Http\Requests\Users\LoginRequest;
use App\Http\Requests\Users\RegisterUserClientRequest;
use App\Http\Requests\Users\RegisterUserTherapistRequest;
use App\Http\Requests\Users\ResetPasswordRequest;
use App\Http\Resources\UserLoguedResource;
use App\Services\User\AuthenticationManagementService;
use App\Services\User\PasswordResetCodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class AuthenticationController extends Controller
{

    public function __construct(
        protected readonly AuthenticationManagementService $service
    ) {}

    /**
     * Register a new user type client or therapist
     * @param \App\Http\Requests\Users\RegisterUserClientRequest $request
     * @return JsonResponse|mixed
     */
    public function registerClient(RegisterUserClientRequest $request): JsonResponse
    {
        $token = $this->service->registerUser($request->validated(), Role::CLIENT);
        $dataUser = clone Auth::user();
        $dataUser->token = $token;

        return response()->json(new UserLoguedResource($dataUser), 201);
    }

    /**
     * Register a new user type client or therapist
     * @param \App\Http\Requests\Users\RegisterUserTherapistRequest $request
     * @return JsonResponse|mixed
     */
    public function registerTherapist(RegisterUserTherapistRequest $request): JsonResponse
    {
        $token = $this->service->registerUser($request->validated(), Role::MASSAGE_THERAPIST);
        $dataUser = clone Auth::user();
        $dataUser->token = $token;

        return response()->json(new UserLoguedResource($dataUser), 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        try {
            $token = $this->service->login($request->validated());

            if (Auth::user()->state instanceof \App\Models\Users\States\BannedUserState) {
                Auth::user()->tokens()->delete();
                return response()->json(['message' => 'Tu cuenta está bloqueada. Contactá a soporte.'], 403);
            }

            $dataUser = clone Auth::user();
            $dataUser->token = $token;
            return response()->json(new UserLoguedResource($dataUser));
        } catch (\Exception $e) {
            Log::error('Fallo de login', [
                'email' => $request->input('email'),
                'exception' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Credenciales incorrectas. Verificá tu email y contraseña.'], 401);
        }
    }

    public function logout(Request $request): JsonResponse
    {
        // ignorar error si aparece es el editor
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'logout ok'], 200);
    }

    /**
     * CU004: envía por mail un código de 6 dígitos para recuperar la contraseña.
     * Responde siempre lo mismo para no revelar qué emails están registrados.
     */
    public function forgotPassword(ForgotPasswordRequest $request, PasswordResetCodeService $passwordResetCodes): JsonResponse
    {
        $passwordResetCodes->sendCode($request->validated('email'));

        return response()->json([
            'message' => 'Si el email está registrado, te enviamos un código para recuperar tu contraseña.',
        ]);
    }

    /**
     * CU004: cambia la contraseña con el código recibido por mail y revoca los tokens existentes.
     */
    public function resetPassword(ResetPasswordRequest $request, PasswordResetCodeService $passwordResetCodes): JsonResponse
    {
        $passwordResetCodes->resetPassword(
            $request->validated('email'),
            $request->validated('code'),
            $request->validated('password'),
        );

        return response()->json([
            'message' => 'Tu contraseña se actualizó. Ya podés iniciar sesión con la nueva.',
        ]);
    }
}
