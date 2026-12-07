<?php

namespace App\Services\Bookings;

use App\Enums\BookingCancelledBy;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\TransactionStatus;
use App\Mail\BookingRefundNoticeMail;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentRefund;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingExpired;
use App\Models\Therapists\States\Booking\BookingPending;
use App\Models\User;
use App\Notifications\UserNotification;
use App\Services\MercadoPagoService;
use App\Services\Payments\RefundOutcome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Cancelación de turnos con reembolso automático por Mercado Pago (CU007, CU009).
 *
 * - R1: si cancela el local o el masajista se devuelve el 100%.
 * - R2/R3: si cancela el cliente, 100% con 24 hs o más de anticipación y 50% con menos.
 * - Pago aprobado tarde para un horario ocupado (M1): el sistema devuelve el 100%.
 *
 * - CU007: un turno cuya fecha/hora ya llegó no lo pueden cancelar el cliente, el
 *   local ni el masajista (para eso están "finalizar" y la expiración automática).
 *   Solo el sistema puede (pago tardío de un turno ya pasado).
 * - CU014 2A: se guarda quién canceló y el motivo (obligatorio desde el panel,
 *   opcional para el cliente) y el motivo va en los avisos ("Motivo: ...").
 *
 * El turno se cancela siempre, aunque el reembolso falle: en ese caso queda el
 * intento registrado en payment_refunds y se avisa a los admins para hacerlo a mano.
 */
class BookingCancellationService
{
    /**
     * @throws BookingNotCancellableException si el turno ya empezó y no cancela el sistema.
     */
    public function cancel(Booking $booking, BookingCancelledBy $by, ?string $reason = null): BookingCancellationResult
    {
        if ($by !== BookingCancelledBy::SYSTEM && $booking->hasStarted()) {
            throw BookingNotCancellableException::alreadyStarted();
        }

        $reason = filled($reason) ? trim($reason) : null;

        $booking->loadMissing(['user', 'local.user', 'therapist.user', 'especialidad', 'transaction']);

        // Solo se avisa al local / masajista de turnos que realmente tenían agendados.
        $wasScheduled = $booking->state instanceof BookingConfirmed || $booking->state instanceof BookingPending;

        $payment = $booking->transaction?->payments()
            ->where('payment_status', PaymentStatus::APPROVED)
            ->latest('id')
            ->first();

        $percentage = $payment ? $this->refundPercentage($booking, $by) : null;
        $amount = $payment ? round((float) $payment->amount * $percentage / 100, 2) : null;

        // Primero se cancela: la cancelación no se pierde aunque MP falle después.
        if (! ($booking->state instanceof BookingCancelled || $booking->state instanceof BookingExpired)) {
            $booking->forceFill([
                'cancelled_by' => $by,
                'cancellation_reason' => $reason,
            ]);
            $booking->state->transitionTo(BookingCancelled::class);
        }

        $result = $payment
            ? $this->refund($booking, $payment, $percentage, $amount, $by)
            : BookingCancellationResult::withoutPayment();

        $this->notifyParties($booking, $by, $result, $wasScheduled, $reason);

        return $result;
    }

    private function refundPercentage(Booking $booking, BookingCancelledBy $by): int
    {
        return $by === BookingCancelledBy::CLIENT ? $booking->cancellationRefundPercentage() : 100;
    }

    private function refund(Booking $booking, Payment $payment, int $percentage, float $amount, BookingCancelledBy $by): BookingCancellationResult
    {
        $outcome = $this->requestRefund($payment, $percentage, $amount);

        DB::transaction(function () use ($booking, $payment, $percentage, $amount, $by, $outcome) {
            $payment->refunds()->create([
                'percentage' => $percentage,
                'amount' => $amount,
                'status' => $outcome->successful ? PaymentRefund::STATUS_SUCCEEDED : PaymentRefund::STATUS_FAILED,
                'cancelled_by' => $by,
                'mp_refund_id' => $outcome->refundId,
                'error' => $outcome->error,
            ]);

            if ($outcome->successful) {
                $full = $percentage >= 100;

                $payment->update([
                    'payment_status' => $full ? PaymentStatus::REFUNDED : PaymentStatus::PARTIALLY_REFUNDED,
                ]);
                $booking->transaction?->update([
                    'status' => $full ? TransactionStatus::REFUNDED : TransactionStatus::PARTIALLY_REFUNDED,
                ]);
            }
        });

        if ($outcome->successful) {
            Log::info("Reembolso del {$percentage}% emitido para el turno #{$booking->id}", [
                'payment_id' => $payment->id,
                'mp_payment_id' => $payment->external_id,
                'amount' => $amount,
                'cancelled_by' => $by->value,
            ]);

            return new BookingCancellationResult(BookingCancellationResult::REFUND_REFUNDED, $percentage, $amount);
        }

        Log::error("No se pudo reembolsar automáticamente el turno #{$booking->id}: queda para el admin", [
            'payment_id' => $payment->id,
            'mp_payment_id' => $payment->external_id,
            'percentage' => $percentage,
            'amount' => $amount,
            'error' => $outcome->error,
        ]);

        $this->notifyAdmins($booking, $percentage, $amount, $outcome->error);

        return new BookingCancellationResult(BookingCancellationResult::REFUND_FAILED, $percentage, $amount);
    }

    private function requestRefund(Payment $payment, int $percentage, float $amount): RefundOutcome
    {
        // Pagos simulados (PaymentMethod::FAKE): no hay nada que devolver en MP.
        if ($payment->payment_method === PaymentMethod::FAKE) {
            return RefundOutcome::success();
        }

        if (! $payment->external_id) {
            return RefundOutcome::failure('El pago no tiene el id de Mercado Pago: no se puede reembolsar automáticamente.');
        }

        // Sin monto = reembolso total en MP; con monto = parcial.
        return app(MercadoPagoService::class)->refund(
            $payment->external_id,
            $percentage >= 100 ? null : $amount,
        );
    }

    private function notifyAdmins(Booking $booking, int $percentage, float $amount, ?string $error): void
    {
        foreach (User::role(Role::ADMIN)->get() as $admin) {
            try {
                Mail::to($admin->email)->send(new BookingRefundNoticeMail($booking, $percentage, $amount, $error));
            } catch (\Throwable $e) {
                Log::warning('No se pudo enviar el aviso de reembolso al admin', [
                    'booking_id' => $booking->id,
                    'admin_id' => $admin->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Avisos (UserNotification: mail + base de datos + push)
    // ─────────────────────────────────────────────────────────────────────────

    private function notifyParties(Booking $booking, BookingCancelledBy $by, BookingCancellationResult $result, bool $wasScheduled, ?string $reason = null): void
    {
        $motivo = $this->reasonSentence($reason);

        $owner = $booking->local?->user;
        $therapistUser = $booking->therapist?->user;
        $when = "del {$booking->displayDate()} a las {$booking->displayStartTime()}";
        $clientName = $this->clientName($booking);

        switch ($by) {
            case BookingCancelledBy::CLIENT:
                // CU007: avisar al local y al masajista que el horario quedó libre.
                if ($wasScheduled) {
                    $this->notifyMany([$owner, $therapistUser], new UserNotification(
                        title: 'Turno cancelado por el cliente',
                        body: "{$clientName} canceló su turno {$when}{$this->serviceSuffix($booking)}. El horario quedó libre.{$motivo}",
                    ));
                }
                break;

            case BookingCancelledBy::LOCAL:
                $this->notifyMany([$booking->user], $this->clientNotice($booking, $by, $result, $reason));
                $this->notifyMany([$therapistUser], new UserNotification(
                    title: 'Turno cancelado por el local',
                    body: "El local canceló el turno {$when} con {$clientName}.{$motivo}",
                ));
                break;

            case BookingCancelledBy::THERAPIST:
                $this->notifyMany([$booking->user], $this->clientNotice($booking, $by, $result, $reason));
                $this->notifyMany([$owner], new UserNotification(
                    title: 'Turno cancelado por el masajista',
                    body: "{$this->therapistName($booking)} canceló el turno {$when} con {$clientName}.{$motivo}",
                ));
                break;

            case BookingCancelledBy::SYSTEM:
                $this->notifyMany([$booking->user], new UserNotification(
                    title: 'Pago reembolsado',
                    body: "Tu pago del turno {$when} se acreditó cuando la reserva ya estaba cancelada y el horario ya no estaba disponible. "
                        .($result->failed()
                            ? 'Te corresponde el reembolso del 100%: lo vamos a procesar a la brevedad.'
                            : 'Te reembolsamos el 100% por Mercado Pago; puede demorar unos días hábiles en verse reflejado.'),
                ));
                break;
        }
    }

    private function clientNotice(Booking $booking, BookingCancelledBy $by, BookingCancellationResult $result, ?string $reason = null): UserNotification
    {
        $body = "Tu turno del {$booking->displayDate()} fue cancelado por {$by->label()}.";

        $body .= $this->reasonSentence($reason);

        if ($result->refunded()) {
            $body .= " Te reembolsamos el 100% del pago ({$result->formattedAmount()}) por Mercado Pago; puede demorar unos días hábiles en verse reflejado.";
        } elseif ($result->failed()) {
            $body .= " Te corresponde el reembolso del 100% del pago ({$result->formattedAmount()}): lo vamos a procesar a la brevedad.";
        }

        return new UserNotification(title: 'Turno cancelado', body: $body);
    }

    /**
     * Notifica a cada destinatario sin que un fallo de envío corte la cancelación.
     *
     * @param  array<int, User|null>  $users
     */
    private function notifyMany(array $users, UserNotification $notification): void
    {
        foreach (array_filter($users) as $user) {
            try {
                $user->notify(clone $notification);
            } catch (\Throwable $e) {
                Log::warning('No se pudo enviar el aviso de cancelación', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /** " Motivo: ...." con un único punto final, o vacío si no hay motivo. */
    private function reasonSentence(?string $reason): string
    {
        return $reason ? ' Motivo: '.rtrim($reason, ' .').'.' : '';
    }

    private function clientName(Booking $booking): string
    {
        return trim(($booking->user?->name ?? '').' '.($booking->user?->last_name ?? '')) ?: 'El cliente';
    }

    private function therapistName(Booking $booking): string
    {
        return trim(($booking->therapist?->nombre ?? '').' '.($booking->therapist?->apellido ?? '')) ?: 'El masajista';
    }

    private function serviceSuffix(Booking $booking): string
    {
        return $booking->especialidad?->nombre ? " ({$booking->especialidad->nombre})" : '';
    }
}
