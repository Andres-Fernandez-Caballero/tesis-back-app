<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class MasistaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'descripcion' => $this->descripcion,
            'fotoUrl' => $this->foto_url
                                ? Storage::disk('public')->url($this->foto_url)
                                : null,
            // CU003: estrellas del masajista (null si todavía nadie lo calificó).
            'avgScore' => $this->avg_therapist_score !== null
                                ? round((float) $this->avg_therapist_score, 1)
                                : null,
            'reviewsCount' => (int) ($this->therapist_reviews_count ?? 0),
            'especialidades' => $this->whenLoaded(
                'especialidades',
                fn () => $this->especialidades->pluck('nombre')
            ),
        ];
    }
}
