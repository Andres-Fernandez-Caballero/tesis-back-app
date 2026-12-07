<?php

namespace App\Console\Commands;

use App\Enums\BookingReviewStatus;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingCompleted;
use App\Notifications\UserNotification;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * CU010 (Calificación):
 * - Flujo 4A: los turnos finalizados sin calificación con más de 48 hs desde la
 *   finalización quedan marcados como "no calificado" (review_status = not_rated).
 * - Recordatorio: a las 24 hs de finalizado, si todavía no calificó, se avisa
 *   al cliente "Te quedan 24 hs para calificar tu masaje" (una sola vez).
 *
 * Es idempotente: se puede correr las veces que haga falta.
 */
class MarkUnratedBookings extends Command
{
    protected $signature = 'bookings:mark-not-rated';

    protected $description = 'Marca como "no calificado" los turnos finalizados sin calificar con más de 48 hs y recuerda calificar a las 24 hs';

    public function handle(): int
    {
        $marked = 0;
        $reminded = 0;

        // Prefiltro en SQL (completed_at o, si falta, la fecha del turno);
        // el corte exacto se decide en PHP con Booking::reviewDeadline().
        $windowCutoff = now()->subHours(Booking::REVIEW_WINDOW_HOURS);

        $this->pendingCompletedBookings($windowCutoff)
            ->chunkById(100, function ($bookings) use (&$marked) {
                foreach ($bookings as $booking) {
                    if ($booking->reviewWindowExpired() && ! $booking->hasReview()) {
                        $booking->forceFill(['review_status' => BookingReviewStatus::NOT_RATED])->save();
                        $marked++;
                    }
                }
            });

        $reminderCutoff = now()->subHours(Booking::REVIEW_REMINDER_AFTER_HOURS);

        $this->pendingCompletedBookings($reminderCutoff)
            ->whereNull('review_reminder_sent_at')
            ->with('user')
            ->chunkById(100, function ($bookings) use (&$reminded) {
                foreach ($bookings as $booking) {
                    $completedAt = $booking->completedAtForReview();

                    if ($completedAt === null
                        || now()->lt($completedAt->copy()->addHours(Booking::REVIEW_REMINDER_AFTER_HOURS))
                        || ! $booking->canBeReviewed()) {
                        continue;
                    }

                    $booking->user?->notify(new UserNotification(
                        title: 'Te quedan 24 hs para calificar tu masaje',
                        body: 'Contanos qué te pareció el servicio. Podés calificar hasta el '
                            .$booking->reviewDeadline()->format('d/m H:i').'.',
                        data: ['screen' => 'review', 'bookingId' => $booking->id],
                    ));

                    $booking->forceFill(['review_reminder_sent_at' => now()])->save();
                    $reminded++;
                }
            });

        $this->info("Turnos marcados como no calificados: {$marked}. Recordatorios enviados: {$reminded}.");

        return self::SUCCESS;
    }

    /** Turnos finalizados, sin calificar y no marcados, cuya finalización es anterior a $cutoff. */
    private function pendingCompletedBookings(\DateTimeInterface $cutoff): Builder
    {
        return Booking::query()
            ->where('state', BookingCompleted::$name)
            ->where(fn (Builder $q) => $q
                ->whereNull('review_status')
                ->orWhere('review_status', BookingReviewStatus::PENDING->value))
            ->whereDoesntHave('review')
            ->where(fn (Builder $q) => $q
                ->where('completed_at', '<=', $cutoff)
                ->orWhere(fn (Builder $q) => $q
                    ->whereNull('completed_at')
                    ->whereDate('date', '<=', $cutoff->format('Y-m-d'))));
    }
}
