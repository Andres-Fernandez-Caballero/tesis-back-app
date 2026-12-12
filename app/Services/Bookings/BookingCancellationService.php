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
 * - R2/R3: si cancela el cliente, 100% con 24 hs o más de anticipación y 50% con menos
 *   (R4: 50% siempre si el turno ya se había reprogramado).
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
 *
 * Pago duplicado (CU009): si llega un segundo pago aprobado para una reserva ya
 * paga, refundDuplicatePayment() devuelve el 100% de ese pago extra.
 */
class BookingCancellationService
{
    /**
     * Concurrencia (doble tap, o cliente y local a la vez): el turno y el pago
     * se bloquean (lockForUpdate) dentro de una transacción, se re-lee el
     * estado y el pago se marca como "reembolso en curso" (REFUND_PENDING, con
     * un PaymentRefund pendiente) ANTES de llamar a Mercado Pago. Así un
     * segundo request ve el turno cancelado (o el pago sin APPROVED) y no pide
     * otro reembolso.
     *
     * @throws BookingNotCancellableException si el turno ya empezó o ya lo
     *                                        canceló otro request (salvo que cancele el sistema).
     */
    public function cancel(Booking $booking, BookingCancelledBy $by, ?string $reason = null): BookingCancellationResult
    {
        if ($by !== BookingCancelledBy::SYSTEM && $booking->hasStarted()) {
            throw BookingNotCancellableException::alreadyStarted();
        }

        $reason = filled($reason) ? trim($reason) : null;

        [$wasScheduled, $payment, $refund] = DB::transaction(function () use ($booking, $by, $reason) {
            $locked = Booking::query()->whereKey($booking->getKey())->lockForUpdate()->firstOrFail();

            if ($by !== BookingCancelledBy::SYSTEM && $locked->state instanceof BookingCancelled) {
                throw BookingNotCancellableException::alreadyCancelled();
            }

            // Solo se avisa al local / masajista de turnos que realmente tenían agendados.
            $wasScheduled = $locked->state instanceof BookingConfirmed || $locked->state instanceof BookingPending;

            $payment = $locked->transaction
                ? Payment::query()
                    ->where('transaction_id', $locked->transaction->id)
                    ->where('payment_status', PaymentStatus::APPROVED)
                    ->latest('id')
                    ->lockForUpdate()
                    ->first()
                : null;

            // Primero se cancela: la cancelación no se pierde aunque MP falle después.
            if (! ($locked->state instanceof BookingCancelled || $locked->state instanceof BookingExpired)) {
                $locked->forceFill([
                    'cancelled_by' => $by,
                    'cancellation_reason' => $reason,
                ]);
                $locked->state->transitionTo(BookingCancelled::class);
            }

            $refund = null;
            if ($payment) {
                $percentage = $this->refundPercentage($locked, $by);
                $refund = $this->startRefund($payment, $percentage, round((float) $payment->amount * $percentage / 100, 2), $by);
            }

            return [$wasScheduled, $payment, $refund];
        });

        $booking->refresh();
        $booking->loadMissing(['user', 'local.user', 'therapist.user', 'especialidad', 'transaction']);

        $result = $payment
            ? $this->finishRefund($booking, $payment, $refund, $by)
            : BookingCancellationResult::withoutPayment();

        $this->notifyParties($booking, $by, $result, $wasScheduled, $reason);

        return $result;
    }

    /**
     * Pago aprobado extra para una reserva que ya estaba paga (mismo checkout
     * pagado dos veces u otra preference): se devuelve el 100% de ese pago y se
     * avisa al cliente. Si MP lo rechaza, el pago queda REFUND_PENDING y se
     * avisa a los admins para hacerlo a mano.
     *
     * $payment y $refund vienen de startRefund(), llamado dentro de la
     * transacción que registró el pago extra.
     */
    public function refundDuplicatePayment(Booking $booking, Payment $payment, PaymentRefund $refund): BookingCancellationResult
    {
        $booking->loadMissing(['user', 'transaction']);

        $outcome = $this->requestRefund($payment, $refund->percentage, (float) $refund->amount);

        DB::transaction(function () use ($payment, $refund, $outcome) {
            $refund->update([
                'status' => $outcome->successful ? PaymentRefund::STATUS_SUCCEEDED : PaymentRefund::STATUS_FAILED,
                'mp_refund_id' => $outcome->refundId,
                'error' => $outcome->error,
            ]);

            // Si falla, queda REFUND_PENDING: se debe un reembolso y no cuenta como pago de la reserva.
            if ($outcome->successful) {
                $payment->update(['payment_status' => PaymentStatus::REFUNDED]);
            }
        });

        $amount = (float) $refund->amount;
        $when = "del {$booking->displayDate()} a las {$booking->displayStartTime()}";

        if ($outcome->successful) {
            Log::info("Pago duplicado reembolsado para el turno #{$booking->id}", [
                'payment_id' => $payment->id,
                'mp_payment_id' => $payment->external_id,
                'amount' => $amount,
            ]);
            $result = new BookingCancellationResult(BookingCancellationResult::REFUND_REFUNDED, 100, $amount);
        } else {
            Log::error("No se pudo reembolsar el pago duplicado del turno #{$booking->id}: queda para el admin", [
                'payment_id' => $payment->id,
                'mp_payment_id' => $payment->external_id,
                'error' => $outcome->error,
            ]);
            $this->notifyAdmins($booking, 100, $amount, $outcome->error, duplicatePayment: true);
            $result = new BookingCancellationResult(BookingCancellationResult::REFUND_FAILED, 100, $amount);
        }

        $this->notifyMany([$booking->user], new UserNotification(
            title: 'Pago duplicado reembolsado',
            body: "Recibimos un pago de más para tu turno {$when} (ya estaba pago). "
                .($outcome->successful
                    ? "Te devolvimos el 100% ({$result->formattedAmount()}) por Mercado Pago; puede demorar unos días hábiles en verse reflejado."
                    : "Te corresponde el reembolso del 100% ({$result->formattedAmount()}): lo vamos a procesar a la brevedad."),
        ));

        return $result;
    }

    /**
     * CU009, flujo alternativo: el admin reintenta un reembolso que Mercado
     * Pago rechazó. Se reusa el mismo registro (mismo % y monto). El registro
     * y el pago se bloquean y el intento pasa a "pendiente" ANTES de llamar a
     * MP, así un doble click no pide dos reembolsos.
     *
     * @throws RefundNotRetryableException si el reembolso no está fallido
     */
    public function retryRefund(PaymentRefund $refund): BookingCancellationResult
    {
        [$refund, $payment, $previousStatus] = DB::transaction(function () use ($refund) {
            [$locked, $payment, $previousStatus] = $this->lockFailedRefund($refund);

            $locked->update(['status' => PaymentRefund::STATUS_PENDING, 'error' => null]);
            $payment->update(['payment_status' => PaymentStatus::REFUND_PENDING]);

            return [$locked, $payment, $previousStatus];
        });

        $percentage = $refund->percentage;
        $amount = (float) $refund->amount;
        $outcome = $this->requestRefund($payment, $percentage, $amount, reconcile: true);
        $booking = $payment->transaction?->booking;
        $isDuplicate = $this->isDuplicatePayment($booking);
        $previousStatus = $isDuplicate ? PaymentStatus::REFUND_PENDING : PaymentStatus::APPROVED;

        DB::transaction(function () use ($refund, $payment, $previousStatus, $outcome, $percentage, $booking, $isDuplicate) {
            $refund->update([
                'status' => $outcome->successful ? PaymentRefund::STATUS_SUCCEEDED : PaymentRefund::STATUS_FAILED,
                'mp_refund_id' => $outcome->refundId,
                'error' => $outcome->error,
            ]);

            if (! $outcome->successful) {
                $payment->update(['payment_status' => $previousStatus]);

                return;
            }

            $this->markPaymentRefunded($payment, $percentage, $booking, $isDuplicate);
        });

        $result = new BookingCancellationResult(
            $outcome->successful ? BookingCancellationResult::REFUND_REFUNDED : BookingCancellationResult::REFUND_FAILED,
            $percentage,
            $amount,
        );

        if (! $outcome->successful) {
            Log::error('Reintento de reembolso rechazado por Mercado Pago', [
                'refund_id' => $refund->id, 'payment_id' => $payment->id, 'error' => $outcome->error,
            ]);

            return $result;
        }

        Log::info("Reembolso del {$percentage}% emitido al reintentar", [
            'refund_id' => $refund->id, 'payment_id' => $payment->id, 'booking_id' => $booking?->id, 'amount' => $amount,
        ]);

        $this->notifyRefundIssued($booking, $result);

        return $result;
    }

    /**
     * CU009, flujo alternativo: Mercado Pago no permite el reembolso por API y
     * el admin devolvió la plata por fuera (actividad de MP, transferencia).
     * Se registra como emitido, con quién, cuándo y una nota; no se llama a MP.
     *
     * @throws RefundNotRetryableException si el reembolso no está fallido
     */
    public function markRefundedManually(PaymentRefund $refund, User $admin, ?string $note = null): BookingCancellationResult
    {
        [$refund, $payment, $booking] = DB::transaction(function () use ($refund, $admin, $note) {
            [$locked, $payment, $previousStatus] = $this->lockFailedRefund($refund);
            $booking = $payment->transaction?->booking;

            $locked->update([
                'status' => PaymentRefund::STATUS_SUCCEEDED,
                'resolved_manually_at' => now(),
                'resolved_by' => $admin->id,
                'manual_note' => filled($note) ? trim($note) : null,
            ]);
            $this->markPaymentRefunded($payment, $locked->percentage, $booking, $this->isDuplicatePayment($booking));

            return [$locked, $payment, $booking];
        });

        $result = new BookingCancellationResult(BookingCancellationResult::REFUND_REFUNDED, $refund->percentage, (float) $refund->amount);

        Log::info("Reembolso del {$refund->percentage}% registrado como devuelto a mano", [
            'refund_id' => $refund->id, 'payment_id' => $payment->id, 'booking_id' => $booking?->id, 'admin_id' => $admin->id,
        ]);

        $this->notifyRefundIssued($booking, $result, manual: true);

        return $result;
    }

    /**
     * Bloquea el reembolso y su pago y verifica que esté fallido.
     * Fallido tras una cancelación → el pago quedó APPROVED; por pago duplicado → REFUND_PENDING.
     *
     * @return array{0: PaymentRefund, 1: Payment, 2: PaymentStatus}
     */
    private function lockFailedRefund(PaymentRefund $refund): array
    {
        $locked = PaymentRefund::query()->whereKey($refund->getKey())->lockForUpdate()->firstOrFail();
        $payment = Payment::query()->whereKey($locked->payment_id)->lockForUpdate()->firstOrFail();
        $previousStatus = $payment->payment_status;

        if (! $locked->needsAttention()
            || ! in_array($previousStatus, [PaymentStatus::APPROVED, PaymentStatus::REFUND_PENDING], true)) {
            throw RefundNotRetryableException::notFailed();
        }

        return [$locked, $payment, $previousStatus];
    }

    /**
     * El reembolso de un pago de más (duplicado) no cancela el turno, que sigue vigente;
     * el de una cancelación sí. Sirve también para reembolsos "En curso" trabados,
     * donde el estado del pago (REFUND_PENDING) no alcanza para distinguirlos.
     */
    private function isDuplicatePayment(?Booking $booking): bool
    {
        return $booking !== null && ! $booking->state instanceof \App\Models\Therapists\States\Booking\BookingCancelled;
    }

    private function markPaymentRefunded(Payment $payment, int $percentage, ?Booking $booking, bool $isDuplicate): void
    {
        $full = $percentage >= 100;
        $payment->update(['payment_status' => $full ? PaymentStatus::REFUNDED : PaymentStatus::PARTIALLY_REFUNDED]);

        // El pago duplicado no es el pago de la reserva: la transacción no cambia.
        if (! $isDuplicate) {
            $booking?->transaction?->update([
                'status' => $full ? TransactionStatus::REFUNDED : TransactionStatus::PARTIALLY_REFUNDED,
            ]);
        }
    }

    private function notifyRefundIssued(?Booking $booking, BookingCancellationResult $result, bool $manual = false): void
    {
        if (! $booking) {
            return;
        }

        $booking->loadMissing('user');
        $this->notifyMany([$booking->user], new UserNotification(
            title: 'Reembolso emitido',
            body: "Te devolvimos el {$result->percentage}% ({$result->formattedAmount()}) del turno del {$booking->displayDate()}"
                .($manual ? '. Si no lo ves reflejado en unos días hábiles, escribinos.' : ' por Mercado Pago; puede demorar unos días hábiles en verse reflejado.'),
        ));
    }

    /**
     * Marca el pago como "reembolso en curso" y registra el intento pendiente.
     * Llamarlo dentro de una transacción con el pago bloqueado (lockForUpdate).
     */
    public function startRefund(Payment $payment, int $percentage, float $amount, BookingCancelledBy $by): PaymentRefund
    {
        $payment->update(['payment_status' => PaymentStatus::REFUND_PENDING]);

        return $payment->refunds()->create([
            'percentage' => $percentage,
            'amount' => $amount,
            'status' => PaymentRefund::STATUS_PENDING,
            'cancelled_by' => $by,
        ]);
    }

    private function refundPercentage(Booking $booking, BookingCancelledBy $by): int
    {
        return $by === BookingCancelledBy::CLIENT ? $booking->cancellationRefundPercentage() : 100;
    }

    private function finishRefund(Booking $booking, Payment $payment, PaymentRefund $refund, BookingCancelledBy $by): BookingCancellationResult
    {
        $percentage = $refund->percentage;
        $amount = (float) $refund->amount;

        $outcome = $this->requestRefund($payment, $percentage, $amount);

        DB::transaction(function () use ($booking, $payment, $refund, $percentage, $outcome) {
            $refund->update([
                'status' => $outcome->successful ? PaymentRefund::STATUS_SUCCEEDED : PaymentRefund::STATUS_FAILED,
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
            } else {
                // Sigue aprobado: el reembolso lo hace el admin a mano (queda el intento fallido).
                $payment->update(['payment_status' => PaymentStatus::APPROVED]);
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

    private function requestRefund(Payment $payment, int $percentage, float $amount, bool $reconcile = false): RefundOutcome
    {
        // Pagos simulados (PaymentMethod::FAKE): no hay nada que devolver en MP.
        if ($payment->payment_method === PaymentMethod::FAKE) {
            return RefundOutcome::success();
        }

        if (! $payment->external_id) {
            return RefundOutcome::failure('El pago no tiene el id de Mercado Pago: no se puede reembolsar automáticamente.');
        }

        // Fase 4 (revisión #2): en un reintento, primero se mira si MP ya lo devolvió
        // (un timeout pudo dejarlo hecho). Si no se puede saber, no se arriesga un doble reembolso.
        if ($reconcile) {
            $mp = app(MercadoPagoService::class);
            $yaDevuelto = $mp->refundedAmount($payment->external_id);

            if ($yaDevuelto === null) {
                return RefundOutcome::failure('No se pudo consultar en Mercado Pago si ya estaba devuelto. Revisalo en la cuenta de MP y probá de nuevo o marcalo a mano.');
            }

            if ($yaDevuelto + 0.01 >= $amount) {
                return RefundOutcome::success();
            }

            if ($yaDevuelto > 0) {
                return $mp->refund($payment->external_id, round($amount - $yaDevuelto, 2));
            }
        }

        // Sin monto = reembolso total en MP; con monto = parcial.
        return app(MercadoPagoService::class)->refund(
            $payment->external_id,
            $percentage >= 100 ? null : $amount,
        );
    }

    private function notifyAdmins(Booking $booking, int $percentage, float $amount, ?string $error, bool $duplicatePayment = false): void
    {
        foreach (User::role(Role::ADMIN)->get() as $admin) {
            try {
                Mail::to($admin->email)->send(new BookingRefundNoticeMail($booking, $percentage, $amount, $error, $duplicatePayment));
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
                // CU007 (12/12/2026): constancia para el cliente, con el reembolso que le corresponde.
                $this->notifyMany([$booking->user], new UserNotification(
                    title: 'Turno cancelado',
                    body: "Cancelaste tu turno {$when}.".$this->clientRefundSentence($result),
                ));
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
                // Si la canceló a propósito el cliente, el local o el masajista, no se
                // menciona el horario: no se reactiva aunque esté libre.
                $porFaltaDePago = $booking->cancelled_by === null || $booking->cancelled_by === BookingCancelledBy::SYSTEM;
                $this->notifyMany([$booking->user], new UserNotification(
                    title: 'Pago reembolsado',
                    body: "Tu pago del turno {$when} se acreditó cuando la reserva ya estaba cancelada"
                        .($porFaltaDePago ? ' y el horario ya no estaba disponible. ' : '. ')
                        .($result->failed()
                            ? 'Te corresponde el reembolso del 100%: lo vamos a procesar a la brevedad.'
                            : 'Te reembolsamos el 100% por Mercado Pago; puede demorar unos días hábiles en verse reflejado.'),
                ));
                break;
        }
    }

    /** Reembolso para la constancia del cliente que canceló (vacío si no había pago). */
    private function clientRefundSentence(BookingCancellationResult $result): string
    {
        if ($result->refunded()) {
            return " Te reembolsamos el {$result->percentage}% ({$result->formattedAmount()}) por Mercado Pago; puede demorar unos días hábiles en verse reflejado.";
        }

        if ($result->failed()) {
            return " Te corresponde el reembolso del {$result->percentage}% ({$result->formattedAmount()}): lo vamos a procesar a la brevedad.";
        }

        return '';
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
