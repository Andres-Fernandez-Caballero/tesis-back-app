<?php

namespace Database\Seeders;

use App\Enums\BookingCancelledBy;
use App\Enums\BookingReviewStatus;
use App\Enums\LocalRegistrationStatus;
use App\Enums\LocalStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionStatus;
use App\Models\Especialidad;
use App\Models\Local;
use App\Models\LocalRegistration;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentRefund;
use App\Models\Review;
use App\Models\Subscriptions\Plan;
use App\Models\Subscriptions\Subscription;
use App\Models\Therapists\Availability;
use App\Models\Therapists\Booking;
use App\Models\Therapists\Therapist;
use App\Models\User;
use App\Models\Users\UserData;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Datos de demostración para mostrar BodyFix de punta a punta.
 *
 *   php artisan migrate:fresh --seed && php artisan db:seed --class=DemoSeeder
 *
 * Todas las cuentas usan la contraseña "password" y no piden cambiarla.
 * - 6 locales en distintos barrios de CABA (coordenadas reales), con
 *   masajistas, especialidades con precio, horarios y suscripción activa.
 * - Clientes; client@gmail.com tiene turnos en todos los estados (próximo,
 *   para mañana, para calificar, calificado, cancelado por el local con
 *   reembolso) para mostrar R1–R4 y CU010.
 * - Reseñas para que los locales tengan estrellas y una solicitud de alta
 *   pendiente para el panel del admin.
 * Los pagos son simulados (PaymentMethod::FAKE): no tocan Mercado Pago.
 * Es idempotente: correrlo dos veces no duplica nada.
 */
class DemoSeeder extends Seeder
{
    private const LOCALES = [
        [
            'nombre_local' => 'Relax Palermo', 'email' => 'local@gmail.com', 'cuit' => '30711111111',
            'direccion' => 'Av. Santa Fe 3200', 'localidad' => 'Palermo', 'lat' => -34.5893024, 'lng' => -58.4101279,
            'instagram' => 'relaxpalermo', 'slot' => 60,
            'descripcion' => 'Spa urbano a metros de Plaza Italia. Ambientes cálidos, música suave y aromaterapia en cada sesión.',
            'especialidades' => ['Masaje descontracturante' => 25000, 'Masaje relajante' => 22000, 'Piedras calientes' => 30000],
            'masajistas' => [['Lucía', 'Gómez', 'masajista@gmail.com'], ['Martín', 'Pérez', 'masajista2@gmail.com']],
        ],
        [
            'nombre_local' => 'Spa Belgrano', 'email' => 'local2@gmail.com', 'cuit' => '30722222222',
            'direccion' => 'Av. Cabildo 1800', 'localidad' => 'Belgrano', 'lat' => -34.5651374, 'lng' => -58.4544413,
            'instagram' => 'spabelgrano', 'slot' => 60,
            'descripcion' => 'Masajes terapéuticos y deportivos. Ideal para después de entrenar o de una semana pesada.',
            'especialidades' => ['Masaje deportivo' => 27000, 'Masaje descontracturante' => 24000, 'Drenaje linfático' => 26000],
            'masajistas' => [['Sofía', 'López', 'masajista3@gmail.com'], ['Diego', 'Fernández', 'masajista4@gmail.com']],
        ],
        [
            'nombre_local' => 'Zen Recoleta', 'email' => 'local3@gmail.com', 'cuit' => '30733333333',
            'direccion' => 'Av. Las Heras 2100', 'piso' => '1° A', 'localidad' => 'Recoleta', 'lat' => -34.5895246, 'lng' => -58.3949546,
            'instagram' => 'zenrecoleta', 'slot' => 90,
            'descripcion' => 'Sesiones largas de 90 minutos con técnicas orientales: shiatsu, reflexología y masaje tailandés.',
            'especialidades' => ['Shiatsu' => 32000, 'Reflexología' => 28000, 'Masaje tailandés' => 35000],
            'masajistas' => [['Valentina', 'Ruiz', 'masajista5@gmail.com']],
        ],
        [
            'nombre_local' => 'Bienestar Caballito', 'email' => 'local4@gmail.com', 'cuit' => '30744444444',
            'direccion' => 'Av. Rivadavia 5100', 'localidad' => 'Caballito', 'lat' => -34.6192056, 'lng' => -58.4379369,
            'instagram' => 'bienestarcaballito', 'slot' => 60,
            'descripcion' => 'Centro de bienestar de barrio, con precios accesibles y turnos de lunes a sábado.',
            'especialidades' => ['Masaje relajante' => 18000, 'Masaje descontracturante' => 20000],
            'masajistas' => [['Camila', 'Torres', 'masajista6@gmail.com'], ['Joaquín', 'Díaz', 'masajista7@gmail.com']],
        ],
        [
            'nombre_local' => 'Masajes San Telmo', 'email' => 'local5@gmail.com', 'cuit' => '30755555555',
            'direccion' => 'Defensa 900', 'localidad' => 'San Telmo', 'lat' => -34.6183818, 'lng' => -58.3714203,
            'instagram' => 'masajessantelmo', 'slot' => 60,
            'descripcion' => 'En una casona antigua de San Telmo. Masajes con aceites esenciales y piedras calientes.',
            'especialidades' => ['Piedras calientes' => 29000, 'Aromaterapia' => 24000],
            'masajistas' => [['Florencia', 'Álvarez', 'masajista8@gmail.com']],
        ],
        [
            'nombre_local' => 'Chacarita Relax', 'email' => 'local6@gmail.com', 'cuit' => '30766666666',
            'direccion' => 'Av. Federico Lacroze 3600', 'localidad' => 'Chacarita', 'lat' => -34.5815682, 'lng' => -58.451827,
            'instagram' => 'chacaritarelax', 'slot' => 45,
            'descripcion' => 'Masajes express de 45 minutos para la hora del almuerzo. Rápido, sin perder calidad.',
            'especialidades' => ['Masaje express' => 15000, 'Masaje descontracturante' => 21000],
            'masajistas' => [['Tomás', 'Romero', 'masajista9@gmail.com']],
        ],
    ];

    private const CLIENTES = [
        ['Cliente', 'Demo', 'client@gmail.com'],
        ['Ana', 'Martínez', 'cliente2@gmail.com'],
        ['Bruno', 'Sosa', 'cliente3@gmail.com'],
        ['Carla', 'Benítez', 'cliente4@gmail.com'],
    ];

    private const COMENTARIOS = [
        [5, 5, 'Excelente atención, salí como nuevo. Muy recomendable.'],
        [5, 4, 'Muy lindo lugar y súper puntuales.'],
        [4, 5, 'La masajista un genio, el lugar un poco chico.'],
        [5, 5, 'De los mejores masajes que me hicieron. Vuelvo seguro.'],
        [4, 4, 'Buena experiencia, precio razonable.'],
        [3, 4, 'Bien en general, tuve que esperar unos minutos.'],
    ];

    /** @var array<string, User> */
    private array $clientes = [];

    public function run(): void
    {
        $plan = Plan::first() ?? Plan::create(['name' => 'Básico', 'price' => 18000, 'currency' => 'ARS', 'is_active' => true]);

        foreach (self::CLIENTES as [$nombre, $apellido, $email]) {
            $this->clientes[$email] = $this->user($email, $nombre, $apellido, Role::CLIENT);
        }

        $locales = [];
        foreach (self::LOCALES as $data) {
            $locales[$data['email']] = $this->local($data, $plan);
        }

        $this->turnosDelCliente($locales);
        $this->turnosDeOtrosClientes($locales);
        $this->solicitudPendiente();
    }

    private function local(array $data, Plan $plan): Local
    {
        $owner = $this->user($data['email'], 'Dueño', $data['nombre_local'], Role::SPA_OWNER);

        $local = Local::updateOrCreate(['email' => $data['email']], [
            'nombre_local' => $data['nombre_local'],
            'direccion' => $data['direccion'],
            'piso' => $data['piso'] ?? null,
            'localidad' => $data['localidad'],
            'cuit' => $data['cuit'],
            'telefono' => '11'.substr($data['cuit'], -8),
            'descripcion' => $data['descripcion'],
            'instagram' => $data['instagram'],
            'latitude' => $data['lat'],
            'longitude' => $data['lng'],
            'status' => LocalStatus::ACTIVE,
            'slot_duration_minutes' => $data['slot'],
            'user_id' => $owner->id,
        ]);

        $especialidades = collect($data['especialidades'])->map(fn ($precio, $nombre) => Especialidad::updateOrCreate(
            ['local_id' => $local->id, 'nombre' => $nombre],
            ['price' => $precio],
        ));

        Subscription::updateOrCreate(['local_id' => $local->id], [
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_start' => now()->startOfMonth(),
            'current_period_end' => now()->endOfMonth(),
        ]);

        foreach ($data['masajistas'] as $i => [$nombre, $apellido, $email]) {
            $user = $this->user($email, $nombre, $apellido, Role::MASSAGE_THERAPIST);

            $therapist = Therapist::updateOrCreate(['user_id' => $user->id], [
                'type' => 'MassageTherapist',
                'local_id' => $local->id,
                'nombre' => $nombre,
                'apellido' => $apellido,
                'email' => $email,
                'activo' => true,
            ]);

            $therapist->especialidades()->sync($especialidades->pluck('id'));

            // Turno mañana (lun–sáb 9 a 19) o tarde (lun–vie 12 a 21), alternando.
            Availability::updateOrCreate(['therapist_id' => $therapist->id], $i % 2 === 0
                ? ['day_of_week' => [1, 2, 3, 4, 5, 6], 'start_time' => '09:00', 'end_time' => '19:00']
                : ['day_of_week' => [1, 2, 3, 4, 5], 'start_time' => '12:00', 'end_time' => '21:00']);
        }

        return $local->load('therapists', 'especialidades');
    }

    /** client@gmail.com: un turno de cada tipo, para mostrar todos los flujos. */
    private function turnosDelCliente(array $locales): void
    {
        $cliente = $this->clientes['client@gmail.com'];
        $palermo = $locales['local@gmail.com'];
        $belgrano = $locales['local2@gmail.com'];
        $recoleta = $locales['local3@gmail.com'];
        $sanTelmo = $locales['local5@gmail.com'];

        // Próximo, con 3 días de anticipación: se cancela al 100% (R2) y se puede reprogramar (R4).
        $this->turno($cliente, $palermo, 0, $this->diaHabil(3)->setTime(11, 0), 'confirmed');

        // Mañana a las 18: si se cancela hoy, reembolso del 50% (R3); se puede reprogramar hasta las 6 de ese día (12 hs antes, R4).
        $this->turno($cliente, $belgrano, 0, $this->diaHabil(1)->setTime(18, 0), 'confirmed');

        // Finalizado hace 3 horas: aparece "Calificar" (CU010, 48 hs).
        $this->turno($cliente, $recoleta, 0, now()->subHours(5)->startOfHour(), 'completed',
            completedAt: now()->subHours(3));

        // Finalizado y calificado la semana pasada.
        $calificado = $this->turno($cliente, $palermo, 1, $this->diaHabil(-7)->setTime(16, 0), 'completed',
            completedAt: $this->diaHabil(-7)->setTime(17, 0));
        $this->resenia($calificado, [5, 5, 'Excelente, Martín es un crack. Vuelvo seguro.']);

        // Finalizado hace 10 días sin calificar: venció el plazo de 48 hs.
        $this->turno($cliente, $sanTelmo, 0, $this->diaHabil(-10)->setTime(12, 0), 'completed',
            completedAt: $this->diaHabil(-10)->setTime(13, 0), reviewStatus: BookingReviewStatus::NOT_RATED);

        // Cancelado por el local con motivo y reembolso del 100% (R1, CU014).
        $cancelado = $this->turno($cliente, $palermo, 0, $this->diaHabil(5)->setTime(15, 0), 'cancelled',
            cancelledBy: BookingCancelledBy::LOCAL, reason: 'La masajista tuvo un problema de salud. Disculpá las molestias.');
        $this->reembolso($cancelado, 100, BookingCancelledBy::LOCAL);
    }

    /** Turnos de otros clientes: llenan los calendarios de los locales y suman reseñas. */
    private function turnosDeOtrosClientes(array $locales): void
    {
        $otros = array_values(array_filter($this->clientes, fn ($u) => $u->email !== 'client@gmail.com'));
        $comentario = 0;

        foreach (array_values($locales) as $l => $local) {
            foreach ($otros as $c => $cliente) {
                // Uno próximo por cliente y local, en distintos días y horarios.
                $this->turno($cliente, $local, $c, $this->diaHabil(2 + $c + $l % 3)->setTime(10 + 2 * $c, 0), 'confirmed');

                // Uno pasado y calificado (para las estrellas del local).
                if ($c < 2) {
                    $inicio = $this->diaHabil(-(3 + 2 * $c + $l))->setTime(14 + $c, 0);
                    $pasado = $this->turno($cliente, $local, $c, $inicio, 'completed', completedAt: $inicio->copy()->addHour());
                    $this->resenia($pasado, self::COMENTARIOS[$comentario++ % count(self::COMENTARIOS)]);
                }
            }
        }
    }

    private function solicitudPendiente(): void
    {
        LocalRegistration::updateOrCreate(['cuit' => '30777777777'], [
            'nombre' => 'Julieta', 'apellido' => 'Moreno',
            'nombre_local' => 'Urquiza Spa', 'direccion' => 'Av. Triunvirato 4300', 'localidad' => 'Villa Urquiza',
            'latitude' => -34.5776639, 'longitude' => -58.4814803,
            'email' => 'urquizaspa@gmail.com', 'telefono' => '1155556666', 'instagram' => 'urquizaspa',
            'descripcion' => 'Queremos sumarnos a BodyFix. Tenemos 3 masajistas y abrimos de lunes a sábado.',
            'status' => LocalRegistrationStatus::PENDING,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────

    private function turno(
        User $cliente, Local $local, int $masajista, Carbon $inicio, string $estado,
        ?Carbon $completedAt = null, ?BookingReviewStatus $reviewStatus = null,
        ?BookingCancelledBy $cancelledBy = null, ?string $reason = null,
    ): Booking {
        $therapist = $local->therapists[$masajista % $local->therapists->count()];
        $especialidad = $local->especialidades[($masajista + $inicio->day) % $local->especialidades->count()];

        $booking = Booking::updateOrCreate([
            'therapist_id' => $therapist->id,
            'date' => $inicio->toDateString(),
            'start_time' => $inicio->format('H:i:s'),
        ], [
            'local_id' => $local->id,
            'especialidad_id' => $especialidad->id,
            'user_id' => $cliente->id,
            'end_time' => $inicio->copy()->addMinutes($local->slot_duration_minutes)->format('H:i:s'),
            'price' => $especialidad->price,
            'state' => $estado,
            'completed_at' => $completedAt,
            'review_status' => $reviewStatus ?? BookingReviewStatus::PENDING,
            'cancelled_by' => $cancelledBy,
            'cancellation_reason' => $reason,
        ]);

        // Pago simulado y aprobado (todo turno confirmado/finalizado/cancelado de la demo se pagó).
        $transaction = $booking->transaction()->firstOrCreate([], [
            'client_id' => $cliente->id,
            'therapist_id' => $therapist->user_id,
            'amount' => $booking->price,
            'currency' => 'ARS',
            'status' => TransactionStatus::COMPLETED,
            'description' => 'Monto — '.$especialidad->nombre,
        ]);

        Payment::firstOrCreate(['transaction_id' => $transaction->id], [
            'user_id' => $cliente->id,
            'currency' => 'ARS',
            'payment_status' => PaymentStatus::APPROVED,
            'payment_method' => PaymentMethod::FAKE,
            'amount' => $booking->price,
        ]);

        return $booking;
    }

    private function resenia(Booking $booking, array $comentario): void
    {
        [$local, $masajista, $texto] = $comentario;

        Review::updateOrCreate(['booking_id' => $booking->id], [
            'user_id' => $booking->user_id,
            'local_id' => $booking->local_id,
            'therapist_id' => $booking->therapist_id,
            'local_score' => $local,
            'therapist_score' => $masajista,
            'comment' => $texto,
        ]);

        $booking->forceFill(['review_status' => BookingReviewStatus::RATED])->save();
    }

    private function reembolso(Booking $booking, int $porcentaje, BookingCancelledBy $by): void
    {
        $payment = $booking->transaction->payments()->first();
        $payment->update(['payment_status' => $porcentaje >= 100 ? PaymentStatus::REFUNDED : PaymentStatus::PARTIALLY_REFUNDED]);
        $booking->transaction->update(['status' => $porcentaje >= 100 ? TransactionStatus::REFUNDED : TransactionStatus::PARTIALLY_REFUNDED]);

        PaymentRefund::updateOrCreate(['payment_id' => $payment->id], [
            'percentage' => $porcentaje,
            'amount' => round((float) $payment->amount * $porcentaje / 100, 2),
            'status' => PaymentRefund::STATUS_SUCCEEDED,
            'cancelled_by' => $by,
        ]);
    }

    /** Hoy + $dias, salteando domingos (los masajistas no atienden). */
    private function diaHabil(int $dias): Carbon
    {
        $dia = today()->addDays($dias);

        return $dia->isSunday() ? $dia->addDays($dias >= 0 ? 1 : -1) : $dia;
    }

    private function user(string $email, string $name, string $lastName, Role $role): User
    {
        $user = User::updateOrCreate(['email' => $email], [
            'name' => $name,
            'last_name' => $lastName,
            'password' => Hash::make('password'),
            'must_change_password' => false,
        ]);
        UserData::firstOrCreate(['user_id' => $user->id]);
        $user->syncRoles([$role->value]);

        return $user;
    }
}
