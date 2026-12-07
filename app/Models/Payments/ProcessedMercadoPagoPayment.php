<?php

namespace App\Models\Payments;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Pagos de Mercado Pago ya procesados por los webhooks (idempotencia, M1).
 */
class ProcessedMercadoPagoPayment extends Model
{
    public const CONTEXT_BOOKING = 'booking';

    public const CONTEXT_SUBSCRIPTION = 'subscription';

    protected $table = 'mercado_pago_processed_payments';

    protected $fillable = ['mp_payment_id', 'context', 'reference_id'];

    /**
     * Registra el pago como procesado. Devuelve false si ya se había procesado
     * (webhook repetido o el mismo pago usado para otra reserva/suscripción).
     * Llamarlo dentro de la misma transacción que aplica el pago.
     */
    public static function claim(string $mpPaymentId, string $context, int $referenceId): bool
    {
        if (static::where('mp_payment_id', $mpPaymentId)->exists()) {
            return false;
        }

        try {
            static::create([
                'mp_payment_id' => $mpPaymentId,
                'context' => $context,
                'reference_id' => $referenceId,
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }
}
