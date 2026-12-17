<?php

namespace App\Services;

use App\Models\Local;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPending;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Repositories\AvailabilityRepository;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class LocalAvailabilityService
{
    public function __construct(
        private readonly AvailabilityRepository $availabilityRepository,
        private readonly AvailabilityService $availabilityService,
    ) {}

    /**
     * Returns days with merged available slots across all active masajistas.
     * A slot appears if at least one masajista is free at that time.
     */
    public function getAvailableSlots(Local $local, int $daysAhead = 14): array
    {
        $masajistas = $local->therapists()->where('activo', true)->get();

        if ($masajistas->isEmpty()) {
            return [];
        }

        $merged = [];

        foreach ($masajistas as $masajista) {
            $days = $this->availabilityService->getAvailableDays(
                therapistId: $masajista->id,
                serviceDurationMinutes: $local->slot_duration_minutes,
                daysAhead: $daysAhead
            );

            foreach ($days as $day) {
                if (empty($day->slots)) {
                    continue;
                }

                if (! isset($merged[$day->date])) {
                    $merged[$day->date] = [
                        'date' => $day->date,
                        'dayOfWeek' => $day->dayOfWeek,
                        'slots' => [],
                    ];
                }

                foreach ($day->slots as $slot) {
                    $merged[$day->date]['slots'][$slot->start] = [
                        'startTime' => $slot->start,
                        'endTime' => $slot->end,
                    ];
                }
            }
        }

        ksort($merged);

        return array_values(array_map(function (array $day): array {
            ksort($day['slots']);

            return [
                'date' => $day['date'],
                'dayOfWeek' => $day['dayOfWeek'],
                'slots' => array_values($day['slots']),
            ];
        }, $merged));
    }

    /**
     * Returns masajistas who are free on a specific date + time slot.
     * Optionally filtered by especialidad.
     */
    public function getAvailableMasajistas(
        Local $local,
        string $date,
        string $startTime,
        ?int $especialidadId = null
    ): Collection {
        $carbonDate = Carbon::parse($date);

        // CU008: un horario que ya empezó no tiene masajistas disponibles
        if (Carbon::parse("{$date} {$startTime}")->lte(now())) {
            return collect();
        }
        $endTime = Carbon::createFromFormat('H:i', $startTime)
            ->addMinutes($local->slot_duration_minutes)
            ->format('H:i');

        // CU003 (17/12/2026): promedio y cantidad de estrellas que le dieron al masajista.
        $calificado = fn ($q) => $q->whereNotNull('therapist_score');
        $query = $local->therapists()
            ->with('especialidades')
            ->withAvg(['reviews as avg_therapist_score' => $calificado], 'therapist_score')
            ->withCount(['reviews as therapist_reviews_count' => $calificado])
            ->where('activo', true);

        if ($especialidadId) {
            $query->whereHas(
                'especialidades',
                fn ($q) => $q->where('especialidades.id', $especialidadId)
            );
        }

        return $query->get()->filter(function ($masajista) use ($local, $date, $startTime, $endTime): bool {
            if ($this->scheduleProblem($local, $masajista->id, $date, $startTime) !== null) {
                return false;
            }

            // Reject if an active booking overlaps the slot
            return ! Booking::where('therapist_id', $masajista->id)
                ->whereDate('date', $date)
                ->where('start_time', '<', Booking::normalizeTime($endTime))
                ->where('end_time', '>', Booking::normalizeTime($startTime))
                ->whereState('state', [BookingPendingPayment::class, BookingPending::class, BookingConfirmed::class])
                ->exists();
        })->values();
    }

    /**
     * Fase 4 (M4), CU008/R4: por qué el masajista no puede tomar un turno en ese horario
     * (fuera de su disponibilidad semanal, día o franja bloqueada, o pasa la medianoche).
     * Devuelve null si puede. No mira los otros turnos: eso se chequea con la agenda bloqueada.
     */
    public function scheduleProblem(Local $local, int $therapistId, string $date, string $startTime): ?string
    {
        $startTime = substr($startTime, 0, 5);
        $inicio = Carbon::parse("{$date} {$startTime}");
        $fin = $inicio->copy()->addMinutes($local->slot_duration_minutes);

        if (! $fin->isSameDay($inicio)) {
            return 'El turno no puede terminar después de la medianoche.';
        }

        $endTime = $fin->format('H:i');
        $noAtiende = 'El masajista no atiende en ese horario. Elegí otro.';

        $cubre = $this->availabilityRepository
            ->getWeeklyAvailability($therapistId, $inicio->dayOfWeekIso)
            ->contains(fn ($av) => substr($av->start_time, 0, 5) <= $startTime && substr($av->end_time, 0, 5) >= $endTime);

        if (! $cubre) {
            return $noAtiende;
        }

        $bloqueado = $this->availabilityRepository->getExceptions($therapistId, $inicio)
            ->contains(fn ($e) => (is_null($e->start_time) && is_null($e->end_time))
                || (substr((string) $e->start_time, 0, 5) < $endTime && substr((string) $e->end_time, 0, 5) > $startTime));

        return $bloqueado ? $noAtiende : null;
    }
}
