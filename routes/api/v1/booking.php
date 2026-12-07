<?php

use App\Http\Controllers\Api\AnnoucementController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\ReviewController;
use Illuminate\Support\Facades\Route;

Route::prefix('bookings')->group(function () {
    Route::middleware('auth:sanctum')->group(function () {
        // @deprecated (M6): responde 410, usar POST /locals/{local}/bookings
        Route::post('/', [BookingController::class, 'store'])->name('bookings.store');
        Route::get('/client', [BookingController::class, 'showClientBookings'])->name('bookings.client');
        Route::post('/{booking}/review', [ReviewController::class, 'store'])->name('bookings.review.store');
        // Polling: el cliente consulta el estado de pago de una reserva
        Route::get('/{booking}/payment-status', [BookingController::class, 'paymentStatus'])->name('bookings.payment-status');
        // Abandono: el cliente cerró el checkout sin pagar → cancelar la reserva
        Route::post('/{booking}/cancel-pending', [BookingController::class, 'cancelPending'])->name('bookings.cancel-pending');
        // El cliente cancela un turno ya confirmado/pendiente — con reembolso manual si estaba pago
        Route::post('/{booking}/cancel', [BookingController::class, 'cancel'])->name('bookings.cancel');
        // El cliente reprograma un turno confirmado y pago
        Route::post('/{booking}/reschedule', [BookingController::class, 'reschedule'])->name('bookings.reschedule');
    });

    // Solo admin (antes era pública y listaba todas las reservas del sistema)
    Route::get('/', [BookingController::class, 'index'])
        ->middleware(['auth:sanctum', 'role:admin'])
        ->name('bookings.index');
});