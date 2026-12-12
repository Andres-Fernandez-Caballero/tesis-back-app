<?php

namespace App\Services\Payments;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Payments\Payment;
use App\Models\Payments\ProcessedMercadoPagoPayment;
use App\Models\Subscriptions\SubscriptionPayment;
use App\Models\Therapists\Booking;
use App\Services\MercadoPagoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Procesa las notificaciones de Mercado Pago de reservas y de suscripciones.
 *
 * Seguridad (auditoría C4 / M1):
 *  - El pago se vuelve a consultar en la API de MP (fuente de verdad): del
 *    webhook solo se usa el id.
 *  - external_reference tiene que corresponder al contexto ('booking:{id}' en
 *    el webhook de reservas, 'subscription:{id}' en el de suscripciones). El
 *    formato viejo (solo el número) se acepta únicamente si la preference del
 *    pago coincide con la registrada en el sistema.
 *  - El monto pagado tiene que cubrir el monto esperado.
 *  - Cada pago de MP se aplica una sola vez (ver ProcessedMercadoPagoPayment).
 *
 * Los métodos devuelven un código de estado corto que se responde a MP (200).
 */
class MercadoPagoWebhookHandler
{
    public function __construct(
        private readonly MercadoPagoService $mp,
    ) {}

    /**
     * Tipo de notificación y id del recurso (webhook o IPN). Es el mismo id
     * que valida la firma x-signature (ver MercadoPagoNotification).
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function notificationFrom(Request $request): array
    {
        return MercadoPagoNotification::parse($request);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Reservas
    // ─────────────────────────────────────────────────────────────────────────

    public function handleBookingNotification(?string $type, ?string $resourceId): string
    {
        if (! $resourceId || ! ctype_digit($resourceId)) {
            return $type ? 'no_id' : 'ignored';
        }

        return match ($type) {
            'payment' => $this->processBookingPayment($resourceId, null),
            'merchant_order' => $this->fromMerchantOrder($resourceId, fn (string $paymentId, string $preferenceId) => $this->processBookingPayment($paymentId, $preferenceId)),
            default => 'ignored',
        };
    }

    /**
     * Plan B del webhook (CU003): busca en MP los pagos aprobados de la reserva
     * (external_reference 'booking:{id}') y los procesa con las mismas
     * validaciones e idempotencia que el webhook. Devuelve los estados.
     *
     * @return array<int, string>
     */
    public function syncBookingPayments(Booking $booking): array
    {
        return collect($this->mp->searchApprovedBookingPaymentIds($booking->id))
            ->filter(fn ($id) => ctype_digit((string) $id))
            ->map(fn ($id) => $this->processBookingPayment((string) $id, null))
            ->values()
            ->all();
    }

    private function processBookingPayment(string $mpPaymentId, ?string $knownPreferenceId): string
    {
        if ($this->alreadyProcessed($mpPaymentId)) {
            return 'duplicate';
        }

        $mpPayment = $this->mp->getPaymentById((int) $mpPaymentId);

        if (! $mpPayment) {
            Log::warning("MP webhook reservas: pago #{$mpPaymentId} no encontrado en MP.");

            return 'payment_not_found';
        }

        if (($mpPayment->status ?? null) !== 'approved') {
            return 'not_approved';
        }

        $reference = MercadoPagoReference::parse($mpPayment->external_reference ?? null);

        // La URL del panel de MP es la de pagos: un pago de suscripción que
        // llegue acá se deriva a su handler (que valida referencia y monto).
        if ($reference && $reference->kind === MercadoPagoReference::SUBSCRIPTION) {
            return $this->processSubscriptionPayment($mpPaymentId, $knownPreferenceId);
        }

        if (! $reference || ! $reference->mayBeBooking()) {
            Log::warning("MP webhook reservas: el pago #{$mpPaymentId} no es de una reserva.", [
                'external_reference' => $mpPayment->external_reference ?? null,
            ]);

            return 'wrong_reference';
        }

        $preferenceId = $knownPreferenceId ?? ($reference->isLegacy() ? $this->preferenceIdOf($mpPayment) : null);

        $localPayment = match (true) {
            $preferenceId !== null => Payment::where('preference_id', $preferenceId)->first(),
            // Formato viejo sin preference verificable: no se acepta.
            $reference->isLegacy() => null,
            default => Payment::query()
                ->whereHas('transaction', fn ($q) => $q->where('booking_id', $reference->id))
                ->where('payment_method', PaymentMethod::MERCADO_PAGO)
                ->latest('id')
                ->first(),
        };

        $booking = $localPayment?->transaction?->booking;

        if (! $localPayment || ! $booking) {
            Log::warning("MP webhook reservas: no se encontró la reserva del pago #{$mpPaymentId}.", [
                'external_reference' => $mpPayment->external_reference ?? null,
                'preference_id' => $preferenceId,
            ]);

            return 'local_payment_not_found';
        }

        if ($booking->id !== $reference->id) {
            Log::warning("MP webhook reservas: el pago #{$mpPaymentId} apunta a la reserva #{$reference->id} pero su preference es de la #{$booking->id}.");

            return 'reference_mismatch';
        }

        if ($this->createdBefore($mpPayment, $localPayment->created_at)) {
            Log::warning("MP webhook reservas: el pago #{$mpPaymentId} es anterior al checkout de la reserva #{$booking->id}; se ignora.");

            return 'payment_before_checkout';
        }

        if (! $this->amountCovers($mpPayment, (float) $localPayment->amount, $localPayment->currency)) {
            Log::warning("MP webhook reservas: el monto del pago #{$mpPaymentId} no cubre la reserva #{$booking->id}.", [
                'pagado' => $mpPayment->transaction_amount ?? null,
                'esperado' => $localPayment->amount,
            ]);

            return 'amount_mismatch';
        }

        $outcome = $this->mp->processPayment($booking, $localPayment, $mpPayment);

        Log::info("MP webhook reservas: pago #{$mpPaymentId} → reserva #{$booking->id}: {$outcome}.");

        return $outcome === MercadoPagoService::PAYMENT_DUPLICATE ? 'duplicate' : 'processed';
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Suscripciones de locales
    // ─────────────────────────────────────────────────────────────────────────

    public function handleSubscriptionNotification(?string $type, ?string $resourceId): string
    {
        if (! $resourceId || ! ctype_digit($resourceId)) {
            return $type ? 'no_id' : 'ignored';
        }

        return match ($type) {
            'payment' => $this->processSubscriptionPayment($resourceId, null),
            'merchant_order' => $this->fromMerchantOrder($resourceId, fn (string $paymentId, string $preferenceId) => $this->processSubscriptionPayment($paymentId, $preferenceId)),
            default => 'ignored',
        };
    }

    /**
     * Plan B del webhook para la suscripción del local: busca en MP los pagos
     * aprobados ('subscription:{id}') y los procesa con las mismas
     * validaciones e idempotencia que el webhook. Devuelve los estados.
     *
     * @return array<int, string>
     */
    public function syncSubscriptionPayments(\App\Models\Subscriptions\Subscription $subscription): array
    {
        return collect($this->mp->searchApprovedSubscriptionPaymentIds($subscription->id))
            ->filter(fn ($id) => ctype_digit((string) $id))
            ->map(fn ($id) => $this->processSubscriptionPayment((string) $id, null))
            ->values()
            ->all();
    }

    private function processSubscriptionPayment(string $mpPaymentId, ?string $knownPreferenceId): string
    {
        if ($this->alreadyProcessed($mpPaymentId)) {
            return 'duplicate';
        }

        $mpPayment = $this->mp->getPaymentById((int) $mpPaymentId);

        if (! $mpPayment) {
            Log::warning("MP webhook suscripciones: pago #{$mpPaymentId} no encontrado en MP.");

            return 'payment_not_found';
        }

        $reference = MercadoPagoReference::parse($mpPayment->external_reference ?? null);

        if (! $reference || ! $reference->mayBeSubscription()) {
            Log::warning("MP webhook suscripciones: el pago #{$mpPaymentId} no es de una suscripción.", [
                'external_reference' => $mpPayment->external_reference ?? null,
            ]);

            return 'wrong_reference';
        }

        $preferenceId = $knownPreferenceId ?? ($reference->isLegacy() ? $this->preferenceIdOf($mpPayment) : null);

        $payment = match (true) {
            $preferenceId !== null => SubscriptionPayment::where('preference_id', $preferenceId)->first(),
            $reference->isLegacy() => null,
            default => SubscriptionPayment::where('subscription_id', $reference->id)
                ->where('status', PaymentStatus::PENDING)
                ->latest('id')
                ->first(),
        };

        // Sin pago pendiente: puede ser un segundo pago del período que ya quedó pago.
        if (! $payment && ! $reference->isLegacy()) {
            $payment = SubscriptionPayment::where('subscription_id', $reference->id)
                ->where('status', PaymentStatus::APPROVED)
                ->latest('id')
                ->first();
        }

        if (! $payment) {
            Log::warning("MP webhook suscripciones: no se encontró el pago de suscripción del pago #{$mpPaymentId}.", [
                'external_reference' => $mpPayment->external_reference ?? null,
                'preference_id' => $preferenceId,
            ]);

            return 'local_payment_not_found';
        }

        if ($payment->subscription_id !== $reference->id) {
            Log::warning("MP webhook suscripciones: el pago #{$mpPaymentId} apunta a la suscripción #{$reference->id} pero su preference es de la #{$payment->subscription_id}.");

            return 'reference_mismatch';
        }

        if ($this->createdBefore($mpPayment, $payment->created_at)) {
            Log::warning("MP webhook suscripciones: el pago #{$mpPaymentId} es anterior al checkout de la suscripción #{$payment->subscription_id}; se ignora.");

            return 'payment_before_checkout';
        }

        $status = $mpPayment->status ?? null;

        if ($status === 'approved') {
            if ($payment->status === PaymentStatus::APPROVED && (string) $payment->external_id !== $mpPaymentId) {
                return $this->refundDuplicateSubscriptionPayment($mpPaymentId, $payment);
            }

            if (! $this->amountCovers($mpPayment, (float) $payment->amount, $payment->currency)) {
                Log::warning("MP webhook suscripciones: el monto del pago #{$mpPaymentId} no cubre la suscripción #{$payment->subscription_id}.", [
                    'pagado' => $mpPayment->transaction_amount ?? null,
                    'esperado' => $payment->amount,
                ]);

                return 'amount_mismatch';
            }

            $processed = $this->mp->processSubscriptionPayment($payment->subscription, $payment, $mpPayment);

            Log::info("MP webhook suscripciones: pago #{$mpPaymentId} → suscripción #{$payment->subscription_id}.", ['processed' => $processed]);

            return $processed ? 'processed' : 'duplicate';
        }

        if (in_array($status, ['rejected', 'cancelled'], true)) {
            if ($payment->status === PaymentStatus::PENDING) {
                $payment->update(['status' => PaymentStatus::FAILED, 'external_id' => $mpPaymentId]);
            }

            return 'failed';
        }

        return 'not_approved';
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Comunes
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Merchant order cerrada: procesa cada pago aprobado, con la preference de
     * la orden como dato verificado.
     *
     * @param  callable(string, string): string  $process
     */
    private function fromMerchantOrder(string $orderId, callable $process): string
    {
        $order = $this->mp->getMerchantOrderById((int) $orderId);

        if (! $order) {
            return 'order_not_found';
        }

        if (($order->status ?? null) !== 'closed') {
            return 'order_not_closed';
        }

        $preferenceId = $order->preference_id ?? null;

        if (! $preferenceId) {
            return 'no_preference_id';
        }

        $results = collect($order->payments ?? [])
            ->filter(fn ($p) => data_get($p, 'status') === 'approved' && data_get($p, 'id') !== null)
            ->map(fn ($p) => $process((string) data_get($p, 'id'), (string) $preferenceId));

        if ($results->isEmpty()) {
            return 'no_approved_payments';
        }

        return $results->contains('processed') ? 'processed' : $results->first();
    }

    /** Webhook repetido de un pago ya aplicado: no hace falta ni consultar a MP. */
    /**
     * El local volvió a pagar un período que ya estaba pago (por ejemplo, porque
     * el primer pago tardó en verse): se devuelve el 100% del pago extra y se
     * marca como procesado para no devolverlo dos veces.
     */
    private function refundDuplicateSubscriptionPayment(string $mpPaymentId, SubscriptionPayment $payment): string
    {
        $outcome = $this->mp->refund($mpPaymentId);

        if (! $outcome->successful) {
            Log::error("MP webhook suscripciones: no se pudo devolver el pago duplicado #{$mpPaymentId} de la suscripción #{$payment->subscription_id}.", [
                'error' => $outcome->error,
            ]);

            return 'duplicate_refund_failed';
        }

        ProcessedMercadoPagoPayment::claim($mpPaymentId, ProcessedMercadoPagoPayment::CONTEXT_SUBSCRIPTION, $payment->subscription_id);

        Log::warning("MP webhook suscripciones: pago duplicado #{$mpPaymentId} de la suscripción #{$payment->subscription_id} devuelto al 100%.");

        $payment->subscription?->local?->user?->notify(new \App\Notifications\UserNotification(
            title: 'Te devolvimos un pago duplicado',
            body: 'Tu suscripción de este mes ya estaba paga, así que te devolvimos el 100% del segundo pago por Mercado Pago. Puede demorar unos días hábiles en verse reflejado.',
        ));

        return 'duplicate_refunded';
    }

    /**
     * ¿El pago de MP se creó antes que el checkout local? Entonces no es de
     * este checkout (por ejemplo, viene de otra base con los mismos ids). Se
     * tolera un desfase de 10 minutos entre relojes.
     */
    private function createdBefore(object $mpPayment, mixed $localCreatedAt): bool
    {
        $created = $mpPayment->date_created ?? null;

        if (! $created || ! $localCreatedAt) {
            return false;
        }

        try {
            return \Illuminate\Support\Carbon::parse($created)->lt(\Illuminate\Support\Carbon::parse($localCreatedAt)->subMinutes(10));
        } catch (\Throwable) {
            return false;
        }
    }

    private function alreadyProcessed(string $mpPaymentId): bool
    {
        return ProcessedMercadoPagoPayment::where('mp_payment_id', $mpPaymentId)->exists();
    }

    /** Preference del pago, obtenida de su merchant order en MP. */
    private function preferenceIdOf(object $mpPayment): ?string
    {
        $orderId = data_get($mpPayment, 'order.id');

        if (! $orderId) {
            return null;
        }

        $preferenceId = $this->mp->getMerchantOrderById((int) $orderId)?->preference_id ?? null;

        return $preferenceId ? (string) $preferenceId : null;
    }

    private function amountCovers(object $mpPayment, float $expected, ?string $currency): bool
    {
        $paidCurrency = $mpPayment->currency_id ?? null;

        if ($paidCurrency && $currency && strtoupper($paidCurrency) !== strtoupper($currency)) {
            return false;
        }

        return round((float) ($mpPayment->transaction_amount ?? 0), 2) >= round($expected, 2);
    }
}
