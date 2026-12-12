<?php

use Illuminate\Support\Facades\Route;

Route::prefix('notifications')
    ->group(function () {
        // Solo admin (antes era pública: cualquiera podía mandar notificaciones a cualquier usuario)
        Route::post('/send-notification', [\App\Http\Controllers\Api\NotificationController::class, 'sendNotification'])
            ->middleware(['auth:sanctum', 'role:admin']);

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\NotificationController::class, 'getNotifications']);
            Route::get('/unread', [\App\Http\Controllers\Api\NotificationController::class, 'getUnreadNotifications']);
            Route::patch('/read-all', [\App\Http\Controllers\Api\NotificationController::class, 'markAllAsRead']);
            Route::patch('/{id}/read', [\App\Http\Controllers\Api\NotificationController::class, 'markAsRead']);
            Route::post('/register-token', [\App\Http\Controllers\Api\NotificationController::class, 'registerToken']);
            Route::get('/unread/count', [\App\Http\Controllers\Api\NotificationController::class, 'countNotRead']);
            // Campanita: borrar un aviso o todos (igual que en los paneles)
            Route::delete('/', [\App\Http\Controllers\Api\NotificationController::class, 'destroyAll']);
            Route::delete('/{id}', [\App\Http\Controllers\Api\NotificationController::class, 'destroy']);
        });
    });
