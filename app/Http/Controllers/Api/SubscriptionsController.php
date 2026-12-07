<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Subscriptions\Plan;
use App\Services\Payments\MercadoPagoWebhookHandler;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class SubscriptionsController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptionService,
    ) {}

    // ─────────────────────────────────────────────────────────────────────────
    // GET /api/v1/subscriptions/plans
    // ─────────────────────────────────────────────────────────────────────────
    public function plans(): JsonResponse
    {
        return response()->json(['data' => Plan::active()->get()]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GET /api/v1/subscriptions/me
    // ─────────────────────────────────────────────────────────────────────────
    public function me(Request $request): JsonResponse
    {
        $local = $request->user()->local;

        if (! $local) {
            return response()->json(['message' => 'El usuario no tiene un local asociado.'], 404);
        }

        return response()->json(['data' => $local->subscription?->load('plan')]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // POST /api/v1/subscriptions/subscribe  { plan_id }
    // Da de alta (o reutiliza) la suscripción del local y devuelve la URL de pago.
    // ─────────────────────────────────────────────────────────────────────────
    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
        ]);

        $local = $request->user()->local;

        if (! $local) {
            return response()->json(['message' => 'El usuario no tiene un local asociado.'], 404);
        }

        $plan = Plan::findOrFail($data['plan_id']);

        $subscription = $this->subscriptionService->subscribe($local, $plan);

        if ($subscription->isActive()) {
            return response()->json(['message' => 'La suscripción ya está activa.'], 400);
        }

        $result = $this->subscriptionService->createPaymentIntent($subscription);

        return response()->json([
            'message'     => 'Payment initiated',
            'payment_url' => $result['init_point'],
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // POST /api/v1/subscriptions/webhook/mercado-pago
    // Mismo formato y validaciones que el webhook de reservas (C4/M1): solo
    // acepta pagos con external_reference de suscripción (o formato viejo
    // con la preference registrada) y con monto suficiente.
    // Responde 200 salvo firma inválida, para evitar reintentos de MP.
    // ─────────────────────────────────────────────────────────────────────────
    public function mercadoPagoWebhook(Request $request, MercadoPagoWebhookHandler $handler): JsonResponse
    {
        [$type, $resourceId] = MercadoPagoWebhookHandler::notificationFrom($request);
        Log::info('MercadoPago webhook de suscripción recibido', ['type' => $type, 'id' => $resourceId]);

        try {
            $status = $handler->handleSubscriptionNotification($type, $resourceId);
        } catch (\Throwable $e) {
            Log::error('MercadoPago webhook de suscripción: error procesando notificación', [
                'type'  => $type,
                'id'    => $resourceId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $status = 'error';
        }

        return response()->json(['status' => $status], 200);
    }
}
