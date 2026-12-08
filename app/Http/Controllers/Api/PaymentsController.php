<?php

namespace App\Http\Controllers\Api;

use App\Core\UseCases\Payments\PaymentMethodFactory;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payments\CreatePaymentRequest as PaymentsCreatePaymentRequest;
use App\Models\Therapists\Booking;
use App\Services\Payments\MercadoPagoWebhookHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentsController extends Controller
{
    // ─────────────────────────────────────────────────────────────────────────
    // POST /api/v1/payments/create-payment-intent
    // Crea un Payment local y una preferencia de MP, devuelve la URL de pago
    // ─────────────────────────────────────────────────────────────────────────
    public function createPaymentIntent(PaymentsCreatePaymentRequest $request): JsonResponse
    {

        DB::beginTransaction();
        try {
            $booking = Booking::findOrFail($request->booking_id);

            if ($booking->user_id !== $request->user()->id) {
                DB::rollBack();

                return response()->json(['message' => 'Esta reserva no te pertenece.'], 403);
            }

            // CU009: solo se paga un turno que espera pago y que todavía no empezó.
            if (! $booking->state instanceof \App\Models\Therapists\States\Booking\BookingPendingPayment
                || $booking->appointmentDateTime()->lte(now())) {
                DB::rollBack();

                return response()->json(['message' => 'Este turno ya no se puede pagar.'], 422);
            }

            if (! $booking->transaction) {
                DB::rollBack();

                return response()->json(['message' => 'La reserva no tiene un pago asociado.'], 422);
            }

            if ($booking->transaction->hasApprovedPayment()) {
                DB::rollBack();

                return response()->json([
                    'message' => 'Ya existe un pago aprobado para esta reserva.',
                ], 400);
            }

            $paymentResult = PaymentMethodFactory::create($request->payment_method)
                ->processPayment(
                    booking: $booking,
                    platform: $request->input('platform', 'web'),
                    returnUrl: $request->input('return_url'),
                );
            DB::commit();

            return response()->json([
                'message' => 'Payment initiated',
                'payment_url' => $paymentResult->payment_url,
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Payment processing error', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'No se pudo procesar el pago. Por favor intentá de nuevo.',
            ], 500);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // POST /api/v1/payments/webhook/mercado-pago
    //
    // Acepta notificaciones de tipo "payment" (webhook / IPN) y "merchant_order"
    // (IPN). La firma x-signature la valida el middleware
    // VerifyMercadoPagoSignature; el pago siempre se re-consulta en MP y se
    // verifica referencia, preference y monto (ver MercadoPagoWebhookHandler).
    // Responde 200 salvo firma inválida, para evitar reintentos de MP.
    // ─────────────────────────────────────────────────────────────────────────
    public function mercadoPagoWebhook(Request $request, MercadoPagoWebhookHandler $handler): JsonResponse
    {
        [$type, $resourceId] = MercadoPagoWebhookHandler::notificationFrom($request);
        Log::info('MercadoPago webhook recibido', ['type' => $type, 'id' => $resourceId]);

        try {
            $status = $handler->handleBookingNotification($type, $resourceId);
        } catch (\Throwable $e) {
            Log::error('MercadoPago webhook: error procesando notificación', [
                'type' => $type,
                'id' => $resourceId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $status = 'error';
        }

        return response()->json(['status' => $status], 200);
    }
}
