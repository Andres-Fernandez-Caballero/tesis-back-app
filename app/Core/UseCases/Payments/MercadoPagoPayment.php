<?php

namespace App\Core\UseCases\Payments;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Payments\Payment;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Services\MercadoPagoService;
use Illuminate\Support\Facades\Log;
use MercadoPago\Exceptions\MPApiException;

class MercadoPagoPayment extends AbstractPayment
{
    /**
     * Minutos durante los que se reutiliza la preference pendiente de una
     * reserva en vez de crear otra (evita varias preferences "vivas" para la
     * misma reserva, que se podrían pagar todas).
     */
    public const PREFERENCE_REUSE_MINUTES = 30;

    /**
     * @param  string|null  $returnUrl  URL de la app a la que vuelve /payments/mp-return (ya validada).
     */
    public function processPayment(Booking $booking, string $platform = 'web', ?string $returnUrl = null): PaymentResult
    {
        $transaction = $booking->transaction;

        if ($reusable = $this->reusablePendingPayment($booking, $platform)) {
            // La dirección de Expo Go puede cambiar entre intentos (IP / puerto).
            if ($returnUrl !== null && ($reusable->payment_data['return_url'] ?? null) !== $returnUrl) {
                $reusable->update(['payment_data' => [...$reusable->payment_data, 'return_url' => $returnUrl]]);
            }

            return new PaymentResult(
                status: PaymentStatus::PENDING,
                transactionId: $transaction->id,
                payment_url: $reusable->payment_data['init_point'],
            );
        }

        try {
            ['init_point' => $initPoint, 'preference_id' => $preferenceId] = app(MercadoPagoService::class)->createPreference($booking, $platform);

            $payment = $this->recordPayment(
                $transaction,
                PaymentMethod::MERCADO_PAGO,
                PaymentStatus::PENDING,
            );

            $payment->update([
                'preference_id' => $preferenceId,
                // Para reutilizar la preference si el cliente vuelve a tocar "Pagar".
                // Al aprobarse el pago se reemplaza por los datos del pago de MP.
                'payment_data' => array_filter([
                    'init_point' => $initPoint,
                    'platform' => $platform,
                    'return_url' => $returnUrl,
                ], fn ($v) => $v !== null),
            ]);

            return new PaymentResult(
                status: PaymentStatus::PENDING,
                transactionId: $transaction->id,
                payment_url: $initPoint,
            );
        } catch (MPApiException $e) {
            Log::error('Error de API al procesar pago con Mercado Pago', [
                'transaction_id' => $transaction->id,
                'http_status'    => $e->getStatusCode(),
                'api_response'   => $e->getApiResponse()->getContent(),
                'error_message'  => $e->getMessage(),
            ]);
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error inesperado al procesar pago con Mercado Pago', [
                'transaction_id' => $transaction->id,
                'error_class'    => get_class($e),
                'error_message'  => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Pago pendiente de MP de la reserva, reciente, de la misma plataforma (las
     * back_urls de web y native son distintas) y con la URL de pago guardada.
     */
    private function reusablePendingPayment(Booking $booking, string $platform): ?Payment
    {
        if (! ($booking->state instanceof BookingPendingPayment)) {
            return null;
        }

        $payment = $booking->transaction->payments()
            ->where('payment_method', PaymentMethod::MERCADO_PAGO)
            ->latest('id')
            ->first();

        if (! $payment
            || $payment->payment_status !== PaymentStatus::PENDING
            || ! $payment->preference_id
            || ($payment->payment_data['platform'] ?? null) !== $platform
            || empty($payment->payment_data['init_point'])
            || $payment->created_at->lt(now()->subMinutes(self::PREFERENCE_REUSE_MINUTES))) {
            return null;
        }

        return $payment;
    }
}
