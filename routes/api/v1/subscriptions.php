<?php

use App\Http\Controllers\Api\SubscriptionsController;
use App\Http\Middleware\VerifyMercadoPagoSignature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

Route::prefix('subscriptions')
    ->group(function () {

        // POST /api/v1/subscriptions/webhook/mercado-pago
        Route::post('/webhook/mercado-pago', [SubscriptionsController::class, 'mercadoPagoWebhook'])
            ->middleware(VerifyMercadoPagoSignature::class)
            ->name('subscriptions.webhook.mercado-pago');

        // ─────────────────────────────────────────────────────────────────────
        // Retorno de Mercado Pago (back_urls). El dueño de local paga desde el
        // panel Filament ("app"), así que el puente redirige ahí directamente.
        // GET /api/v1/subscriptions/mp-return?status=...&subscription_id=...
        // ─────────────────────────────────────────────────────────────────────
        Route::get('/mp-return', function (Request $request) {
            // MP agrega su propio ?status=approved|rejected|... a la back_url y
            // pisa el nuestro, así que se aceptan los dos vocabularios.
            $status = match ($request->query('status')) {
                'success', 'approved' => 'success',
                'failure', 'rejected' => 'failure',
                default => 'pending',
            };
            $subscriptionId = $request->query('subscription_id');

            Log::info('MercadoPago retorno desde checkout de suscripción', [
                'status' => $status,
                'subscription_id' => $subscriptionId,
            ]);

            // MP vuelve por el host público (ngrok), pero la sesión del panel está en APP_URL:
            // se arma la URL del panel con APP_URL para no pedir login de nuevo.
            $path = route('filament.app.pages.suscripcion', ['status' => $status], absolute: false);

            return redirect()->away(rtrim((string) config('app.url'), '/').$path);
        })->name('subscriptions.mp-return');

        Route::get('/plans', [SubscriptionsController::class, 'plans']);

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/me', [SubscriptionsController::class, 'me']);
            Route::post('/subscribe', [SubscriptionsController::class, 'subscribe']);
        });
    });
