<?php

namespace App\Models\Therapists;

use App\Enums\BookingCancelledBy;
use App\Enums\BookingReviewStatus;
use App\Models\Especialidad;
use App\Models\Local;
use App\Models\Payments\Transaction;
use App\Models\Review;
use App\Models\Setting;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingCompleted;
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
        'completed_at' => 'datetime',
        'review_status' => BookingReviewStatus::class,
        'review_reminder_sent_at' => 'datetime',
        'cancelled_by' => \App\Enums\BookingCancelledBy::class,
    ];

    protected $guarded = [];

    /**
     * Fase 4 (revisión #12): las horas se guardan y comparan siempre como HH:MM:SS.
     * En SQLite (tests) TIME es texto y "10:00:00" > "10:00"; en MySQL no.
     */
    public static function normalizeTime(?string $time): ?string
    {
        if ($time === null || $time === '') {
            return $time;
        }

        return strlen($time) === 5 ? $time.':00' : $time;
    }

    public function setStartTimeAttribute(?string $value): void
    {
        $this->attributes['start_time'] = static::normalizeTime($value);
    }

    public function setEndTimeAttribute(?string $value): void
    {
        $this->attributes['end_time'] = static::normalizeTime($value);
    }

    public function setOriginalStartTimeAttribute(?string $value): void
    {
        $this->attributes['original_start_time'] = static::normalizeTime($value);
    }

    protected static function booted(): void
    {
        static::creating(function (Booking $booking) {
            // Ancla inmutable usada para calcular reembolsos y el límite de
            // reprogramación, aunque la reserva se reprograme más adelante.
            $booking->original_date ??= $booking->date;
            $booking->original_start_time ??= $booking->start_time;
        });

        // CU010: al pasar a "completed" (desde MisTurnos, SolicitudesPendientes
        // o los calendarios) se registra el momento de la finalización, que es
        // el inicio de la ventana de 48 hs para calificar.
        static::updating(function (Booking $booking) {
            if ($booking->isDirty('state') && $booking->state instanceof BookingCompleted) {
                $booking->completed_at ??= now();
                $booking->review_status ??= BookingReviewStatus::PENDING;
            }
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

    /**
     * CU007: ¿ya llegó la fecha/hora de inicio del turno? Un turno que ya
     * empezó (o pasó) no lo puede cancelar el cliente, el local ni el masajista.
     */
    public function hasStarted(): bool
    {
        return ! now()->lt($this->appointmentDateTime());
    }

    /** Fase 4 (M1): solo se finaliza un turno confirmado que ya empezó (protege R2 y CU010). */
    public function canBeCompleted(): bool
    {
        return $this->state instanceof \App\Models\Therapists\States\Booking\BookingConfirmed && $this->hasStarted();
    }

    /** Fecha del turno para los textos que ve el usuario (dd/mm/aaaa). */
    public function displayDate(): string
    {
        return Carbon::parse($this->date)->format('d/m/Y');
    }

    /** Hora de inicio del turno para los textos que ve el usuario (hh:mm). */
    public function displayStartTime(): string
    {
        return substr((string) $this->start_time, 0, 5);
    }

    /**
     * ¿Hay otra reserva activa del mismo masajista que se superpone con este
     * horario? Se usa al reactivar un turno por pago tardío (auditoría M1).
     */
    public function hasScheduleConflict(): bool
    {
        return static::query()
            ->whereKeyNot($this->getKey())
            ->where('therapist_id', $this->therapist_id)
            ->whereDate('date', Carbon::parse($this->date)->toDateString())
            ->where('start_time', '<', static::normalizeTime($this->end_time))
            ->where('end_time', '>', static::normalizeTime($this->start_time))
            ->whereState('state', [BookingPendingPayment::class, BookingPending::class, BookingConfirmed::class])
            ->exists();
    }

    /**
     * Bloquea (SELECT ... FOR UPDATE) la agenda de un masajista hasta el fin de
     * la transacción actual: serializa reservar, reprogramar y reactivar turnos
     * del mismo masajista para que dos requests no tomen el mismo horario
     * (CU008, R4). Llamarlo dentro de DB::transaction() y antes del chequeo de
     * conflicto (hasScheduleConflict o equivalente).
     */
    public static function lockTherapistSchedule(int $therapistId): void
    {
        Therapist::query()->whereKey($therapistId)->lockForUpdate()->first();
    }

    /** Motivos que guarda el sistema al cancelar un turno impago (CU003). */
    public const CANCELLATION_REASON_PAYMENT_TIMEOUT = 'El pago no se completó dentro del tiempo límite.';

    public const CANCELLATION_REASON_CHECKOUT_CLOSED = 'El pago no se completó: se cerró el checkout de Mercado Pago.';

    /**
     * ¿Un pago aprobado tarde puede reactivar este turno? Solo si expiró o si
     * lo canceló el sistema por falta de pago (timeout o checkout cerrado; o
     * sin registro de quién canceló, en datos viejos). Si lo canceló a
     * propósito el cliente, el local o el masajista, no se reactiva y el pago
     * se reembolsa (CU007, M1).
     */
    public function isReactivableByLatePayment(): bool
    {
        if ($this->state instanceof BookingExpired) {
            return true;
        }

        return $this->state instanceof BookingCancelled
            && ($this->cancelled_by === null || $this->cancelled_by === BookingCancelledBy::SYSTEM);
    }

    public function originalAppointmentDateTime(): Carbon
    {
        return Carbon::parse("{$this->original_date} {$this->original_start_time}");
    }

    /**
     * Porcentaje del monto a reembolsar si el cliente cancela ahora mismo:
     * 100 si faltan 24hs o más para el turno (R2), 50 si falta menos (R3).
     * Un turno que ya se reprogramó reembolsa siempre el 50% (R4, cambio del
     * 12/12/2026): así reprogramar a último momento y después cancelar no da el 100%.
     */
    public function cancellationRefundPercentage(): int
    {
        if ($this->wasRescheduled()) {
            return 50;
        }

        return now()->diffInHours($this->appointmentDateTime(), false) >= 24 ? 100 : 50;
    }

    /** ¿El cliente ya reprogramó este turno? */
    public function wasRescheduled(): bool
    {
        return (int) $this->reschedule_count > 0;
    }

    /** R4 (cambio del 12/12/2026): días hacia adelante, desde la fecha original, a los que se puede mover un turno. */
    public const RESCHEDULE_MAX_DAYS_AFTER_ORIGINAL = 14;

    /**
     * Última fecha/hora hasta la que se puede mover un turno al reprogramarlo:
     * 14 días después de la fecha/hora ORIGINAL (no de la actual), para que
     * reprogramar no sirva para patear el turno indefinidamente.
     */
    public function maxRescheduleDateTime(): Carbon
    {
        return $this->originalAppointmentDateTime()->addDays(self::RESCHEDULE_MAX_DAYS_AFTER_ORIGINAL);
    }

    /** Motivos por los que un turno no se puede reprogramar (los expone la API). */
    public const RESCHEDULE_BLOCKED_STATE = 'estado';

    public const RESCHEDULE_BLOCKED_NO_REMAINING = 'sin_reprogramaciones';

    public const RESCHEDULE_BLOCKED_TOO_LATE = 'menos_de_12_horas';

    /** R4 (14/12/2026): horas antes del inicio del turno a partir de las cuales ya no se puede reprogramar. */
    public const RESCHEDULE_MIN_HOURS_BEFORE_START = 12;

    /**
     * Máximo de reprogramaciones por turno. R4: el cliente puede reagendar una
     * sola vez; el admin lo puede cambiar desde Admin > Configuración de turnos.
     */
    public function maxReschedules(): int
    {
        return (int) Setting::get('booking_max_reschedules', '1');
    }

    public function remainingReschedules(): int
    {
        return max(0, $this->maxReschedules() - $this->reschedule_count);
    }

    /**
     * Fecha/hora límite para pedir la reprogramación: 12 horas antes del
     * inicio del turno (de la fecha ACTUAL). Al llegar a ese momento ya no se puede.
     */
    public function rescheduleDeadline(): Carbon
    {
        return $this->appointmentDateTime()->subHours(self::RESCHEDULE_MIN_HOURS_BEFORE_START);
    }

    /**
     * Motivo por el que el turno no se puede reprogramar ahora mismo, o null si
     * se puede: 'estado' (no está confirmado y pago), 'sin_reprogramaciones'
     * (ya usó las permitidas) o 'menos_de_12_horas' (faltan 12 horas o menos, R4).
     */
    public function rescheduleBlockedReason(): ?string
    {
        if (! ($this->state instanceof BookingConfirmed)
            || ! ($this->transaction?->hasApprovedPayment() ?? false)) {
            return self::RESCHEDULE_BLOCKED_STATE;
        }

        if ($this->remainingReschedules() <= 0) {
            return self::RESCHEDULE_BLOCKED_NO_REMAINING;
        }

        if (now()->gte($this->rescheduleDeadline())) {
            return self::RESCHEDULE_BLOCKED_TOO_LATE;
        }

        return null;
    }

    public function canBeRescheduled(): bool
    {
        return $this->rescheduleBlockedReason() === null;
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Calificación (CU010)
    // ──────────────────────────────────────────────────────────────────────────

    /** Plazo (en horas) para calificar un turno desde que se finalizó (CU010). */
    public const REVIEW_WINDOW_HOURS = 48;

    /** A cuántas horas de finalizado se manda el recordatorio para calificar. */
    public const REVIEW_REMINDER_AFTER_HOURS = 24;

    /**
     * Momento de la finalización del turno: cuando pasó a "completed" si quedó
     * registrado (completed_at) o, para turnos históricos, fecha + hora de fin.
     * Null si el turno no está finalizado.
     */
    public function completedAtForReview(): ?Carbon
    {
        if (! ($this->state instanceof BookingCompleted)) {
            return null;
        }

        if ($this->completed_at) {
            return Carbon::parse($this->completed_at);
        }

        $date = Carbon::parse($this->date)->toDateString();

        return Carbon::parse("{$date} {$this->end_time}");
    }

    /** Fecha/hora límite para calificar (48 hs después de la finalización), o null. */
    public function reviewDeadline(): ?Carbon
    {
        return $this->completedAtForReview()?->copy()->addHours(self::REVIEW_WINDOW_HOURS);
    }

    /** ¿Ya tiene calificación? Usa la relación si está cargada para evitar N+1. */
    public function hasReview(): bool
    {
        if ($this->review_status === BookingReviewStatus::RATED) {
            return true;
        }

        return $this->relationLoaded('review')
            ? $this->review !== null
            : $this->review()->exists();
    }

    /** ¿Venció el plazo de 48 hs para calificar? (exactamente a las 48 hs todavía se puede). */
    public function reviewWindowExpired(): bool
    {
        $deadline = $this->reviewDeadline();

        return $deadline !== null && now()->gt($deadline);
    }

    /** ¿El cliente puede calificar este turno ahora mismo? */
    public function canBeReviewed(): bool
    {
        return $this->state instanceof BookingCompleted
            && ! $this->reviewWindowExpired()
            && ! $this->hasReview();
    }

    /**
     * Estado de la calificación para la API. Si el comando programado todavía
     * no corrió, se calcula en tiempo real (pending vencido → not_rated).
     */
    public function effectiveReviewStatus(): ?BookingReviewStatus
    {
        if (! ($this->state instanceof BookingCompleted)) {
            return null;
        }

        if ($this->hasReview()) {
            return BookingReviewStatus::RATED;
        }

        if ($this->review_status === BookingReviewStatus::NOT_RATED || $this->reviewWindowExpired()) {
            return BookingReviewStatus::NOT_RATED;
        }

        return BookingReviewStatus::PENDING;
    }
}
