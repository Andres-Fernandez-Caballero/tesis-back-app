<?php

namespace App\Http\Controllers\Api;

use App\Enums\LocalStatus;
use App\Enums\TransactionStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\BookingResource;
use App\Http\Resources\EspecialidadResource;
use App\Http\Resources\LocalResource;
use App\Http\Resources\MasistaResource;
use App\Models\Local;
use App\Models\Therapists\Booking;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPending;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Services\LocalAvailabilityService;
use App\Support\BarriosCaba;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LocalController extends Controller
{
    public function __construct(
        private readonly LocalAvailabilityService $localAvailabilityService,
    ) {}

    /** GET /api/v1/locals?q=&barrio=  (CU006: búsqueda por texto y filtro por barrio de CABA) */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'barrio' => ['nullable', 'string', \Illuminate\Validation\Rule::in(BarriosCaba::all())],
        ], [
            'barrio.in' => 'Elegí un barrio de CABA.',
        ]);

        $locals = Local::where('status', LocalStatus::ACTIVE)
            ->when($data['barrio'] ?? null, fn ($q, $barrio) => $q->where('localidad', $barrio))
            ->when(trim($data['q'] ?? ''), function ($q, $texto) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($texto)).'%';
                $q->where(fn ($w) => $w
                    ->whereRaw('LOWER(nombre_local) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(descripcion) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(localidad) LIKE ?', [$like]));
            })
            ->withAvg('reviews', 'local_score')
            ->withCount('reviews')
            ->orderBy('nombre_local')
            ->get();

        return response()->json(['data' => LocalResource::collection($locals)]);
    }

    /** GET /api/v1/locals/{local}/especialidades */
    public function especialidades(Local $local): JsonResponse
    {
        return response()->json([
            'data' => EspecialidadResource::collection($local->especialidades),
        ]);
    }

    /** GET /api/v1/locals/{local}/slots?days_ahead=14 */
    public function slots(Request $request, Local $local): JsonResponse
    {
        $request->validate(['days_ahead' => ['nullable', 'integer', 'min:1', 'max:60']]);
        $daysAhead = $request->integer('days_ahead', 14);

        $slots = $this->localAvailabilityService->getAvailableSlots($local, $daysAhead);

        return response()->json(['data' => $slots]);
    }

    /** GET /api/v1/locals/{local}/masajistas?date=YYYY-MM-DD&time=HH:MM&especialidad_id= */
    public function masajistas(Request $request, Local $local): JsonResponse
    {
        $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'especialidad_id' => ['nullable', 'integer', 'exists:especialidades,id'],
        ]);

        $masajistas = $this->localAvailabilityService->getAvailableMasajistas(
            local: $local,
            date: $request->string('date'),
            startTime: $request->string('time'),
            especialidadId: $request->integer('especialidad_id') ?: null,
        );

        return response()->json(['data' => MasistaResource::collection($masajistas)]);
    }

    /** POST /api/v1/locals/{local}/bookings  (auth:sanctum) */
    public function createBooking(Request $request, Local $local): JsonResponse
    {
        if (! $local->hasActiveSubscription()) {
            return response()->json([
                'message' => 'Este local no tiene una suscripción activa.',
            ], 403);
        }

        // Fase 4 (B6): un local suspendido por el admin no recibe reservas.
        if ($local->status !== LocalStatus::ACTIVE) {
            return response()->json([
                'message' => 'Este local no está recibiendo reservas.',
            ], 403);
        }

        $data = $request->validate([
            // El masajista y la especialidad tienen que ser de ESTE local (y el masajista estar activo)
            'masajista_id' => ['required', 'integer', \Illuminate\Validation\Rule::exists('therapists', 'id')
                ->where('local_id', $local->id)->where('activo', true)],
            // Especialidad obligatoria: todo turno requiere especialidad con precio
            'especialidad_id' => ['required', 'integer', \Illuminate\Validation\Rule::exists('especialidades', 'id')
                ->where('local_id', $local->id)],
            // Fase 4 (M4): mismo horizonte que la grilla de horarios (máximo 60 días).
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:'.now()->addDays(60)->toDateString()],
            'start_time' => ['required', 'date_format:H:i'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        // CU008 flujo alternativo: el horario elegido ya pasó (o ya empezó)
        if (Carbon::parse("{$data['date']} {$data['start_time']}")->lte(now())) {
            return response()->json([
                'message' => 'Ese horario ya pasó. Elegí uno más adelante.',
            ], 422);
        }

        // CU008 (Fase 4, M4): el horario tiene que estar dentro de la disponibilidad del masajista.
        $problema = $this->localAvailabilityService->scheduleProblem($local, (int) $data['masajista_id'], $data['date'], $data['start_time']);
        if ($problema !== null) {
            return response()->json(['message' => $problema], 422);
        }

        $endTime = Carbon::createFromFormat('H:i', $data['start_time'])
            ->addMinutes($local->slot_duration_minutes)
            ->format('H:i');

        // Snapshot del precio al momento de la reserva
        $especialidad = \App\Models\Especialidad::find($data['especialidad_id']);
        $price = $especialidad?->price;

        if ($price === null) {
            return response()->json([
                'message' => 'La especialidad seleccionada no tiene precio configurado.',
            ], 422);
        }

        $tieneLaEspecialidad = \App\Models\Therapists\Therapist::whereKey($data['masajista_id'])
            ->whereHas('especialidades', fn ($q) => $q->where('especialidades.id', $data['especialidad_id']))
            ->exists();

        if (! $tieneLaEspecialidad) {
            return response()->json([
                'message' => 'El masajista no posee la especialidad seleccionada.',
            ], 422);
        }

        return DB::transaction(function () use ($data, $local, $request, $endTime, $price, $especialidad) {
            // CU008: el chequeo de conflicto va dentro de la transacción con la
            // agenda del masajista bloqueada (lockForUpdate), para que dos
            // clientes no reserven el mismo horario a la vez.
            Booking::lockTherapistSchedule((int) $data['masajista_id']);

            // Flujo alternativo: el cliente reintenta el mismo turno que dejó sin
            // pagar (cerró el checkout, falló el pago…) → se retoma esa reserva.
            $propiaPendiente = Booking::where('user_id', $request->user()->id)
                ->where('therapist_id', $data['masajista_id'])
                ->where('especialidad_id', $data['especialidad_id'])
                ->whereDate('date', $data['date'])
                ->whereTime('start_time', '=', $data['start_time'].':00') // normaliza HH:MM vs HH:MM:SS (MySQL y SQLite)
                ->whereState('state', BookingPendingPayment::class)
                ->first();

            if ($propiaPendiente) {
                $propiaPendiente->load('therapist.user', 'especialidad');

                return response()->json([
                    'data' => BookingResource::make($propiaPendiente),
                ], 200);
            }

            $tieneConflicto = Booking::where('therapist_id', $data['masajista_id'])
                ->whereDate('date', $data['date'])
                ->where('start_time', '<', Booking::normalizeTime($endTime))
                ->where('end_time', '>', Booking::normalizeTime($data['start_time']))
                ->whereState('state', [BookingPendingPayment::class, BookingPending::class, BookingConfirmed::class])
                ->exists();

            if ($tieneConflicto) {
                return response()->json([
                    'message' => 'El turno seleccionado ya no está disponible.',
                ], 422);
            }

            $booking = Booking::create([
                'therapist_id' => $data['masajista_id'],
                'local_id' => $local->id,
                'especialidad_id' => $data['especialidad_id'],
                'user_id' => $request->user()->id,
                'date' => $data['date'],
                'start_time' => $data['start_time'],
                'end_time' => $endTime,
                'price' => $price,
                'notes' => $data['notes'] ?? null,
                // Siempre pending_payment — queda confirmed al aprobarse el pago
                'state' => BookingPendingPayment::$name,
            ]);

            $booking->load('therapist.user', 'especialidad');

            // Crear la transacción vinculada a la reserva
            $booking->transaction()->create([
                'client_id' => $request->user()->id,
                'therapist_id' => $booking->therapist->user?->id,
                'amount' => $price,
                'currency' => 'ARS',
                'status' => TransactionStatus::PENDING,
                'description' => 'Monto — '.($especialidad->nombre ?? 'BodyFix'),
            ]);

            return response()->json([
                'data' => BookingResource::make($booking),
            ], 201);
        });
    }
}
