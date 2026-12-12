<?php

namespace App\Http\Controllers\Api;

use App\Enums\BookingCancelledBy;
use App\Http\Controllers\Controller;
use App\Http\Resources\BookingResource;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingCompleted;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPending;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Services\Bookings\BookingCancellationService;
use App\Services\Bookings\BookingNotCancellableException;
use App\Services\BookingService;
use App\Services\Payments\MercadoPagoWebhookHandler;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BookingController extends Controller
{
    public function __construct(
        private readonly BookingService $service
    ) {}

    /**
     * POST /api/v1/bookings — @deprecated (auditoría M6).
     *
     * Era el flujo viejo de "anuncios": creaba turnos sin chequear suscripción del
     * local, conflictos de horario ni estado del masajista. La app ya no lo usa;
     * las reservas se crean por POST /api/v1/locals/{local}/bookings (CU008).
     */
    public function store(): JsonResponse
    {
        return response()->json([
            'message' => 'Este endpoint ya no existe. Usá /locals/{local}/bookings.',
        ], 410);
    }

    public function index(Request $request)
    {
        $pagination = $request->query('pagination', 10);
        $bookings = $this->service->getAllBookings((int) $pagination);

        return BookingResource::collection($bookings);
    }

    public function showClientBookings(Request $request)
    {
        $client = $request->user();
        $pagination = $request->query('pagination', 10);
        $bookings = $this->service->getClientBookings($client, (int) $pagination);

        return BookingResource::collection($bookings);
    }

    /**
     * GET /api/v1/bookings/{booking}/payment-status
     *
     * Polling endpoint: la app lo llama cada pocos segundos al volver del
     * checkout de Mercado Pago (CU003).
     *
     * Plan B del webhook: si la reserva sigue en pending_payment se buscan en
     * MP los pagos aprobados de la reserva (external_reference 'booking:{id}')
     * y se procesan con el mismo handler del webhook (mismas validaciones de
     * referencia, monto y moneda, e idempotente). Así el turno se confirma
     * aunque la notificación de MP no llegue. Para no consultar a MP en cada
     * poll, se consulta como máximo una vez cada PAYMENT_SYNC_INTERVAL segundos
     * por reserva.
     */
    public const PAYMENT_SYNC_INTERVAL = 15;

    public function paymentStatus(Request $request, Booking $booking, MercadoPagoWebhookHandler $handler): JsonResponse
    {
        abort_unless($booking->user_id === $request->user()->id, 403, 'Esta reserva no te pertenece.');

        // Fase 4 (revisión #4): también se busca en MP si el cron canceló el turno por falta
        // de pago hace poco: el cliente pudo pagar tarde y el webhook no llegar.
        $buscarPagoEnMp = $booking->getRawOriginal('state') === BookingPendingPayment::$name
            || ($booking->isReactivableByLatePayment() && $booking->updated_at?->gt(now()->subDay()));

        if ($buscarPagoEnMp
            && Cache::add("mp-payment-sync:booking:{$booking->id}", true, self::PAYMENT_SYNC_INTERVAL)) {
            try {
                $results = $handler->syncBookingPayments($booking);

                if ($results !== []) {
                    Log::info("payment-status: pagos de MP de la reserva #{$booking->id} sincronizados por polling.", ['results' => $results]);
                }
            } catch (\Throwable $e) {
                Log::warning("payment-status: no se pudo consultar a MP los pagos de la reserva #{$booking->id}.", [
                    'error' => $e->getMessage(),
                ]);
            }

            $booking->refresh();
        }

        // Fase 4 (revisión #7): "refunded" si el turno se canceló y el pago se devolvió (o se está devolviendo).
        $devuelto = $booking->state instanceof \App\Models\Therapists\States\Booking\BookingCancelled
            && $booking->transaction?->payments()->whereIn('payment_status', [
                \App\Enums\PaymentStatus::REFUND_PENDING,
                \App\Enums\PaymentStatus::REFUNDED,
                \App\Enums\PaymentStatus::PARTIALLY_REFUNDED,
            ])->exists();

        return response()->json([
            'state' => $booking->getRawOriginal('state'),
            'payment_status' => match (true) {
                (bool) $booking->transaction?->hasApprovedPayment() => 'approved',
                $devuelto => 'refunded',
                default => 'pending',
            },
        ]);
    }

    /**
     * POST /api/v1/bookings/{booking}/cancel-pending
     *
     * Cancela una reserva en estado pending_payment.
     * Se llama cuando el usuario cierra el checkout de Mercado Pago sin completar el pago.
     *
     * La app la llama sola al cerrarse el navegador (sin que el cliente confirme
     * nada), así que no es una cancelación explícita: se registra como del
     * sistema por pago no completado. Si igual llega un pago aprobado (p. ej.
     * pagó y cerró antes de volver a la app), el turno se reactiva si el
     * horario sigue libre (ver Booking::isReactivableByLatePayment).
     */
    public function cancelPending(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->user_id !== $request->user()->id) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $cancelled = DB::transaction(function () use ($booking) {
            $locked = Booking::query()->whereKey($booking->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->getRawOriginal('state') !== BookingPendingPayment::$name) {
                return false;
            }

            $locked->forceFill([
                'cancelled_by' => BookingCancelledBy::SYSTEM,
                'cancellation_reason' => Booking::CANCELLATION_REASON_CHECKOUT_CLOSED,
            ]);
            $locked->state->transitionTo(BookingCancelled::class);

            return true;
        });

        if (! $cancelled) {
            return response()->json(['message' => 'La reserva no está pendiente de pago.'], 422);
        }

        return response()->json(['message' => 'Reserva cancelada.']);
    }

    /**
     * POST /api/v1/bookings/{booking}/cancel
     *
     * El cliente cancela su turno (en cualquier estado salvo ya cancelado o
     * finalizado, y siempre que la fecha/hora del turno no haya llegado).
     * Puede mandar un motivo opcional { reason } (máx. 500). Si el turno estaba pago se reembolsa automáticamente por
     * Mercado Pago el 100% (faltan 24 hs o más) o el 50% (falta menos). Si
     * MP rechaza el reembolso, el turno igual queda cancelado y se avisa por
     * email a los admins para hacerlo a mano. Se notifica al local y al
     * masajista (CU007).
     */
    public function cancel(Request $request, Booking $booking, BookingCancellationService $cancellation): JsonResponse
    {
        if ($booking->user_id !== $request->user()->id) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        if ($booking->state instanceof BookingCancelled) {
            return response()->json(['message' => 'El turno ya está cancelado.'], 422);
        }

        if ($booking->state instanceof BookingCompleted) {
            return response()->json(['message' => 'No se puede cancelar un turno ya finalizado.'], 422);
        }

        // CU014 2A: motivo opcional del cliente (se guarda y se avisa al local y al masajista).
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ], [
            'reason.max' => 'El motivo no puede superar los 500 caracteres.',
        ]);

        // R2/R3: 100% con 24 hs o más de anticipación, 50% con menos; el
        // reembolso se pide solo a Mercado Pago (si falla, se avisa al admin).
        // CU007: si el turno ya pasó no se puede cancelar.
        try {
            $result = $cancellation->cancel($booking, BookingCancelledBy::CLIENT, $validated['reason'] ?? null);
        } catch (BookingNotCancellableException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $message = match (true) {
            $result->refunded() => "El turno fue cancelado. Te reembolsamos el {$result->percentage}% del monto abonado ({$result->formattedAmount()}) por Mercado Pago. Puede demorar unos días hábiles en verse reflejado.",
            $result->failed() => "El turno fue cancelado. Te corresponde un reembolso del {$result->percentage}% del monto abonado ({$result->formattedAmount()}): lo vamos a procesar a la brevedad.",
            default => 'El turno fue cancelado.',
        };

        return response()->json([
            'message' => $message,
            'refund' => $result->toArray(),
            'data' => BookingResource::make($booking),
        ]);
    }

    /**
     * POST /api/v1/bookings/{booking}/reschedule  { date, start_time }
     *
     * El cliente reprograma un turno confirmado y pago (R4): una sola vez por
     * defecto (configurable en el panel admin), hasta 15 minutos después del
     * inicio del turno, y la nueva fecha no puede superar
     * los 14 días posteriores a la fecha ORIGINAL del turno (cancelar un turno
     * reprogramado reembolsa el 50%, así que no sirve para forzar el 100%).
     */
    public function reschedule(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->user_id !== $request->user()->id) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        if ($reason = $booking->rescheduleBlockedReason()) {
            return response()->json([
                'message' => match ($reason) {
                    Booking::RESCHEDULE_BLOCKED_NO_REMAINING => $booking->maxReschedules() === 1
                        ? 'Ya usaste tu reprogramación para este turno.'
                        : 'Ya usaste todas las reprogramaciones permitidas para este turno.',
                    Booking::RESCHEDULE_BLOCKED_STARTED => 'Solo podés reprogramar hasta 15 minutos después de que empiece el turno.',
                    default => 'Este turno no se puede reprogramar: tiene que estar confirmado y pago.',
                },
                'reason' => $reason,
            ], 422);
        }

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['required', 'date_format:H:i'],
        ]);

        $slotDuration = $booking->local?->slot_duration_minutes ?? 60;

        $endTime = Carbon::createFromFormat('H:i', $data['start_time'])
            ->addMinutes($slotDuration)
            ->format('H:i');

        $newDateTime = Carbon::parse("{$data['date']} {$data['start_time']}");

        if ($newDateTime->lte(now())) {
            return response()->json([
                'message' => 'Elegí un horario que todavía no haya pasado.',
            ], 422);
        }

        if ($newDateTime->gt($booking->maxRescheduleDateTime())) {
            return response()->json([
                'message' => 'La nueva fecha no puede ser más de 14 días posterior a la fecha original del turno.',
            ], 422);
        }

        // R4 (Fase 4, M4): la nueva fecha tiene que estar dentro de la disponibilidad del masajista.
        $problema = $booking->local
            ? app(\App\Services\LocalAvailabilityService::class)
                ->scheduleProblem($booking->local, $booking->therapist_id, $data['date'], $data['start_time'])
            : null;
        if ($problema !== null) {
            return response()->json(['message' => $problema], 422);
        }

        // CU008/R4: el chequeo de conflicto va dentro de la transacción con la
        // agenda del masajista bloqueada, para que dos requests no tomen el
        // mismo horario a la vez. También se re-lee el turno bloqueado (evita
        // dos reprogramaciones simultáneas del mismo turno).
        $error = DB::transaction(function () use ($booking, $data, $endTime) {
            $locked = Booking::query()->whereKey($booking->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->rescheduleBlockedReason() !== null) {
                return 'Este turno ya no se puede reprogramar.';
            }

            Booking::lockTherapistSchedule($locked->therapist_id);

            $tieneConflicto = Booking::where('id', '!=', $locked->id)
                ->where('therapist_id', $locked->therapist_id)
                ->whereDate('date', $data['date'])
                ->where('start_time', '<', Booking::normalizeTime($endTime))
                ->where('end_time', '>', Booking::normalizeTime($data['start_time']))
                ->whereState('state', [BookingPendingPayment::class, BookingPending::class, BookingConfirmed::class])
                ->exists();

            if ($tieneConflicto) {
                return 'El horario seleccionado no está disponible.';
            }

            $locked->update([
                'date' => $data['date'],
                'start_time' => $data['start_time'],
                'end_time' => $endTime,
                'reschedule_count' => $locked->reschedule_count + 1,
            ]);

            return null;
        });

        if ($error !== null) {
            return response()->json(['message' => $error], 422);
        }

        return response()->json([
            'message' => 'Turno reprogramado correctamente.',
            'data' => BookingResource::make($booking->fresh()),
        ]);
    }
}
