<?php

namespace App\Models\Therapists;

use App\Models\Especialidad;
use App\Models\Local;
use App\Models\Payments\Transaction;
use App\Models\Review;
use App\Models\Setting;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingExpired;
use App\Models\Therapists\States\Booking\BookingPending;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Models\Therapists\States\Booking\BookingState;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\ModelStates\HasStates;

class Booking extends Model
{
    /** @use HasFactory<\Database\Factories\Therapists\BookingFactory> */
    use HasFactory;
    use HasStates;

    protected $casts = [
        'state' => BookingState::class,
    ];

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (Booking $booking) {
            // Ancla inmutable usada para calcular reembolsos y el límite de
            // reprogramación, aunque la reserva se reprograme más adelante.
            $booking->original_date ??= $booking->date;
            $booking->original_start_time ??= $booking->start_time;
        });
    }

    public function therapist(): BelongsTo
    {
        return $this->belongsTo(Therapist::class);
    }

    public function annuncement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transaction(): HasOne
    {
        return $this->hasOne(Transaction::class);
    }

    public function local(): BelongsTo
    {
        return $this->belongsTo(Local::class);
    }

    public function especialidad(): BelongsTo
    {
        return $this->belongsTo(Especialidad::class);
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Accessor: devuelve true si la reserva debería estar expirada en tiempo
    // real, aunque el comando artisan todavía no haya corrido.
    // ──────────────────────────────────────────────────────────────────────────

    public function getIsExpiredAttribute(): bool
    {
        if (! ($this->state instanceof BookingPending || $this->state instanceof BookingConfirmed)) {
            return false;
        }

        return Carbon::parse($this->date)->isPast()
            && ! Carbon::parse($this->date)->isToday();
    }

    // Scope de conveniencia: incluye pending_payment para bloquear slots disponibles
    public function scopeActive($query)
    {
        return $query
            ->whereState('state', [BookingPendingPayment::class, BookingPending::class, BookingConfirmed::class])
            ->where('date', '>=', Carbon::today()->toDateString());
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Reprogramación y reembolsos
    // ──────────────────────────────────────────────────────────────────────────

    public function appointmentDateTime(): Carbon
    {
        return Carbon::parse("{$this->date} {$this->start_time}");
    }

    public function originalAppointmentDateTime(): Carbon
    {
        return Carbon::parse("{$this->original_date} {$this->original_start_time}");
    }

    /**
     * Porcentaje del monto a reembolsar si se cancela ahora mismo: 100 si faltan
     * 24hs o más para el turno, 50 si falta menos (incluye el mismo día).
     */
    public function cancellationRefundPercentage(): int
    {
        return now()->diffInHours($this->appointmentDateTime(), false) >= 24 ? 100 : 50;
    }

    /**
     * Última fecha/hora hasta la que se puede mover un turno al reprogramarlo:
     * 24hs después de la fecha/hora ORIGINAL (no de la actual), para que
     * reprogramar lejos y después cancelar no sea una forma de forzar el 100%
     * de reembolso.
     */
    public function maxRescheduleDateTime(): Carbon
    {
        return $this->originalAppointmentDateTime()->addHours(24);
    }

    public function maxReschedules(): int
    {
        return (int) Setting::get('booking_max_reschedules', '2');
    }

    public function remainingReschedules(): int
    {
        return max(0, $this->maxReschedules() - $this->reschedule_count);
    }

    public function canBeRescheduled(): bool
    {
        return $this->state instanceof BookingConfirmed
            && ($this->transaction?->hasApprovedPayment() ?? false)
            && $this->remainingReschedules() > 0;
    }
}
