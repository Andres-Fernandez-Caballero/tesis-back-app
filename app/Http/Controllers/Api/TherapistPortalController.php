<?php

namespace App\Http\Controllers\Api;

use App\Enums\BookingCancelledBy;
use App\Http\Controllers\Controller;
use App\Http\Resources\TherapistBookingResource;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingCompleted;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Notifications\UserNotification;
use App\Services\Bookings\BookingCancellationService;
use App\Services\Bookings\BookingNotCancellableException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/**
 * App del masajista: las mismas acciones que tiene en el portal /app (Mis turnos,
 * Mi calendario, Mi perfil y cambio de contraseña temporal), ni más ni menos.
 */
class TherapistPortalController extends Controller
{
    /** GET /therapist/me: datos del perfil y bloqueos (contraseña temporal, local suspendido). */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $therapist = $user->therapist;
        $local = $user->associatedLocal();

        return response()->json(['data' => [
            'nombre' => $therapist?->nombre ?? $user->name,
            'apellido' => $therapist?->apellido ?? $user->last_name,
            'email' => $user->email,
            'fotoUrl' => $therapist?->foto_url ? Storage::disk('public')->url($therapist->foto_url) : null,
            'localNombre' => $local?->nombre_local,
            'mustChangePassword' => (bool) $user->must_change_password,
            'localSuspendido' => (bool) $local?->isSuspended(),
        ]]);
    }

    /** GET /therapist/bookings?state=&search=&from=&to= (Mis turnos y Mi calendario). */
    public function bookings(Request $request)
    {
        $data = $request->validate([
            'state' => ['nullable', 'in:pending_payment,pending,confirmed,completed,cancelled,expired'],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $bookings = $this->ownBookings($request)
            ->with(['user', 'especialidad', 'transaction.payments'])
            ->when($data['state'] ?? null, fn (Builder $q, $state) => $q->where('state', $state))
            ->when($data['from'] ?? null, fn (Builder $q, $from) => $q->whereDate('date', '>=', $from))
            ->when($data['to'] ?? null, fn (Builder $q, $to) => $q->whereDate('date', '<=', $to))
            ->when($data['search'] ?? null, fn (Builder $q, $search) => $q->whereHas('user', fn (Builder $u) => $u
                ->where('name', 'like', "%{$search}%")
                ->orWhere('last_name', 'like', "%{$search}%")))
            ->orderByDesc('date')
            ->orderByDesc('start_time')
            ->get();

        return TherapistBookingResource::collection($bookings);
    }

    /** POST /therapist/bookings/{id}/complete (CU010): solo un turno confirmado que ya empezó. */
    public function complete(Request $request, int $booking): JsonResponse
    {
        $record = $this->ownBookings($request)->findOrFail($booking);

        if (! $record->canBeCompleted()) {
            return response()->json(['message' => 'Solo se puede finalizar un turno que ya empezó'], 422);
        }

        $record->state->transitionTo(BookingCompleted::class);

        $record->user?->notify(new UserNotification(
            title: '¡Turno finalizado! ⭐',
            body: '¿Qué te pareció el servicio? Tocá aquí para dejar tu calificación.',
            data: ['screen' => 'review', 'bookingId' => $record->id],
        ));

        return response()->json([
            'message' => 'Turno finalizado',
            'data' => new TherapistBookingResource($record->fresh(['user', 'especialidad', 'transaction.payments'])),
        ]);
    }

    /** POST /therapist/bookings/{id}/cancel {reason} (CU014, R1: reembolso del 100%). */
    public function cancel(Request $request, int $booking): JsonResponse
    {
        $record = $this->ownBookings($request)->findOrFail($booking);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'reason.required' => 'Escribí el motivo de la cancelación.',
            'reason.min' => 'El motivo tiene que tener al menos 10 caracteres.',
            'reason.max' => 'El motivo puede tener hasta 500 caracteres.',
        ]);

        // CU007: igual que el botón del portal, solo turnos confirmados que no empezaron.
        if (! ($record->state instanceof BookingConfirmed) || $record->hasStarted()) {
            return response()->json(['message' => 'Este turno ya no se puede cancelar.'], 422);
        }

        try {
            $result = app(BookingCancellationService::class)->cancel($record, BookingCancelledBy::THERAPIST, $data['reason']);
        } catch (BookingNotCancellableException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => match (true) {
                $result->refunded() => 'Turno cancelado y reembolso emitido',
                $result->failed() => 'Turno cancelado (el reembolso falló: se avisó al administrador)',
                default => 'Turno cancelado',
            },
            'data' => new TherapistBookingResource($record->fresh(['user', 'especialidad', 'transaction.payments'])),
        ]);
    }

    /** POST /therapist/photo (Mi perfil): la foto que ven los clientes al elegir masajista. */
    public function photo(Request $request): JsonResponse
    {
        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpeg,png,webp', 'max:2048'],
        ], [
            'photo.image' => 'Elegí una imagen JPG, PNG o WEBP.',
            'photo.mimes' => 'Elegí una imagen JPG, PNG o WEBP.',
            'photo.max' => 'La imagen puede pesar hasta 2 MB.',
        ]);

        $therapist = $request->user()->therapist;
        if (! $therapist) {
            return response()->json(['message' => 'No se encontró el perfil de masajista'], 404);
        }

        $path = $request->file('photo')->store('therapists/photos', 'public');
        $therapist->update(['foto_url' => $path]);

        return response()->json([
            'message' => 'Foto actualizada correctamente',
            'data' => ['fotoUrl' => Storage::disk('public')->url($path)],
        ]);
    }

    /** POST /therapist/password (Mi perfil y contraseña temporal, CU024). */
    public function password(Request $request): JsonResponse
    {
        $user = $request->user();

        $rules = ['current_password' => ['required', 'string'], 'password' => ['required', 'string', 'min:8', 'confirmed']];
        if ($user->must_change_password) {
            $rules['password'][] = 'different:current_password';
        }

        $request->validate($rules, [
            'password.min' => 'La nueva contraseña tiene que tener al menos 8 caracteres.',
            'password.confirmed' => 'Las contraseñas no coinciden.',
            'password.different' => 'La nueva contraseña tiene que ser distinta de la temporal.',
        ]);

        if (! Hash::check($request->input('current_password'), $user->password)) {
            return response()->json(['message' => 'La contraseña actual es incorrecta'], 422);
        }

        $user->update(['password' => Hash::make($request->input('password')), 'must_change_password' => false]);

        return response()->json(['message' => 'Contraseña actualizada correctamente']);
    }

    private function ownBookings(Request $request): Builder
    {
        return Booking::query()->where('therapist_id', $request->user()->therapist?->id ?? 0);
    }
}
