<?php

namespace App\Services;

use App\Enums\BookingCancelledBy;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Payments\Payment;
use App\Models\Payments\ProcessedMercadoPagoPayment;
use App\Models\Subscriptions\Subscription;
use App\Models\Subscriptions\SubscriptionPayment;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingCompleted;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingExpired;
use App\Notifications\UserNotification;
use App\Services\Bookings\BookingCancellationService;
use App\Services\Payments\MercadoPagoReference;
use App\Services\Payments\RefundOutcome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MercadoPago\Client\MerchantOrder\MerchantOrderClient;
use MercadoPago\Client\Payment\PaymentClient;
use MercadoPago\Client\Payment\PaymentRefundClient;
use MercadoPago\Client\Preference\PreferenceClient;
use MercadoPago\Exceptions\MPApiException;
use MercadoPago\MercadoPagoConfig;

class MercadoPagoService
{
    /** Resultados de processPayment(). */
    public const PAYMENT_CONFIRMED = 'confirmed';

    public const PAYMENT_REACTIVATED = 'reactivated';

    public const PAYMENT_DUPLICATE = 'duplicate';

    public const PAYMENT_SLOT_TAKEN = 'slot_taken';

    public function __construct()
    {
        MercadoPagoConfig::setAccessToken((string) config('mercadopago.access_token'));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Crea una preference de Checkout Pro y devuelve un array con la URL de pago.
    // return ['init_point', 'preference_id']
    // ─────────────────────────────────────────────────────────────────────────

    public function createPreference(Booking $booking, string $platform = 'web'): array
    {
        MercadoPagoConfig::setAccessToken((string) config('mercadopago.access_token'));

        $mobileScheme = config('mercadopago.mobile_scheme', 'bodyfix');
        $bookingId    = $booking->id;

        // Native: openAuthSessionAsync detecta el redirect al scheme y cierra el browser.
        // Web: redirige a la URL del frontend configurada en FRONTEND_URL.
        if ($platform === 'native') {
            $backUrls = [
                'success' => "{$mobileScheme}://payment-callback?status=success&booking_id={$bookingId}",
                'failure' => "{$mobileScheme}://payment-callback?status=failure&booking_id={$bookingId}",
                'pending' => "{$mobileScheme}://payment-callback?status=pending&booking_id={$bookingId}",
            ];
        } else {
            // back_url apunta al backend (siempre público) que luego redirige al frontend.
            // Esto evita que MP rechace URLs de localhost en desarrollo.
            $backUrls = [
                'success' => $this->publicRoute('payments.mp-return', ['status' => 'success', 'booking_id' => $bookingId]),
                'failure' => $this->publicRoute('payments.mp-return', ['status' => 'failure', 'booking_id' => $bookingId]),
                'pending' => $this->publicRoute('payments.mp-return', ['status' => 'pending', 'booking_id' => $bookingId]),
            ];
        }

        $payload = [
            'items' => [[
                'id'          => 'booking_' . $bookingId,
                'title'       => "Booking #{$bookingId}",
                'quantity'    => 1,
                'unit_price'  => (float) $booking->transaction->amount,
                'currency_id' => 'ARS',
            ]],
            'notification_url'   => $this->publicRoute('payments.webhook.mercado-pago'),
            // Prefijo para que el pago no se pueda usar en el webhook de suscripciones (C4).
            'external_reference' => MercadoPagoReference::forBooking($bookingId),
            'back_urls'          => $backUrls,
            'auto_return'        => 'approved',
        ];

        Log::debug('MercadoPagoService: payload para crear preference', ['payload' => $payload]);

        try {
            $preference = $this->preferenceClient()->create($payload);
        } catch (\MercadoPago\Exceptions\MPApiException $e) {
            // Loguear la respuesta completa de MP para diagnóstico
            $apiResponse = $e->getApiResponse();
            Log::error('MercadoPagoService: error creando preference', [
                'status_code'   => $apiResponse?->getStatusCode(),
                'response_body' => $apiResponse?->getContent(),
                'payload_sent'  => $payload,
            ]);
            throw $e;
        }
        Log::debug('MercadoPagoService: preference CREADA', [
            'preference_id' => $preference->id,
            'notification_url' => $preference->notification_url,
            'external_reference' => $preference->external_reference,
            'init_point'    => $preference->init_point,
            'sandbox_init_point' => $preference->sandbox_init_point,
        ]);
        // En sandbox usar sandbox_init_point; en producción usar init_point
        $isSandbox = config('mercadopago.sandbox');
        $url = $isSandbox ? $preference->sandbox_init_point : $preference->init_point;

        if (empty($url)) {
            Log::warning('MercadoPagoService: init_point vacío', [
                'sandbox'    => $isSandbox,
                'preference' => (array) $preference,
            ]);
            // Fallback: si sandbox_init_point está vacío, intentar con init_point
            $url = $preference->init_point ?? '';
        }

        return [
            'init_point' => $url,
            'preference_id' => $preference->id,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Obtiene una merchant order de MP por su ID.
    // La order agrupa los pagos asociados a una preference.
    // ─────────────────────────────────────────────────────────────────────────

    public function getMerchantOrderById(int $orderId): ?object
    {
        try {
            $client = new MerchantOrderClient();
            return $client->get($orderId);
        } catch (\Throwable $e) {
            Log::warning("MercadoPagoService: error obteniendo merchant order #{$orderId}", [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Obtiene un pago de MP por su ID.
    // ─────────────────────────────────────────────────────────────────────────

    public function getPaymentById(int $paymentId): ?object
    {
        try {
            $client = new PaymentClient();
            return $client->get($paymentId);
        } catch (\Throwable $e) {
            Log::warning("MercadoPagoService: error obteniendo payment #{$paymentId}", [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Aplica un pago APROBADO de MP a una reserva (CU003). El webhook ya validó
    // que el pago corresponde a esta reserva y que el monto alcanza.
    //
    // Idempotente (M1): cada pago de MP se aplica una sola vez. Devuelve:
    //   PAYMENT_CONFIRMED   turno confirmado; se avisa al cliente, local y masajista
    //   PAYMENT_REACTIVATED turno cancelado/expirado reactivado por pago tardío
    //   PAYMENT_SLOT_TAKEN  pago tardío con el horario ocupado o ya pasado: no se
    //                       reactiva y se reembolsa el 100%
    //   PAYMENT_DUPLICATE   ya estaba procesado: no se hace ni se avisa nada
    // ─────────────────────────────────────────────────────────────────────────

    public function processPayment(Booking $booking, Payment $successPayment, ?object $mpPayment = null): string
    {
        $mpPaymentId = isset($mpPayment->id) ? (string) $mpPayment->id : null;

        $outcome = DB::transaction(function () use ($booking, $successPayment, $mpPayment, $mpPaymentId) {
            if ($mpPaymentId !== null
                && ! ProcessedMercadoPagoPayment::claim($mpPaymentId, ProcessedMercadoPagoPayment::CONTEXT_BOOKING, $booking->id)) {
                return self::PAYMENT_DUPLICATE;
            }

            $successPayment->refresh();

            if ($successPayment->payment_status === PaymentStatus::APPROVED) {
                if ($mpPaymentId !== null && $successPayment->external_id && $successPayment->external_id !== $mpPaymentId) {
                    Log::warning("MercadoPagoService: la reserva #{$booking->id} ya tenía otro pago aprobado (posible pago doble).", [
                        'payment_id' => $successPayment->id,
                        'external_id' => $successPayment->external_id,
                        'nuevo_mp_payment_id' => $mpPaymentId,
                    ]);
                }

                return self::PAYMENT_DUPLICATE;
            }

            $successPayment->update([
                'external_id' => $mpPaymentId ?? $successPayment->external_id,
                'paid_at' => now(),
                'payment_data' => $mpPayment ? $this->paymentSnapshot($mpPayment) : $successPayment->payment_data,
            ]);
            $booking->transaction->markPaymentAsPaid($successPayment->id);

            // Ya estaba confirmado o completado: no hay nada más que hacer ni avisar.
            if ($booking->state instanceof BookingConfirmed || $booking->state instanceof BookingCompleted) {
                return self::PAYMENT_DUPLICATE;
            }

            // El turno se había cancelado/expirado (p. ej. por timeout de pago) cuando
            // llegó la confirmación de MP: solo se reactiva si el horario sigue libre
            // y todavía no pasó; si no, se reembolsa el 100% (M1).
            if ($booking->state instanceof BookingCancelled || $booking->state instanceof BookingExpired) {
                if ($booking->appointmentDateTime()->isPast() || $booking->hasScheduleConflict()) {
                    return self::PAYMENT_SLOT_TAKEN;
                }

                $booking->state->transitionTo(BookingConfirmed::class);

                return self::PAYMENT_REACTIVATED;
            }

            $booking->state->transitionTo(BookingConfirmed::class);

            return self::PAYMENT_CONFIRMED;
        });

        match ($outcome) {
            self::PAYMENT_CONFIRMED, self::PAYMENT_REACTIVATED => $this->notifyBookingConfirmed($booking, $outcome === self::PAYMENT_REACTIVATED),
            self::PAYMENT_SLOT_TAKEN => app(BookingCancellationService::class)->cancel($booking, BookingCancelledBy::SYSTEM),
            default => null,
        };

        return $outcome;
    }

    private function notifyBookingConfirmed(Booking $booking, bool $reactivated): void
    {
        $booking->loadMissing(['user', 'local.user', 'therapist.user', 'especialidad']);

        $when = "del {$booking->displayDate()} a las {$booking->displayStartTime()}";

        $booking->user?->notify(new UserNotification(
            title: 'Pago Aprobado',
            body: "¡Listo! Tu pago fue aprobado y tu turno {$when} está confirmado.",
        ));

        $clientName = trim(($booking->user?->name ?? '').' '.($booking->user?->last_name ?? '')) ?: 'Un cliente';
        $service = $booking->especialidad?->nombre ? " ({$booking->especialidad->nombre})" : '';

        $notice = $reactivated
            ? new UserNotification(
                title: 'Turno reactivado',
                body: "El turno {$when} se había cancelado por falta de pago, pero el cliente pagó y volvió a confirmarse.",
            )
            : new UserNotification(
                title: 'Nuevo turno confirmado',
                body: "{$clientName} reservó y pagó un turno {$when}{$service}.",
            );

        foreach (array_filter([$booking->local?->user, $booking->therapist?->user]) as $user) {
            $user->notify(clone $notice);
        }
    }

    /** Datos del pago de MP que conviene guardar para auditoría. */
    private function paymentSnapshot(object $mpPayment): array
    {
        return array_filter([
            'id' => $mpPayment->id ?? null,
            'status' => $mpPayment->status ?? null,
            'status_detail' => $mpPayment->status_detail ?? null,
            'transaction_amount' => $mpPayment->transaction_amount ?? null,
            'currency_id' => $mpPayment->currency_id ?? null,
            'external_reference' => $mpPayment->external_reference ?? null,
            'payment_method_id' => $mpPayment->payment_method_id ?? null,
            'date_approved' => $mpPayment->date_approved ?? null,
        ], fn ($v) => $v !== null);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Reembolsa un pago aprobado de MP: sin monto = total (R1, R2) y con monto
    // = parcial (R3). Nunca lanza excepción: devuelve el resultado para que la
    // cancelación siga y se registre el error.
    // ─────────────────────────────────────────────────────────────────────────

    public function refund(string $mpPaymentId, ?float $amount = null): RefundOutcome
    {
        if (! ctype_digit($mpPaymentId)) {
            return RefundOutcome::failure("Id de pago de Mercado Pago inválido: {$mpPaymentId}");
        }

        MercadoPagoConfig::setAccessToken((string) config('mercadopago.access_token'));

        try {
            $client = $this->refundClient();
            $refund = $amount === null
                ? $client->refundTotal((int) $mpPaymentId)
                : $client->refund((int) $mpPaymentId, round($amount, 2));

            $refundId = $refund->id ?? null;

            return RefundOutcome::success($refundId !== null ? (string) $refundId : null);
        } catch (MPApiException $e) {
            $content = $e->getApiResponse()?->getContent();
            Log::error("MercadoPagoService: MP rechazó el reembolso del pago #{$mpPaymentId}", [
                'amount' => $amount,
                'status_code' => $e->getStatusCode(),
                'response_body' => $content,
            ]);

            $detail = is_array($content) ? ($content['message'] ?? json_encode($content)) : (string) $content;

            return RefundOutcome::failure(trim("MP {$e->getStatusCode()}: {$detail}"));
        } catch (\Throwable $e) {
            Log::error("MercadoPagoService: error procesando reembolso del pago #{$mpPaymentId}", [
                'amount' => $amount,
                'error' => $e->getMessage(),
            ]);

            return RefundOutcome::failure($e->getMessage());
        }
    }

    /**
     * Clientes del SDK (son clases final): se crean acá para que los tests los
     * puedan reemplazar sin llamar a la API real.
     *
     * @return PaymentRefundClient
     */
    protected function refundClient(): object
    {
        return new PaymentRefundClient;
    }

    /** @return PreferenceClient */
    protected function preferenceClient(): object
    {
        return new PreferenceClient;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Crea una preference de Checkout Pro para el pago de una suscripción de local.
    // return ['init_point', 'preference_id']
    // ─────────────────────────────────────────────────────────────────────────

    public function createSubscriptionPreference(SubscriptionPayment $payment): array
    {
        MercadoPagoConfig::setAccessToken((string) config('mercadopago.access_token'));

        $subscriptionId = $payment->subscription_id;

        $backUrls = [
            'success' => $this->publicRoute('subscriptions.mp-return', ['status' => 'success', 'subscription_id' => $subscriptionId]),
            'failure' => $this->publicRoute('subscriptions.mp-return', ['status' => 'failure', 'subscription_id' => $subscriptionId]),
            'pending' => $this->publicRoute('subscriptions.mp-return', ['status' => 'pending', 'subscription_id' => $subscriptionId]),
        ];

        $payload = [
            'items' => [[
                'id'          => 'subscription_' . $subscriptionId,
                'title'       => 'Suscripción BodyFix — ' . $payment->period_start->format('m/Y'),
                'quantity'    => 1,
                'unit_price'  => (float) $payment->amount,
                'currency_id' => 'ARS',
            ]],
            'notification_url'   => $this->publicRoute('subscriptions.webhook.mercado-pago'),
            // Prefijo para que el pago no se pueda usar en el webhook de reservas (C4).
            'external_reference' => MercadoPagoReference::forSubscription($subscriptionId),
            'back_urls'          => $backUrls,
            'auto_return'        => 'approved',
        ];

        Log::debug('MercadoPagoService: payload para crear preference de suscripción', ['payload' => $payload]);

        try {
            $preference = $this->preferenceClient()->create($payload);
        } catch (\MercadoPago\Exceptions\MPApiException $e) {
            $apiResponse = $e->getApiResponse();
            Log::error('MercadoPagoService: error creando preference de suscripción', [
                'status_code'   => $apiResponse?->getStatusCode(),
                'response_body' => $apiResponse?->getContent(),
                'payload_sent'  => $payload,
            ]);
            throw $e;
        }

        $isSandbox = config('mercadopago.sandbox');
        $url = $isSandbox ? $preference->sandbox_init_point : $preference->init_point;

        if (empty($url)) {
            $url = $preference->init_point ?? '';
        }

        return [
            'init_point'     => $url,
            'preference_id'  => $preference->id,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Procesa el resultado de un pago aprobado para la suscripción de un local.
    // Activa la suscripción y actualiza el período vigente.
    // ─────────────────────────────────────────────────────────────────────────

    public function processSubscriptionPayment(Subscription $subscription, SubscriptionPayment $successPayment, ?object $mpPayment = null): bool
    {
        $mpPaymentId = isset($mpPayment->id) ? (string) $mpPayment->id : null;

        $processed = DB::transaction(function () use ($subscription, $successPayment, $mpPayment, $mpPaymentId) {
            // Idempotencia (M1): cada pago de MP se aplica una sola vez.
            if ($mpPaymentId !== null
                && ! ProcessedMercadoPagoPayment::claim($mpPaymentId, ProcessedMercadoPagoPayment::CONTEXT_SUBSCRIPTION, $subscription->id)) {
                return false;
            }

            $successPayment->refresh();

            if ($successPayment->status === PaymentStatus::APPROVED) {
                return false;
            }

            $successPayment->update([
                'status' => PaymentStatus::APPROVED,
                'paid_at' => now(),
                'external_id' => $mpPaymentId ?? $successPayment->external_id,
                'payment_data' => $mpPayment ? $this->paymentSnapshot($mpPayment) : $successPayment->payment_data,
            ]);

            $subscription->update([
                'status' => SubscriptionStatus::ACTIVE,
                'current_period_start' => $successPayment->period_start,
                'current_period_end' => $successPayment->period_end,
            ]);

            return true;
        });

        if ($processed) {
            $subscription->local->user?->notify(
                new UserNotification(
                    title: 'Pago de suscripción aprobado',
                    body: 'Tu suscripción fue activada correctamente. ¡Gracias por confiar en BodyFix!'
                )
            );
        }

        return $processed;
    }

    /**
     * URL absoluta de una ruta usando MP_PUBLIC_URL si está configurada, para
     * que Mercado Pago pueda alcanzar el webhook aunque el request haya
     * llegado por localhost o por la IP de la red local.
     */
    public function publicRoute(string $name, array $parameters = []): string
    {
        $base = rtrim((string) config('mercadopago.public_url'), '/');

        return $base !== ''
            ? $base . route($name, $parameters, false)
            : route($name, $parameters);
    }
}
