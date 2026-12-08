<?php

namespace Tests\Feature\Database;

use App\Enums\BookingReviewStatus;
use App\Enums\LocalRegistrationStatus;
use App\Models\Local;
use App\Models\LocalRegistration;
use App\Models\Review;
use App\Models\Therapists\Booking;
use App\Models\User;
use App\Services\Geo\CabaBounds;
use App\Support\BarriosCaba;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Datos de demostración para mostrar la app: locales de CABA con masajistas,
 * especialidades, horarios y suscripción; turnos del cliente en todos los
 * estados; reseñas y una solicitud de alta pendiente. Se puede correr dos
 * veces sin duplicar nada.
 */
class DatosDeDemoTest extends TestCase
{
    use RefreshDatabase;

    private function sembrar(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);
    }

    public function test_crea_locales_completos_en_caba(): void
    {
        $this->sembrar();

        $locales = Local::with(['therapists', 'especialidades'])->get();
        $this->assertGreaterThanOrEqual(6, $locales->count());

        foreach ($locales as $local) {
            $this->assertTrue($local->hasActiveSubscription(), "{$local->nombre_local} sin suscripción");
            $this->assertContains($local->localidad, BarriosCaba::all());
            $this->assertTrue(CabaBounds::contains((float) $local->latitude, (float) $local->longitude), "{$local->nombre_local} fuera de CABA");
            $this->assertNotEmpty($local->therapists, "{$local->nombre_local} sin masajistas");
            $this->assertNotEmpty($local->especialidades, "{$local->nombre_local} sin especialidades");
            foreach ($local->therapists as $t) {
                $this->assertNotEmpty($t->especialidades, "{$t->nombre} sin especialidades");
                $this->assertTrue(\App\Models\Therapists\Availability::where('therapist_id', $t->id)->exists(), "{$t->nombre} sin horarios");
            }
        }
    }

    public function test_las_cuentas_de_demo_entran_con_password(): void
    {
        $this->sembrar();

        foreach (['admin@gmail.com', 'client@gmail.com', 'local@gmail.com', 'local2@gmail.com', 'masajista@gmail.com', 'masajista2@gmail.com', 'masajista3@gmail.com'] as $email) {
            $user = User::where('email', $email)->first();
            $this->assertNotNull($user, $email);
            $this->assertTrue(\Illuminate\Support\Facades\Hash::check('password', $user->password), $email);
            $this->assertFalse((bool) $user->must_change_password, $email);
        }
    }

    public function test_el_cliente_tiene_turnos_en_todos_los_estados(): void
    {
        $this->sembrar();
        $cliente = User::where('email', 'client@gmail.com')->first();
        $turnos = Booking::where('user_id', $cliente->id)->get();

        $estados = $turnos->map(fn ($b) => $b->state::$name)->unique();
        foreach (['confirmed', 'completed', 'cancelled'] as $estado) {
            $this->assertContains($estado, $estados, "falta un turno {$estado}");
        }

        // Uno próximo con 24 hs o más (se puede cancelar al 100% y reprogramar)
        $this->assertTrue($turnos->contains(fn ($b) => $b->state::$name === 'confirmed' && $b->canBeRescheduled()));
        // Uno finalizado dentro de las 48 hs para calificar
        $this->assertTrue($turnos->contains(fn ($b) => $b->review_status === BookingReviewStatus::PENDING && $b->state::$name === 'completed' && ! $b->reviewWindowExpired()));
        // Todo turno confirmado o finalizado tiene su pago aprobado
        foreach ($turnos->filter(fn ($b) => in_array($b->state::$name, ['confirmed', 'completed'])) as $b) {
            $this->assertTrue($b->transaction?->payments()->exists(), "turno #{$b->id} sin pago");
        }
    }

    public function test_hay_resenias_y_una_solicitud_pendiente(): void
    {
        $this->sembrar();

        $this->assertGreaterThanOrEqual(6, Review::count());
        $this->assertSame(1, LocalRegistration::where('status', LocalRegistrationStatus::PENDING)->count());
    }

    public function test_se_puede_correr_dos_veces_sin_duplicar(): void
    {
        $this->sembrar();
        $locales = Local::count();
        $turnos = Booking::count();

        $this->seed(DemoSeeder::class);

        $this->assertSame($locales, Local::count());
        $this->assertSame($turnos, Booking::count());
    }
}
