<?php

use App\Http\Controllers\Api\TherapistPortalController;
use App\Http\Middleware\EnsureTherapistCanManageBookings;
use Illuminate\Support\Facades\Route;

// App del masajista: las mismas acciones que en el portal /app.
Route::prefix('therapist')
    ->middleware(['auth:sanctum', 'role:massage_therapist'])
    ->group(function () {
        Route::get('/me', [TherapistPortalController::class, 'me'])->name('therapist.me');
        Route::post('/password', [TherapistPortalController::class, 'password'])
            ->middleware('throttle:10,1')
            ->name('therapist.password');

        Route::middleware(EnsureTherapistCanManageBookings::class)->group(function () {
            Route::get('/bookings', [TherapistPortalController::class, 'bookings'])->name('therapist.bookings');
            Route::post('/bookings/{booking}/complete', [TherapistPortalController::class, 'complete'])->name('therapist.bookings.complete');
            Route::post('/bookings/{booking}/cancel', [TherapistPortalController::class, 'cancel'])->name('therapist.bookings.cancel');
            Route::post('/photo', [TherapistPortalController::class, 'photo'])->name('therapist.photo');
        });
    });
