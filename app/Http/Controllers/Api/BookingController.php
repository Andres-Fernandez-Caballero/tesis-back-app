<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\BookingCreateRequest;
use App\Http\Resources\BookingResource;
use App\Mail\BookingRefundNoticeMail;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingCancelled;
use App\Models\Therapists\States\Booking\BookingCompleted;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPending;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Models\User;
use App\Services\BookingService;
use App\Services\MercadoPagoService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class BookingController extends Controller
{
    public function __construct(
        private readonly BookingService $service
    ) {}

    public function store(BookingCreateRequest $request)
    {
        $data = $request->validated();

        $client = $request->user();
        $booking = $this->service->createBooking($data, $client);

        return response()->json(BookingResource::make($booking), 201);
    }

    public function index(Request $request)
    {
        $pagination = $request->query('pagination', 10);
        $bookings = $this->service->getAllBookings((int)$pagination);
        return BookingResource::collection($bookings);
    }

    public function showClientBookings(Request $request)
    {
        $client = $request->user();
        $pagination = $request->query('pagination', 10);
        $bookings = $this->service->getClientBookings($client, (int)$pagination);
        return BookingResource::collection($bookings);
    }

    /**
     * GET /api/v1/bookings/{booking}/payment-status
     *
     * Polling endpoint: el frontend lo llama periódicamente después de que el
     * usuario vuelve del checkout externo de Mercado Pago.
     * Si la reserva sigue en pending_payment, consulta la API de MP directamente.
     * Esto permite que funcione incluso sin webhook configurado (desarrollo local).
     */
    public function paymentStatus(Request $request, Booking $booking): JsonResponse
    {
        abort_unless($booking->user_id === $request->user()->id, 403, 'Esta reserva no te pertenece.');

        $stateName = $booking->getRawOriginal('state');


        return response()->json([
            'state'          => $stateName,
            'payment_status' => $booking->transaction?->hasApprovedPayment() ? 'approved' : 'pending',
        ]);
    }

    /**
     * POST /api/v1/bookings/{booking}/cancel-pending
     *
     * Cancela una reserva en estado pending_payment.
     * Se llama cuando el usuario cierra el checkout de Mercado Pago sin completar el pago.
     */
    public function cancelPending(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->user_id !== $request->user()->id) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        if ($booking->getRawOriginal('state') !== BookingPendingPayment::$name) {
            return response()->json(['message' => 'La reserva no está pendiente de pago.'], 422);
        }

        $booking->state->transitionTo(BookingCancelled::class);

        return response()->json(['message' => 'Reserva cancelada.']);
    }

    /**
     * POST /api/v1/bookings/{booking}/cancel
     *
     * El cliente cancela su turno (en cualquier estado salvo ya cancelado o
     * finalizado). Si el turno estaba pago, se calcula el % a reembolsar
     * (100% si faltan 24hs o más para el turno, 50% si falta menos) y se
     * avisa por email al equipo para que lo transfiera manualmente — el
     * sistema no procesa el reembolso.
     */
    public function cancel(Request $request, Booking $booking): JsonResponse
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

        $hasApprovedPayment = $booking->transaction?->hasApprovedPayment() ?? false;
        $refundPercentage   = $hasApprovedPayment ? $booking->cancellationRefundPercentage() : null;
        $refundAmount       = $hasApprovedPayment ? round(((float) $booking->price) * $refundPercentage / 100, 2) : null;

        $booking->state->transitionTo(BookingCancelled::class);

        if ($hasApprovedPayment) {
            foreach (User::role(Role::ADMIN)->get() as $admin) {
                try {
                    Mail::to($admin->email)->send(
                        new BookingRefundNoticeMail($booking, $refundPercentage, $refundAmount)
                    );
                } catch (\Throwable $e) {
                    Log::warning('No se pudo enviar el aviso de reembolso al admin', [
                        'booking_id' => $booking->id,
                        'admin_id'   => $admin->id,
                        'error'      => $e->getMessage(),
                    ]);
                }
            }

            $message = "El turno fue cancelado. Se te reembolsará el {$refundPercentage}% del monto abonado (\$" .
                number_format($refundAmount, 0, ',', '.') .
                ') de forma manual.';
        } else {
            $message = 'El turno fue cancelado.';
        }

        return response()->json([
            'message' => $message,
            'data'    => BookingResource::make($booking),
        ]);
    }

    /**
     * POST /api/v1/bookings/{booking}/reschedule  { date, start_time }
     *
     * El cliente reprograma un turno confirmado y pago (R4): una sola vez por
     * defecto (configurable en el panel admin), solo si faltan 24 hs o más
     * para el turno, y la nueva fecha no puede superar
     * las 24hs posteriores a la fecha ORIGINAL del turno (evita reprogramar
     * lejos y después cancelar para forzar el 100% de reembolso).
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
                    Booking::RESCHEDULE_BLOCKED_LESS_THAN_24HS => 'Solo podés reprogramar con al menos 24 hs de anticipación.',
                    default => 'Este turno no se puede reprogramar: tiene que estar confirmado y pago.',
                },
                'reason' => $reason,
            ], 422);
        }

        $data = $request->validate([
            'date'       => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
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
                'message' => 'La nueva fecha no puede ser más de 24 horas posteriores a la fecha original del turno.',
            ], 422);
        }

        $tieneConflicto = Booking::where('id', '!=', $booking->id)
            ->where('therapist_id', $booking->therapist_id)
            ->whereDate('date', $data['date'])
            ->where('start_time', '<', $endTime)
            ->where('end_time', '>', $data['start_time'])
            ->whereState('state', [BookingPendingPayment::class, BookingPending::class, BookingConfirmed::class])
            ->exists();

        if ($tieneConflicto) {
            return response()->json(['message' => 'El horario seleccionado no está disponible.'], 422);
        }

        $booking->update([
            'date'             => $data['date'],
            'start_time'       => $data['start_time'],
            'end_time'         => $endTime,
            'reschedule_count' => $booking->reschedule_count + 1,
        ]);

        return response()->json([
            'message' => 'Turno reprogramado correctamente.',
            'data'    => BookingResource::make($booking->fresh()),
        ]);
    }
}
