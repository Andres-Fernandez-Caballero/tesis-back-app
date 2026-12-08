<?php

namespace App\Models\Payments;

use App\Enums\BookingCancelledBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRefund extends Model
{
    /** Pedido a Mercado Pago, todavía sin respuesta. */
    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'payment_id',
        'percentage',
        'amount',
        'status',
        'cancelled_by',
        'mp_refund_id',
        'error',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'percentage' => 'integer',
        'cancelled_by' => BookingCancelledBy::class,
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
