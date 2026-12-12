<?php

namespace App\Http\Resources;

use App\Models\Therapists\Booking;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Turno visto por el masajista (los mismos datos que "Mis turnos" del portal). */
class TherapistBookingResource extends JsonResource
{
    private const LABELS = [
        'pending_payment' => 'Pago pendiente',
        'pending' => 'Pendiente',
        'confirmed' => 'Confirmado',
        'completed' => 'Finalizado',
        'cancelled' => 'Cancelado',
        'expired' => 'Expirado',
    ];

    public function toArray(Request $request): array
    {
        /** @var Booking $booking */
        $booking = $this->resource;
        $state = $booking->state::$name;
        $price = $booking->price !== null ? (float) $booking->price : null;

        return [
            'id' => $booking->id,
            'clientName' => trim(($booking->user?->name ?? '').' '.($booking->user?->last_name ?? '')) ?: null,
            'date' => $booking->date,
            'startTime' => substr((string) $booking->start_time, 0, 5),
            'endTime' => substr((string) $booking->end_time, 0, 5),
            'especialidad' => $booking->especialidad?->nombre,
            'price' => $price !== null && floor($price) === $price ? (int) $price : $price,
            'paid' => $booking->transaction?->hasApprovedPayment() ?? false,
            'state' => ['name' => $state, 'label' => self::LABELS[$state] ?? $booking->state->label()],
            'cancellationReason' => $booking->cancellation_reason,
            // Las mismas condiciones que muestran los botones del portal.
            'canComplete' => $booking->canBeCompleted(),
            'canCancel' => $booking->state instanceof \App\Models\Therapists\States\Booking\BookingConfirmed && ! $booking->hasStarted(),
        ];
    }
}
