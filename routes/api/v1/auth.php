<?php

use App\Http\Controllers\Api\AuthenticationController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')
        // ->middleware('')
    ->group(function () {
        Route::post('register/client', [AuthenticationController::class, 'registerClient'])
            ->middleware('throttle:10,1,register')
            ->name('auth.register.client');

        // register/therapist eliminado (auditoría): era público y creaba cuentas con rol
        // masajista que entraban a /app. Los masajistas los da de alta el local (CU014).

        // Límite de intentos: evita fuerza bruta sobre contraseñas y abuso del mail de recuperación
        Route::post('/login', [AuthenticationController::class, 'login'])
            ->middleware(['throttle:5,1,login', 'throttle:credenciales-por-email'])
            ->name('auth.login');
        // CU004: recuperar contraseña con código de 6 dígitos por mail.
        // Cada endpoint tiene su propio contador (prefijo) para no compartir el límite con /login.
        Route::post('forgot-password', [AuthenticationController::class, 'forgotPassword'])
            ->middleware(['throttle:5,1,forgot-password', 'throttle:credenciales-por-email'])
            ->name('auth.forgot-password');
        Route::post('reset-password', [AuthenticationController::class, 'resetPassword'])
            ->middleware(['throttle:5,1,reset-password', 'throttle:credenciales-por-email'])
            ->name('auth.reset-password');
        Route::post('/logout', [AuthenticationController::class, 'logout'])
            ->middleware('auth:sanctum')
            ->name('auth.logout');
    });
