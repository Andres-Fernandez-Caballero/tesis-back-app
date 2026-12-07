<?php

use App\Http\Controllers\Api\AuthenticationController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')
        //->middleware('')
        ->group(function () {
    Route::post('register/client', [AuthenticationController::class, 'registerClient'])
        ->middleware('throttle:10,1')
        ->name('auth.register.client');
    
    // @deprecated, use register/client instead
    Route::post('register/therapist', [AuthenticationController::class, 'registerTherapist'])->name('auth.register.therapist');
    
    // Límite de intentos: evita fuerza bruta sobre contraseñas y abuso del mail de recuperación
    Route::post('/login', [AuthenticationController::class, 'login'])
        ->middleware('throttle:5,1')
        ->name('auth.login');
    Route::post('forgot-password', [AuthenticationController::class, 'forgotPassword'])
        ->middleware('throttle:5,1')
        ->name('auth.forgot-password');
    Route::post('/logout', [AuthenticationController::class, 'logout'])
        ->middleware('auth:sanctum')
        ->name('auth.logout');
    });
    