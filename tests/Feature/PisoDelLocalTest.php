<?php

namespace Tests\Feature;

use App\Enums\LocalRegistrationStatus;
use App\Enums\Role;
use App\Filament\Admin\Resources\LocalRegistrationResource\Pages\ListLocalRegistrations;
use App\Filament\Admin\Resources\LocalResource\Pages\EditLocal;
use App\Models\Local;
use App\Models\LocalRegistration;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU015/CU013: el local puede indicar un piso o departamento (opcional), por
 * ejemplo "3° B". Se carga en el registro de la landing, pasa al local al
 * aprobarse la solicitud (CU016), se edita en "Mi Local" y lo ve la app.
 */
class PisoDelLocalTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->crearEscenario();
    }

    private function registrar(array $overrides = [])
    {
        return $this->postJson('/registrar-local', array_merge([
            'nombre' => 'Ana', 'apellido' => 'Pérez', 'nombre_local' => 'Spa en Altura',
            'direccion' => 'Av. Santa Fe 3200', 'cuit' => '30712345678',
            'email' => 'spa-altura@example.com', 'telefono' => '1122334455', 'localidad' => 'Palermo',
            'latitude' => -34.5893, 'longitude' => -58.4101,
        ], $overrides));
    }

    public function test_el_registro_guarda_el_piso_opcional(): void
    {
        $this->registrar(['piso' => '3° B'])->assertOk();

        $this->assertSame('3° B', LocalRegistration::first()->piso);
    }

    public function test_el_piso_no_es_obligatorio(): void
    {
        $this->registrar()->assertOk();

        $this->assertNull(LocalRegistration::first()->piso);
    }

    public function test_el_piso_tiene_un_largo_maximo(): void
    {
        $this->registrar(['piso' => str_repeat('x', 31)])->assertUnprocessable()->assertJsonValidationErrors('piso');
    }

    public function test_el_formulario_de_la_landing_pide_el_piso(): void
    {
        $this->get('/')->assertOk()->assertSee('id="f-piso"', false);
    }

    public function test_al_aprobar_la_solicitud_el_local_conserva_el_piso(): void
    {
        $admin = User::factory()->create(['must_change_password' => false]);
        $admin->assignRole(Role::ADMIN);

        $registration = LocalRegistration::create([
            'nombre' => 'Ana', 'apellido' => 'Pérez', 'nombre_local' => 'Spa en Altura',
            'direccion' => 'Av. Santa Fe 3200', 'piso' => '3° B', 'cuit' => '30712345678',
            'email' => 'spa-altura@example.com', 'telefono' => '1122334455', 'localidad' => 'Palermo',
            'latitude' => -34.5893, 'longitude' => -58.4101, 'status' => LocalRegistrationStatus::PENDING,
        ]);

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListLocalRegistrations::class)->callTableAction('aprobar', $registration);

        $this->assertSame('3° B', Local::where('local_registration_id', $registration->id)->first()->piso);
    }

    /** Cambio del 17/12/2026: el piso lo carga, cambia y borra solo el admin. */
    public function test_el_admin_puede_cargar_cambiar_y_borrar_el_piso(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::ADMIN);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(EditLocal::class, ['record' => $this->local->getKey()])
            ->fillForm(['piso' => '5° A'])->call('save');
        $this->assertSame('5° A', $this->local->fresh()->piso);

        Livewire::test(EditLocal::class, ['record' => $this->local->getKey()])
            ->assertFormSet(['piso' => '5° A'])
            ->fillForm(['piso' => ''])
            ->call('save');
        $this->assertNull($this->local->fresh()->piso);
    }

    public function test_la_app_recibe_el_piso_del_local(): void
    {
        $this->local->update(['piso' => '2° C']);

        $locales = collect($this->getJson('/api/v1/locals')->assertOk()->json('data'));

        $this->assertSame('2° C', $locales->firstWhere('id', $this->local->id)['piso']);
    }
}
