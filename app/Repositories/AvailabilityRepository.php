<?php

namespace App\Repositories;

use App\Models\Therapists\Availability;
use App\Models\Therapists\AvailabilityException;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPending;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;

class AvailabilityRepository
{
    /**
     * Get weekly availability ranges for a therapist on a given ISO day of week.
     */
    public function getWeeklyAvailability(
        int $therapistId,
        int $dayOfWeekIso
    ): Collection {
        return Availability::query()
            ->where('therapist_id', $therapistId)
            ->whereJsonContains('day_of_week', $dayOfWeekIso)
            ->orderBy('start_time')
            ->get();
    }

    /**
     * Get availability exceptions for a therapist on a specific date.
     */
    public function getExceptions(
        int $therapistId,
        Carbon $date
    ): Collection {
        return AvailabilityException::query()
            ->where('therapist_id', $therapistId)
            ->whereDate('date', $date->toDateString())
            ->get();
    }

    /**
     * Get active bookings for a therapist on a specific date.
     */
    public function getBookings(
        int $therapistId,
        Carbon $date
    ): Collection {
        return Booking::query()
            ->where('therapist_id', $therapistId)
            ->whereDate('date', $date->toDateString())
            // Agrupado: un orWhere suelto traía los confirmados de todos los masajistas y fechas
            ->whereState('state', [BookingPendingPayment::class, BookingPending::class, BookingConfirmed::class])
            ->get();
    }
}
