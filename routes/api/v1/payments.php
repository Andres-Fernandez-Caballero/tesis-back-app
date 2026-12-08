<?php

use App\Http\Controllers\Api\PaymentsController;
use App\Http\Middleware\VerifyMercadoPagoSignature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

Route::prefix('payments')
    ->group(function () {

        // POST /api/v1/payments/webhook/mercado-pago
        Route::post('/webhook/mercado-pago', [PaymentsController::class, 'mercadoPagoWebhook'])
            ->middleware(VerifyMercadoPagoSignature::class)
            ->name('payments.webhook.mercado-pago');

        // ─────────────────────────────────────────────────────────────────────
        // Retorno de Mercado Pago (back_urls)
        // GET /api/v1/payments/mp-return?status=...&booking_id=...
        //
        // MP redirige aquí después del checkout. Como la app usa el external
        // browser de Expo, esta URL es sólo un puente — simplemente devuelve
        // un JSON que el AppState listener del frontend puede ignorar.
        // El estado real se consulta con el endpoint de polling.
        // ─────────────────────────────────────────────────────────────────────

        // MP redirige aquí tras el checkout web. El backend reenvía al frontend
        // con los mismos query params — así back_url siempre apunta a una URL
        // pública (el backend) y funciona en cualquier entorno (incluso localhost).
        Route::get('/mp-return', function (Request $request) {
            // Fase 4 (B2): solo estados conocidos y un id numérico (nada de arrays ni texto libre).
            // MP agrega su propio status (approved, rejected, in_process) que pisa al nuestro.
            $status = match ($request->query('status')) {
                'success', 'approved' => 'success',
                'failure', 'rejected' => 'failure',
                default => 'pending',
            };
            $bookingId = is_string($request->query('booking_id')) && ctype_digit($request->query('booking_id'))
                ? (int) $request->query('booking_id')
                : null;

            Log::info('MercadoPago retorno desde checkout', [
                'status' => $status,
                'booking_id' => $bookingId,
            ]);

            // App (Expo Go o build): volver a la URL de retorno que mandó al pagar.
            $payment = $bookingId
                ? \App\Models\Payments\Payment::query()
                    ->whereHas('transaction', fn ($q) => $q->where('booking_id', $bookingId))
                    ->latest('id')
                    ->first()
                : null;
            $returnUrl = $payment?->payment_data['return_url'] ?? null;

            if (\App\Services\Payments\AppReturnUrl::isAllowed($returnUrl)) {
                return redirect()->away(\App\Services\Payments\AppReturnUrl::withResult($returnUrl, $status, $bookingId));
            }

            $frontendUrl = config('app.frontend_url', config('app.url'));

            return redirect(rtrim($frontendUrl, '/').'/payment-callback?'.http_build_query(['status' => $status, 'booking_id' => $bookingId]));
        })->name('payments.mp-return');

        // ─────────────────────────────────────────────────────────────────────
        // Rutas autenticadas heredadas
        // ─────────────────────────────────────────────────────────────────────

        Route::middleware('auth:sanctum')->group(function () {
            /* create payment intent genera un payment abstracto en el sistema
            y devuelve un PaymentResult con init_point para redirigir al checkout.
            */
            Route::post('/create-payment-intent', [PaymentsController::class, 'createPaymentIntent'])
                ->name('payments.create_payment_intent');

            Route::get('/transactions', function () {
                return response()->json(['message' => 'Próximamente.']);
            });
            Route::get('/{transaction_id}', function ($transaction_id) {
                return response()->json(['message' => 'Próximamente.', 'id' => $transaction_id]);
            });
        });
    });
