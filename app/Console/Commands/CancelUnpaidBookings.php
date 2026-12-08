<?php

namespace App\Console\Commands;

use App\Enums\BookingCancelledBy;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Notifications\UserNotification;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CancelUnpaidBookings extends Command
{
    /** Minutos que tiene el cliente para pagar antes de que se cancele la reserva (y venza el checkout). */
    public const UNPAID_MINUTES = 8;

    protected $signature = 'bookings:cancel-unpaid
                            {--dry-run : Muestra cuántos turnos se cancelarían sin aplicar cambios}';

    protected $description = 'Cancela reservas en pending_payment que no fueron pagadas en 8 minutos';

    public function handle(): int
    {
        $cutoff = Carbon::now()->subMinutes(self::UNPAID_MINUTES);

        $query = Booking::query()
            ->where('state', BookingPendingPayment::$name)
            ->where('created_at', '<=', $cutoff);

        $total = $query->count();

        if ($total === 0) {
            $this->info('✓ No hay reservas sin pagar vencidas.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->comment("[DRY-RUN] Se cancelarían {$total} reserva(s) sin pagar. Ejecutá sin --dry-run para aplicar.");

            return self::SUCCESS;
        }

        $cancelled = 0;
        $failed = 0;

        $query->chunkById(50, function ($bookings) use ($cutoff, &$cancelled, &$failed) {
            foreach ($bookings as $booking) {
                try {
                    // Carrera con el webhook de MP: se bloquea el turno y se re-lee
                    // dentro de la transacción. Si ya se confirmó (o ya tiene un pago
                    // aprobado), no se cancela.
                    $wasCancelled = DB::transaction(function () use ($booking, $cutoff) {
                        $locked = Booking::query()->whereKey($booking->getKey())->lockForUpdate()->first();

                        if (! $locked
                            || $locked->getRawOriginal('state') !== BookingPendingPayment::$name
                            || $locked->created_at > $cutoff
                            || ($locked->transaction?->hasApprovedPayment() ?? false)) {
                            return false;
                        }

                        $locked->forceFill([
                            'cancelled_by' => BookingCancelledBy::SYSTEM,
                            'cancellation_reason' => Booking::CANCELLATION_REASON_PAYMENT_TIMEOUT,
                        ]);
                        $locked->state->transitionTo(BookingCancelled::class);

                        return true;
                    });

                    if (! $wasCancelled) {
                        continue;
                    }

                    $booking->user?->notify(new UserNotification(
                        title: 'Reserva cancelada',
                        body: 'Tu reserva fue cancelada porque el pago no se completó dentro del tiempo límite.',
                    ));
                    $cancelled++;
                } catch (\Throwable $e) {
                    $this->warn("  ✗ Booking #{$booking->id}: {$e->getMessage()}");
                    $failed++;
                }
            }
        });

        $this->info("Completado: <fg=green>{$cancelled} cancelado(s)</>, <fg=yellow>{$failed} con error</>.");

        return self::SUCCESS;
    }
}
