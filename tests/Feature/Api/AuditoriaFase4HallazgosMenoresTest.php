<?php

namespace Tests\Feature\Api;

use App\Filament\App\Pages\LocalConfiguracion;
use App\Filament\App\Pages\MiPerfilMasajista;
use App\Models\Therapists\Availability;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * Fase 4: hallazgos menores de la auditoría final (B2, B4, B6, B7 y zona horaria).
 */
class AuditoriaFase4HallazgosMenoresTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        // trustHosts() guarda los hosts permitidos en una propiedad estática de Symfony:
        // se limpia para que el test "en producción" no afecte a los siguientes.
        \Illuminate\Http\Request::setTrustedHosts([]);
        parent::tearDown();
    }

    /** B2 (CU009): el retorno del checkout no se rompe con parámetros raros ni los refleja sin filtrar. */
    public function test_mp_return_ignora_estados_desconocidos_y_parametros_invalidos(): void
    {
        $this->get('/api/v1/payments/mp-return?status[]=x&booking_id[]=1')->assertRedirect();

        $location = $this->get('/api/v1/payments/mp-return?status=<script>&booking_id=abc')->headers->get('Location');
        $this->assertStringContainsString('status=pending', $location);
        $this->assertStringNotContainsString('<script>', $location);
        $this->assertStringNotContainsString('abc', $location);

        // MP agrega su propio status=approved a la back_url.
        $this->assertStringContainsString('status=success', $this->get('/api/v1/payments/mp-return?status=approved&booking_id=5')->headers->get('Location'));
    }

    /** B4 (CU009): en producción, sin la clave del webhook no se aceptan notificaciones sin firma. */
    public function test_en_produccion_sin_clave_del_webhook_se_rechaza_la_notificacion(): void
    {
        $this->app['env'] = 'production';
        config(['mercadopago.webhook_secret' => '']);

        $this->postJson('/api/v1/payments/webhook/mercado-pago', ['type' => 'payment', 'data' => ['id' => '123']])
            ->assertStatus(503);
    }

    /** B6 (CU008): un local suspendido por el admin no recibe reservas aunque tenga suscripción. */
    public function test_un_local_suspendido_no_recibe_reservas(): void
    {
        $this->crearEscenario();
        $this->therapist->especialidades()->attach($this->especialidad->id);
        Availability::create(['therapist_id' => $this->therapist->id, 'day_of_week' => [1, 2, 3, 4, 5, 6, 7], 'start_time' => '00:00', 'end_time' => '23:59']);
        $this->local->update(['status' => 'suspended']);
        Sanctum::actingAs($this->client);

        $this->postJson("/api/v1/locals/{$this->local->id}/bookings", [
            'masajista_id' => $this->therapist->id,
            'especialidad_id' => $this->especialidad->id,
            'date' => now()->addDays(2)->toDateString(),
            'start_time' => '10:00',
        ])->assertForbidden();

        $this->assertDatabaseCount('bookings', 0);
    }

    /** B7 (CU013/CU014): en los paneles la contraseña nueva pide al menos 8 caracteres, como en la app. */
    public function test_la_contrasena_nueva_de_los_paneles_tiene_minimo_8_caracteres(): void
    {
        $this->crearEscenario();
        $this->owner->update(['password' => Hash::make('actual-123')]);
        $this->therapistUser->update(['password' => Hash::make('actual-123')]);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $corta = ['current_password' => 'actual-123', 'password' => 'abc1234', 'password_confirmation' => 'abc1234'];

        $this->actingAs($this->owner);
        Livewire::test(LocalConfiguracion::class)->set('passwordData', $corta)->call('savePassword')
            ->assertHasErrors(['passwordData.password']);

        $this->actingAs($this->therapistUser);
        Livewire::test(MiPerfilMasajista::class)->set('passwordData', $corta)->call('savePassword')
            ->assertHasErrors(['passwordData.password']);
    }

    /** Revisión #9 (R2/R3): sin APP_TIMEZONE en el .env, la app usa la hora de Argentina y no UTC. */
    public function test_la_zona_horaria_por_defecto_es_la_de_argentina(): void
    {
        $antes = [$_ENV['APP_TIMEZONE'] ?? null, $_SERVER['APP_TIMEZONE'] ?? null, getenv('APP_TIMEZONE')];
        unset($_ENV['APP_TIMEZONE'], $_SERVER['APP_TIMEZONE']);
        putenv('APP_TIMEZONE');

        try {
            $config = require config_path('app.php');
            $this->assertSame('America/Argentina/Buenos_Aires', $config['timezone']);
        } finally {
            [$env, $server, $put] = $antes;
            if ($env !== null) {
                $_ENV['APP_TIMEZONE'] = $env;
            }
            if ($server !== null) {
                $_SERVER['APP_TIMEZONE'] = $server;
            }
            if ($put !== false) {
                putenv("APP_TIMEZONE={$put}");
            }
        }
    }
}
