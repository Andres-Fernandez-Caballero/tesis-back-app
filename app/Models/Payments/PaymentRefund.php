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
        'resolved_manually_at',
        'resolved_by',
        'manual_note',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'percentage' => 'integer',
        'cancelled_by' => BookingCancelledBy::class,
        'resolved_manually_at' => 'datetime',
        'resolved_by' => 'integer',
    ];

    /** Admin que registró la devolución hecha a mano. */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'resolved_by');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
