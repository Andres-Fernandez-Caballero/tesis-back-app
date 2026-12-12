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
use MercadoPago\Net\MPSearchRequest;

class MercadoPagoService
{
    /** Resultados de processPayment(). */
    public const PAYMENT_CONFIRMED = 'confirmed';

    public const PAYMENT_REACTIVATED = 'reactivated';

    public const PAYMENT_DUPLICATE = 'duplicate';

    public const PAYMENT_SLOT_TAKEN = 'slot_taken';

    public const PAYMENT_CANCELLED_REFUNDED = 'cancelled_refunded';

    public const PAYMENT_EXTRA_REFUNDED = 'extra_refunded';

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

        $bookingId = $booking->id;

        // Web y app: la back_url es SIEMPRE el backend público (https), porque MP
        // solo hace auto_return a URLs https. Desde ahí /payments/mp-return
        // redirige a la app (URL de retorno guardada en el pago: exp:// en Expo
        // Go, bodyfix:// en un build) o al frontend web. $platform se conserva
        // para reutilizar preferences de la misma plataforma.
        $backUrls = [
            'success' => $this->publicRoute('payments.mp-return', ['status' => 'success', 'booking_id' => $bookingId]),
            'failure' => $this->publicRoute('payments.mp-return', ['status' => 'failure', 'booking_id' => $bookingId]),
            'pending' => $this->publicRoute('payments.mp-return', ['status' => 'pending', 'booking_id' => $bookingId]),
        ];

        $payload = [
            'items' => [[
                'id' => 'booking_'.$bookingId,
                'title' => "Booking #{$bookingId}",
                'quantity' => 1,
                'unit_price' => (float) $booking->transaction->amount,
                'currency_id' => 'ARS',
            ]],
            'notification_url' => $this->publicRoute('payments.webhook.mercado-pago'),
            // Prefijo para que el pago no se pueda usar en el webhook de suscripciones (C4).
            'external_reference' => MercadoPagoReference::forBooking($bookingId),
            'back_urls' => $backUrls,
            'auto_return' => 'approved',
            // Fase 4 (revisión #4): el checkout vence cuando el cron cancela la reserva impaga,
            // así nadie paga un turno que ya se liberó.
            'expires' => true,
            'expiration_date_to' => ($booking->created_at ?? now())->copy()
                ->addMinutes(\App\Console\Commands\CancelUnpaidBookings::UNPAID_MINUTES)
                ->format('Y-m-d\TH:i:s.vP'),
        ];

        Log::debug('MercadoPagoService: payload para crear preference', ['payload' => $payload]);

        try {
            $preference = $this->preferenceClient()->create($payload);
        } catch (\MercadoPago\Exceptions\MPApiException $e) {
            // Loguear la respuesta completa de MP para diagnóstico
            $apiResponse = $e->getApiResponse();
            Log::error('MercadoPagoService: error creando preference', [
                'status_code' => $apiResponse?->getStatusCode(),
                'response_body' => $apiResponse?->getContent(),
                'payload_sent' => $payload,
            ]);
            throw $e;
        }
        Log::debug('MercadoPagoService: preference CREADA', [
            'preference_id' => $preference->id,
            'notification_url' => $preference->notification_url,
            'external_reference' => $preference->external_reference,
            'init_point' => $preference->init_point,
            'sandbox_init_point' => $preference->sandbox_init_point,
        ]);
        $url = $this->checkoutUrl($preference);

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
            $client = new MerchantOrderClient;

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
            $client = new PaymentClient;

            return $client->get($paymentId);
        } catch (\Throwable $e) {
            Log::warning("MercadoPagoService: error obteniendo payment #{$paymentId}", [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Ids de los pagos APROBADOS de una reserva, buscados en MP por su
    // external_reference ('booking:{id}'). Lo usa el polling de la app como
    // plan B del webhook. Puede lanzar excepción si MP no responde.
    // ─────────────────────────────────────────────────────────────────────────

    /** @return array<int, string> */
    public function searchApprovedBookingPaymentIds(int $bookingId): array
    {
        MercadoPagoConfig::setAccessToken((string) config('mercadopago.access_token'));

        $result = $this->paymentClient()->search(new MPSearchRequest(20, 0, [
            'external_reference' => MercadoPagoReference::forBooking($bookingId),
            'status' => 'approved',
            'sort' => 'date_created',
            'criteria' => 'desc',
        ]));

        return collect($result->results ?? [])
            ->filter(fn ($p) => data_get($p, 'status') === 'approved' && data_get($p, 'id') !== null)
            ->map(fn ($p) => (string) data_get($p, 'id'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Ids de los pagos APROBADOS de una suscripción, buscados en MP por su
     * external_reference ('subscription:{id}'). Plan B del webhook al volver
     * al panel. Puede lanzar excepción si MP no responde.
     *
     * @return array<int, string>
     */
    public function searchApprovedSubscriptionPaymentIds(int $subscriptionId): array
    {
        MercadoPagoConfig::setAccessToken((string) config('mercadopago.access_token'));

        $result = $this->paymentClient()->search(new MPSearchRequest(20, 0, [
            'external_reference' => MercadoPagoReference::forSubscription($subscriptionId),
            'status' => 'approved',
            'sort' => 'date_created',
            'criteria' => 'desc',
        ]));

        return collect($result->results ?? [])
            ->filter(fn ($p) => data_get($p, 'status') === 'approved' && data_get($p, 'id') !== null)
            ->map(fn ($p) => (string) data_get($p, 'id'))
            ->unique()
            ->values()
            ->all();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Aplica un pago APROBADO de MP a una reserva (CU003). El webhook ya validó
    // que el pago corresponde a esta reserva y que el monto alcanza.
    //
    // Idempotente (M1): cada pago de MP se aplica una sola vez. Devuelve:
    //   PAYMENT_CONFIRMED          turno confirmado; se avisa al cliente, local y masajista
    //   PAYMENT_REACTIVATED        turno cancelado por falta de pago (o expirado)
    //                              reactivado por un pago tardío
    //   PAYMENT_SLOT_TAKEN         pago tardío con el horario ocupado o ya pasado: no se
    //                              reactiva y se reembolsa el 100%
    //   PAYMENT_CANCELLED_REFUNDED pago tardío de un turno que cancelaron a propósito
    //                              el cliente, el local o el masajista: no se reactiva
    //                              y se reembolsa el 100%
    //   PAYMENT_EXTRA_REFUNDED     la reserva ya tenía otro pago aplicado: este pago
    //                              extra se registra y se reembolsa el 100%
    //   PAYMENT_DUPLICATE          ya estaba procesado: no se hace ni se avisa nada
    //
    // Concurrencia (carrera con bookings:cancel-unpaid y con cancelaciones): el
    // turno y el pago se bloquean (lockForUpdate) y se re-lee el estado dentro
    // de la transacción; al reactivar se bloquea también la agenda del masajista.
    // ─────────────────────────────────────────────────────────────────────────

    public function processPayment(Booking $booking, Payment $successPayment, ?object $mpPayment = null): string
    {
        $mpPaymentId = isset($mpPayment->id) ? (string) $mpPayment->id : null;
        $cancellation = app(BookingCancellationService::class);
        $extra = null;

        $outcome = DB::transaction(function () use ($booking, $successPayment, $mpPayment, $mpPaymentId, $cancellation, &$extra) {
            // Mismo orden de bloqueo que la cancelación y el cron: turno → pago → masajista.
            $locked = Booking::query()->whereKey($booking->getKey())->lockForUpdate()->firstOrFail();

            if ($mpPaymentId !== null
                && ! ProcessedMercadoPagoPayment::claim($mpPaymentId, ProcessedMercadoPagoPayment::CONTEXT_BOOKING, $locked->id)) {
                return self::PAYMENT_DUPLICATE;
            }

            $payment = Payment::query()->whereKey($successPayment->getKey())->lockForUpdate()->firstOrFail();

            // Pago extra: la reserva ya tenía otro pago aplicado (aprobado o reembolsado).
            if ($mpPaymentId !== null && $this->bookingAlreadyPaid($locked, $mpPaymentId)) {
                $extraPayment = $this->recordExtraPayment($payment, $mpPayment, $mpPaymentId);
                $amount = round((float) $extraPayment->amount, 2);
                $extra = [$extraPayment, $cancellation->startRefund($extraPayment, 100, $amount, BookingCancelledBy::SYSTEM)];

                Log::warning("MercadoPagoService: pago duplicado #{$mpPaymentId} para la reserva #{$locked->id}: se reembolsa el 100%.", [
                    'payment_id' => $extraPayment->id,
                ]);

                return self::PAYMENT_EXTRA_REFUNDED;
            }

            if ($payment->payment_status === PaymentStatus::APPROVED) {
                return self::PAYMENT_DUPLICATE;
            }

            $payment->update([
                'external_id' => $mpPaymentId ?? $payment->external_id,
                'paid_at' => now(),
                'payment_data' => $mpPayment ? $this->paymentSnapshot($mpPayment, $payment->payment_data) : $payment->payment_data,
            ]);
            $locked->transaction->markPaymentAsPaid($payment->id);

            // Ya estaba confirmado o completado: no hay nada más que hacer ni avisar.
            if ($locked->state instanceof BookingConfirmed || $locked->state instanceof BookingCompleted) {
                return self::PAYMENT_DUPLICATE;
            }

            // El turno se había cancelado/expirado cuando llegó la confirmación de MP.
            if ($locked->state instanceof BookingCancelled || $locked->state instanceof BookingExpired) {
                // Cancelado a propósito (cliente, local o masajista): no se reactiva.
                if (! $locked->isReactivableByLatePayment()) {
                    return self::PAYMENT_CANCELLED_REFUNDED;
                }

                // Por falta de pago: se reactiva solo si el horario sigue libre y no pasó (M1).
                Booking::lockTherapistSchedule($locked->therapist_id);

                if ($locked->appointmentDateTime()->isPast() || $locked->hasScheduleConflict()) {
                    return self::PAYMENT_SLOT_TAKEN;
                }

                $locked->forceFill(['cancelled_by' => null, 'cancellation_reason' => null]);
                $locked->state->transitionTo(BookingConfirmed::class);

                return self::PAYMENT_REACTIVATED;
            }

            // Fase 4 (revisión #8): el pago llegó cuando el turno ya había empezado → no se
            // confirma un turno pasado; se cancela y se devuelve el 100% (abajo).
            if ($locked->appointmentDateTime()->isPast()) {
                return self::PAYMENT_SLOT_TAKEN;
            }

            $locked->state->transitionTo(BookingConfirmed::class);

            return self::PAYMENT_CONFIRMED;
        });

        $booking->refresh();

        match ($outcome) {
            self::PAYMENT_CONFIRMED, self::PAYMENT_REACTIVATED => $this->notifyBookingConfirmed($booking, $outcome === self::PAYMENT_REACTIVATED),
            self::PAYMENT_SLOT_TAKEN, self::PAYMENT_CANCELLED_REFUNDED => $cancellation->cancel($booking, BookingCancelledBy::SYSTEM),
            self::PAYMENT_EXTRA_REFUNDED => $cancellation->refundDuplicatePayment($booking, ...$extra),
            default => null,
        };

        return $outcome;
    }

    /**
     * ¿La reserva ya tiene un pago aplicado distinto de este pago de MP?
     * Cuenta los aprobados y también los ya reembolsados o en reembolso: un
     * pago nuevo para una reserva cancelada y reembolsada tampoco la reactiva.
     */
    private function bookingAlreadyPaid(Booking $booking, string $mpPaymentId): bool
    {
        return Payment::query()
            ->where('transaction_id', $booking->transaction?->id)
            ->whereIn('payment_status', [
                PaymentStatus::APPROVED,
                PaymentStatus::REFUND_PENDING,
                PaymentStatus::REFUNDED,
                PaymentStatus::PARTIALLY_REFUNDED,
            ])
            ->where(fn ($q) => $q->whereNull('external_id')->orWhere('external_id', '!=', $mpPaymentId))
            ->exists();
    }

    /**
     * Registra el pago extra: usa la fila de su preference si todavía no tenía
     * un pago aplicado (p. ej. una preference anterior que quedó FAILED); si
     * no (el mismo checkout pagado dos veces), crea una fila nueva.
     */
    private function recordExtraPayment(Payment $payment, ?object $mpPayment, string $mpPaymentId): Payment
    {
        $data = [
            'external_id' => $mpPaymentId,
            'payment_status' => PaymentStatus::APPROVED,
            'paid_at' => now(),
            'payment_data' => $mpPayment ? $this->paymentSnapshot($mpPayment, $payment->payment_data) : null,
        ];

        if (in_array($payment->payment_status, [PaymentStatus::PENDING, PaymentStatus::FAILED], true)) {
            $payment->update($data);

            return $payment;
        }

        return Payment::create($data + [
            'user_id' => $payment->user_id,
            'transaction_id' => $payment->transaction_id,
            'currency' => $payment->currency,
            'payment_method' => $payment->payment_method,
            'amount' => isset($mpPayment->transaction_amount) ? round((float) $mpPayment->transaction_amount, 2) : $payment->amount,
            'preference_id' => $payment->preference_id,
        ]);
    }

    private function notifyBookingConfirmed(Booking $booking, bool $reactivated): void
    {
        $booking->loadMissing(['user', 'local.user', 'therapist.user', 'especialidad']);

        $when = "del {$booking->displayDate()} a las {$booking->displayStartTime()}";

        $this->notifySafely([$booking->user], new UserNotification(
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

        $this->notifySafely([$booking->local?->user, $booking->therapist?->user], $notice);
    }

    /**
     * Avisa a cada destinatario sin que un fallo de envío (p. ej. el mail sin cupo)
     * corte el procesamiento del pago ni deje sin aviso a los demás.
     *
     * @param  array<int, \App\Models\User|null>  $users
     */
    private function notifySafely(array $users, UserNotification $notification): void
    {
        foreach (array_filter($users) as $user) {
            try {
                $user->notify(clone $notification);
            } catch (\Throwable $e) {
                Log::warning('No se pudo enviar un aviso de pago', ['user_id' => $user->id, 'title' => $notification->title, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Datos del pago de MP que conviene guardar para auditoría. Conserva la
     * plataforma y la URL de retorno del checkout: el webhook suele llegar
     * antes que el navegador, y mp-return las necesita para volver a la app.
     */
    private function paymentSnapshot(object $mpPayment, ?array $previous = null): array
    {
        return array_filter([
            'platform' => $previous['platform'] ?? null,
            'return_url' => $previous['return_url'] ?? null,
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
     * Fase 4 (revisión #2): cuánto ya devolvió MP de un pago (suma de sus reembolsos
     * vigentes). Se consulta antes de reintentar, porque un timeout puede haber dejado
     * un reembolso hecho en MP que acá figura como fallido. null = no se pudo consultar.
     */
    public function refundedAmount(string $mpPaymentId): ?float
    {
        if (! ctype_digit($mpPaymentId)) {
            return null;
        }

        MercadoPagoConfig::setAccessToken((string) config('mercadopago.access_token'));

        try {
            $refunds = $this->refundClient()->list((int) $mpPaymentId)->data ?? [];

            return round(collect($refunds)
                ->map(fn ($r) => (array) $r)
                ->reject(fn (array $r) => in_array($r['status'] ?? null, ['rejected', 'cancelled'], true))
                ->sum(fn (array $r) => (float) ($r['amount'] ?? 0)), 2);
        } catch (\Throwable $e) {
            Log::warning("MercadoPagoService: no se pudieron consultar los reembolsos del pago #{$mpPaymentId}", [
                'error' => $e->getMessage(),
            ]);

            return null;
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

    /** @return PaymentClient */
    protected function paymentClient(): object
    {
        return new PaymentClient;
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
                'id' => 'subscription_'.$subscriptionId,
                'title' => 'Suscripción BodyFix — '.$payment->period_start->format('m/Y'),
                'quantity' => 1,
                'unit_price' => (float) $payment->amount,
                'currency_id' => 'ARS',
            ]],
            'notification_url' => $this->publicRoute('subscriptions.webhook.mercado-pago'),
            // Prefijo para que el pago no se pueda usar en el webhook de reservas (C4).
            'external_reference' => MercadoPagoReference::forSubscription($subscriptionId),
            'back_urls' => $backUrls,
            'auto_return' => 'approved',
        ];

        Log::debug('MercadoPagoService: payload para crear preference de suscripción', ['payload' => $payload]);

        try {
            $preference = $this->preferenceClient()->create($payload);
        } catch (\MercadoPago\Exceptions\MPApiException $e) {
            $apiResponse = $e->getApiResponse();
            Log::error('MercadoPagoService: error creando preference de suscripción', [
                'status_code' => $apiResponse?->getStatusCode(),
                'response_body' => $apiResponse?->getContent(),
                'payload_sent' => $payload,
            ]);
            throw $e;
        }

        $url = $this->checkoutUrl($preference);

        return [
            'init_point' => $url,
            'preference_id' => $preference->id,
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
                'payment_data' => $mpPayment ? $this->paymentSnapshot($mpPayment, $successPayment->payment_data) : $successPayment->payment_data,
            ]);

            $subscription->update([
                'status' => SubscriptionStatus::ACTIVE,
                'current_period_start' => $successPayment->period_start,
                'current_period_end' => $successPayment->period_end,
            ]);

            return true;
        });

        if ($processed) {
            $this->notifySafely([$subscription->local->user], new UserNotification(
                title: 'Pago de suscripción aprobado',
                body: 'Tu suscripción fue activada correctamente. ¡Gracias por confiar en BodyFix!'
            ));
        }

        return $processed;
    }

    /**
     * URL absoluta de una ruta usando MP_PUBLIC_URL si está configurada, para
     * que Mercado Pago pueda alcanzar el webhook aunque el request haya
     * llegado por localhost o por la IP de la red local.
     */
    /**
     * URL del checkout de la preference.
     *
     * sandbox_init_point solo funciona con credenciales TEST-. Con las de un
     * usuario de prueba (APP_USR-… de la cuenta vendedora de prueba) MP espera
     * el checkout normal (init_point) y, con el sandbox, el pago termina en
     * "Ups, algo salió mal".
     */
    protected function checkoutUrl(object $preference): string
    {
        $usesTestCredentials = str_starts_with((string) config('mercadopago.access_token'), 'TEST-');
        $url = config('mercadopago.sandbox') && $usesTestCredentials
            ? $preference->sandbox_init_point
            : $preference->init_point;

        if (empty($url)) {
            Log::warning('MercadoPagoService: URL de checkout vacía, se usa init_point', ['preference_id' => $preference->id ?? null]);
            $url = $preference->init_point ?? $preference->sandbox_init_point ?? '';
        }

        return (string) $url;
    }

    public function publicRoute(string $name, array $parameters = []): string
    {
        $base = rtrim((string) config('mercadopago.public_url'), '/');

        return $base !== ''
            ? $base.route($name, $parameters, false)
            : route($name, $parameters);
    }
}
