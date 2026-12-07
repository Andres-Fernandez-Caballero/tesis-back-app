<?php

namespace Tests\Feature\Filament;

use App\Enums\Role;
use App\Filament\App\Pages\CalendarioLocal;
use App\Filament\App\Widgets\CalendarioLocalWidget;
use App\Models\Local;
use App\Models\Therapists\Booking;
use App\Models\Therapists\Therapist;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU008: Ver agenda del local / masajistas.
 * El calendario muestra solo turnos del local, por defecto los confirmados y
 * finalizados, con filtro por masajista y opción de ver el resto de estados.
 */
class CalendarioLocalTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    private Therapist $otroMasajista;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();

        $this->otroMasajista = Therapist::create([
            'type' => 'MassageTherapist',
            'local_id' => $this->local->id,
            'nombre' => 'Otro',
            'apellido' => 'Masajista',
            'activo' => true,
        ]);
    }

    private function rango(): array
    {
        return [
            'start' => now()->subDays(10)->toIso8601String(),
            'end' => now()->addDays(10)->toIso8601String(),
            'timezone' => 'UTC',
        ];
    }

    private function idsDe(array $events): array
    {
        $ids = array_column($events, 'id');
        sort($ids);

        return $ids;
    }

    private function reservaDeOtroLocal(): Booking
    {
        $owner = User::factory()->create(['must_change_password' => false])->assignRole(Role::SPA_OWNER);
        $local = Local::create([
            'nombre_local' => 'Otro spa', 'direccion' => 'Calle 1', 'cuit' => '20999999999',
            'telefono' => '1100000000', 'email' => 'otro@test.com', 'status' => 'active',
            'slot_duration_minutes' => 60, 'user_id' => $owner->id,
        ]);
        $masajista = Therapist::create([
            'type' => 'MassageTherapist', 'local_id' => $local->id,
            'nombre' => 'Ajeno', 'apellido' => 'X', 'activo' => true,
        ]);
        $inicio = now()->addDays(2)->setTime(11, 0);

        return Booking::create([
            'therapist_id' => $masajista->id,
            'local_id' => $local->id,
            'user_id' => $this->client->id,
            'date' => $inicio->toDateString(),
            'start_time' => $inicio->format('H:i:s'),
            'end_time' => $inicio->copy()->addHour()->format('H:i:s'),
            'price' => 100,
            'state' => 'confirmed',
        ]);
    }

    public function test_por_defecto_el_calendario_muestra_solo_confirmados_y_finalizados_del_local(): void
    {
        // CU008 flujo principal: solo reservas confirmadas (y finalizadas pasadas)
        $confirmada = $this->crearReserva('confirmed');
        $finalizada = $this->crearReserva('completed', now()->subDays(2)->setTime(10, 0));
        $this->crearReserva('pending_payment', now()->addDays(4)->setTime(10, 0));
        $this->crearReserva('cancelled', now()->addDays(5)->setTime(10, 0));
        $this->crearReserva('expired', now()->subDays(3)->setTime(10, 0));
        $this->reservaDeOtroLocal();

        $this->actingAs($this->owner);
        $events = (new CalendarioLocalWidget)->fetchEvents($this->rango());

        $this->assertSame($this->idsDe([['id' => $confirmada->id], ['id' => $finalizada->id]]), $this->idsDe($events));
    }

    public function test_mostrar_todos_los_estados_incluye_pendientes_cancelados_y_vencidos_pero_no_otros_locales(): void
    {
        $esperadas = [
            $this->crearReserva('confirmed')->id,
            $this->crearReserva('pending_payment', now()->addDays(4)->setTime(10, 0))->id,
            $this->crearReserva('cancelled', now()->addDays(5)->setTime(10, 0))->id,
            $this->crearReserva('expired', now()->subDays(3)->setTime(10, 0))->id,
        ];
        sort($esperadas);
        $this->reservaDeOtroLocal();

        $this->actingAs($this->owner);
        $widget = new CalendarioLocalWidget;
        $widget->mostrarTodosLosEstados = true;

        $this->assertSame($esperadas, $this->idsDe($widget->fetchEvents($this->rango())));
    }

    public function test_el_filtro_por_masajista_muestra_solo_sus_turnos(): void
    {
        $delPrimero = $this->crearReserva('confirmed');
        $this->therapist = $this->otroMasajista;
        $delSegundo = $this->crearReserva('confirmed', now()->addDays(1)->setTime(15, 0));

        $this->actingAs($this->owner);
        $widget = new CalendarioLocalWidget;

        $widget->masajistaId = $this->otroMasajista->id;
        $this->assertSame([$delSegundo->id], $this->idsDe($widget->fetchEvents($this->rango())));

        $widget->masajistaId = null; // "Todos"
        $this->assertCount(2, $widget->fetchEvents($this->rango()));
        $this->assertNotNull($delPrimero);
    }

    public function test_filtrar_por_un_masajista_de_otro_local_no_devuelve_turnos_ajenos(): void
    {
        $ajena = $this->reservaDeOtroLocal();

        $this->actingAs($this->owner);
        $widget = new CalendarioLocalWidget;
        $widget->masajistaId = $ajena->therapist_id;

        $this->assertSame([], $widget->fetchEvents($this->rango()));
    }

    public function test_el_rango_de_fechas_limita_los_eventos(): void
    {
        $this->crearReserva('confirmed', now()->addDays(30)->setTime(10, 0));

        $this->actingAs($this->owner);

        $this->assertSame([], (new CalendarioLocalWidget)->fetchEvents($this->rango()));
    }

    public function test_la_pagina_ofrece_solo_los_masajistas_del_local_y_avisa_al_widget_al_filtrar(): void
    {
        $ajena = $this->reservaDeOtroLocal();

        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $page = Livewire::test(CalendarioLocal::class)->assertOk();

        $opciones = $page->instance()->masajistasDelLocal();
        $this->assertArrayHasKey($this->therapist->id, $opciones);
        $this->assertArrayHasKey($this->otroMasajista->id, $opciones);
        $this->assertArrayNotHasKey($ajena->therapist_id, $opciones);

        $page->set('filtros.masajista_id', $this->otroMasajista->id)
            ->assertDispatched('calendario-local-filtros', masajistaId: $this->otroMasajista->id, mostrarTodosLosEstados: false);

        $page->set('filtros.mostrar_todos', true)
            ->assertDispatched('calendario-local-filtros', masajistaId: $this->otroMasajista->id, mostrarTodosLosEstados: true);
    }

    public function test_el_widget_aplica_los_filtros_recibidos_de_la_pagina(): void
    {
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));

        Livewire::test(CalendarioLocalWidget::class)
            ->dispatch('calendario-local-filtros', masajistaId: $this->otroMasajista->id, mostrarTodosLosEstados: true)
            ->assertSet('masajistaId', $this->otroMasajista->id)
            ->assertSet('mostrarTodosLosEstados', true)
            ->assertDispatched('filament-fullcalendar--refresh');
    }

    public function test_la_pagina_del_calendario_carga_para_el_dueno(): void
    {
        $this->crearReserva('confirmed');

        $this->actingAs($this->owner)->get('/app/calendario-local')->assertOk()->assertSee('Masajista');
    }
}
