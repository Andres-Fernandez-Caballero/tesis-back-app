<?php

namespace App\Services\User;

use App\Mail\PasswordResetCodeMail;
use App\Models\Users\PasswordResetCode;
use App\Repositories\UserRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * CU004 "Recuperar contraseña" para la app móvil: código de 6 dígitos por mail.
 *
 * - Se guarda solo el hash del código, con vencimiento y contador de intentos.
 * - Pedir un código nuevo reemplaza al anterior.
 * - Nunca se revela si el email está registrado.
 */
class PasswordResetCodeService
{
    public const EXPIRES_IN_MINUTES = 15;

    public const MAX_ATTEMPTS = 5;

    public const INVALID_CODE_MESSAGE = 'El código es incorrecto o venció. Pedí uno nuevo.';

    public function __construct(
        protected readonly UserRepository $userRepository,
    ) {}

    public function sendCode(string $email): void
    {
        $user = $this->userRepository->findByEmail($email);

        if (! $user) {
            return;
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        PasswordResetCode::updateOrCreate(
            ['email' => $user->email],
            [
                'code_hash' => Hash::make($code),
                'attempts' => 0,
                'expires_at' => now()->addMinutes(self::EXPIRES_IN_MINUTES),
            ],
        );

        try {
            Mail::to($user->email)->send(new PasswordResetCodeMail($user, $code, self::EXPIRES_IN_MINUTES));
        } catch (\Throwable $e) {
            // No se le muestra el error al cliente para no revelar que el email existe.
            Log::error('No se pudo enviar el código de recuperación de contraseña', [
                'user_id' => $user->id,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @throws ValidationException si el código no existe, venció, superó los intentos o es incorrecto.
     */
    public function resetPassword(string $email, string $code, string $password): void
    {
        $resetCode = PasswordResetCode::where('email', $email)->first();

        if (! $resetCode || $resetCode->isExpired() || $resetCode->attempts >= self::MAX_ATTEMPTS) {
            $resetCode?->delete();
            $this->failInvalidCode();
        }

        // Fase 4 (M5): se "gasta" el intento en la base de forma atómica ANTES de comparar el código,
        // así varios requests en paralelo no pueden probar más de MAX_ATTEMPTS códigos.
        $reservado = PasswordResetCode::whereKey($resetCode->getKey())
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->increment('attempts');

        if ($reservado === 0) {
            $resetCode->delete();
            $this->failInvalidCode();
        }

        if (! Hash::check($code, $resetCode->code_hash)) {
            if ($resetCode->fresh()?->attempts >= self::MAX_ATTEMPTS) {
                $resetCode->delete();
            }
            $this->failInvalidCode();
        }

        $user = $this->userRepository->findByEmail($email);

        if (! $user) {
            $resetCode->delete();
            $this->failInvalidCode();
        }

        DB::transaction(function () use ($user, $password, $resetCode) {
            // El cast 'hashed' del modelo User se encarga del hash.
            $user->forceFill([
                'password' => $password,
                'must_change_password' => false,
            ])->save();

            // Cierra la sesión en todos los dispositivos (tokens Sanctum).
            $user->tokens()->delete();

            $resetCode->delete();
        });
    }

    private function failInvalidCode(): never
    {
        throw ValidationException::withMessages([
            'code' => self::INVALID_CODE_MESSAGE,
        ]);
    }
}
