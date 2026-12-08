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

    /** Minutos tras los cuales un reembolso "En curso" se considera trabado (se cortó el proceso). */
    public const STUCK_AFTER_MINUTES = 10;

    /** Fase 4 (revisión #3): fallido, o "En curso" hace demasiado → lo tiene que resolver el admin. */
    public function needsAttention(): bool
    {
        return $this->status === self::STATUS_FAILED
            || ($this->status === self::STATUS_PENDING && $this->updated_at?->lte(now()->subMinutes(self::STUCK_AFTER_MINUTES)));
    }

    public function scopeRequiresAdmin(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->where(fn ($q) => $q->where('status', self::STATUS_FAILED)
            ->orWhere(fn ($q) => $q->where('status', self::STATUS_PENDING)
                ->where('updated_at', '<=', now()->subMinutes(self::STUCK_AFTER_MINUTES))));
    }
}
