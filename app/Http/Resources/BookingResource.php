<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\TherapistResource;

class BookingResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        
        return [
            'id'             => $this->id,
            'therapistId'    => $this->therapist_id,
            'announcementId' => $this->announcement_id,
            'localId'        => $this->local_id,
            'especialidadId' => $this->especialidad_id,
            'date'           => $this->date,
            'startTime'      => $this->start_time,
            'endTime'        => $this->end_time,
            'price'          => $this->price,
            'notes'          => $this->notes,
            'remainingReschedules' => $this->resource->remainingReschedules(),
            // R4: la app usa esto para mostrar/deshabilitar "Reprogramar" sin
            // recalcular. Motivo: 'estado' | 'sin_reprogramaciones' | 'menos_de_24hs' | null.
            'canReschedule'           => $this->resource->canBeRescheduled(),
            'rescheduleBlockedReason' => $this->resource->rescheduleBlockedReason(),
            // Hasta cuándo se puede pedir la reprogramación (24 hs antes del turno).
            'rescheduleDeadlineAt'    => $this->resource->rescheduleDeadline()->toIso8601String(),
            'originalDate'         => $this->original_date,
            'originalStartTime'    => $this->original_start_time,
            // Tope para reprogramar: 24hs después de la fecha/hora ORIGINAL del
            // turno, no de la actual. Útil para limitar el datepicker en el front.
            'maxRescheduleAt'      => $this->resource->maxRescheduleDateTime()->toIso8601String(),
            // CU014 2A: motivo de la cancelación y quién canceló (client|local|therapist|system).
            'cancellationReason' => $this->cancellation_reason,
            'cancelledBy'        => $this->cancelled_by?->value,
            'state'          => [
                'name'        => $this->resource->getRawOriginal('state'),
                'label'       => $this->resource->state->label(),
                'description' => $this->resource->state->description(),
            ],
            'hasReview'          => $this->whenLoaded('review', fn () => $this->review !== null, false),
            // CU010: la app muestra "Calificar" solo si canReview; el plazo es
            // 48 hs desde la finalización. reviewStatus: pending | rated | not_rated | null.
            'canReview'          => $this->resource->canBeReviewed(),
            'reviewDeadlineAt'   => $this->resource->reviewDeadline()?->toIso8601String(),
            'reviewStatus'       => $this->resource->effectiveReviewStatus()?->value,
            'reviewLocalScore'   => $this->whenLoaded('review', fn () => $this->review?->local_score),
            'localName'          => $this->whenLoaded('local', fn () => $this->local?->nombre_local),
            'localDireccion'     => $this->whenLoaded('local', fn () => $this->local?->direccion),
            'localLocalidad'     => $this->whenLoaded('local', fn () => $this->local?->localidad),
            'especialidadNombre' => $this->whenLoaded('especialidad', fn () => $this->especialidad?->nombre),
            'therapistName'      => $this->whenLoaded('therapist', fn () => $this->therapist?->user?->name),
            'therapist'      => $this->whenLoaded(
                'therapist',
                fn () => TherapistResource::make($this->therapist)
            ),
            'announcement'   => $this->whenLoaded(
                'annuncement',
                fn () => [
                    'id'    => $this->annuncement->id,
                    'title' => $this->annuncement->title,
                    'price' => $this->annuncement->price,
                ]
            ),
            'createdAt'      => $this->created_at,
            'updatedAt'      => $this->updated_at,
        ];
    }
}
