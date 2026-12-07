<?php

namespace App\Services;

use App\Models\Especialidad;
use App\Models\Local;
use App\Models\Therapists\Availability;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPending;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Models\Therapists\Therapist;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Punto único para saber qué reservas activas futuras (ver activasFuturas())
 * quedarían afectadas al eliminar un registro.
 *
 * - CU012: usuario (como cliente, como masajista y como dueño de local).
 * - CU017: masajista.
 * - CU018: especialidad / servicio.
 * - CU019: franja horaria de disponibilidad.
 */
class ActiveBookingsGuard
{
    /**
     * Reservas activas futuras afectadas por la baja de $record, ordenadas por fecha y hora.
     *
     * @return Collection<int, Booking>
     */
    public function affectedBy(Model $record): Collection
    {
        return match (true) {
            $record instanceof User => $this->forUser($record),
            $record instanceof Therapist => $this->forTherapist($record),
            $record instanceof Especialidad => $this->forEspecialidad($record),
            $record instanceof Availability => $this->forAvailability($record),
            default => throw new InvalidArgumentException('Modelo no soportado: '.$record::class),
        };
    }

    /**
     * @param  iterable<Model>  $records
     * @return Collection<int, Booking>
     */
    public function affectedByMany(iterable $records): Collection
    {
        $bookings = new Collection;

        foreach ($records as $record) {
            $bookings = $bookings->merge($this->affectedBy($record));
        }

        return $bookings
            ->unique('id')
            ->sortBy(fn (Booking $b) => $b->date.' '.$b->start_time)
            ->values();
    }

    /**
     * CU012: reservas donde el usuario es cliente, o las de su masajista,
     * o las de su local (si es dueño).
     */
    public function forUser(User $user): Collection
    {
        $therapistIds = Therapist::where('user_id', $user->id)->pluck('id');
        $localIds = Local::where('user_id', $user->id)->pluck('id');

        return $this->get(
            Booking::query()->where(function (Builder $q) use ($user, $therapistIds, $localIds) {
                $q->where('user_id', $user->id)
                    ->orWhereIn('therapist_id', $therapistIds)
                    ->orWhereIn('local_id', $localIds)
                    ->orWhereIn('therapist_id', Therapist::whereIn('local_id', $localIds)->select('id'));
            })
        );
    }

    /** CU017 */
    public function forTherapist(Therapist $therapist): Collection
    {
        return $this->get(Booking::query()->where('therapist_id', $therapist->id));
    }

    /** CU018 */
    public function forEspecialidad(Especialidad $especialidad): Collection
    {
        return $this->get(Booking::query()->where('especialidad_id', $especialidad->id));
    }

    /**
     * CU019: reservas del mismo masajista cuyo día de semana (ISO: 1 = lunes …
     * 7 = domingo, igual que AvailabilityService) está en la franja y cuyo
     * horario de inicio cae dentro de [start_time, end_time).
     */
    public function forAvailability(Availability $availability): Collection
    {
        $days = array_map('intval', (array) $availability->day_of_week);
        $start = $this->normalizeTime($availability->start_time);
        $end = $this->normalizeTime($availability->end_time);

        return $this->get(Booking::query()->where('therapist_id', $availability->therapist_id))
            ->filter(function (Booking $booking) use ($days, $start, $end) {
                $bookingStart = $this->normalizeTime($booking->start_time);

                return in_array(Carbon::parse($booking->date)->dayOfWeekIso, $days, true)
                    && $bookingStart >= $start
                    && $bookingStart < $end;
            })
            ->values();
    }

    /**
     * Reservas activas futuras: pending_payment, pending o confirmed cuya
     * fecha/hora de inicio todavía no pasó.
     */
    public static function activasFuturas(?Builder $query = null): Builder
    {
        $query ??= Booking::query();
        $now = now();

        return $query
            ->whereState('state', [BookingPendingPayment::class, BookingPending::class, BookingConfirmed::class])
            ->where(function (Builder $q) use ($now) {
                $q->where('date', '>', $now->toDateString())
                    ->orWhere(function (Builder $q) use ($now) {
                        $q->where('date', $now->toDateString())
                            ->where('start_time', '>=', $now->format('H:i:s'));
                    });
            });
    }

    private function get(Builder $query): Collection
    {
        return self::activasFuturas($query)
            ->with('user')
            ->orderBy('date')
            ->orderBy('start_time')
            ->get();
    }

    private function normalizeTime(?string $time): string
    {
        return Carbon::parse($time ?? '00:00')->format('H:i:s');
    }
}
