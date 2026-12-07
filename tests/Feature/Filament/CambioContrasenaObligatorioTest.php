<?php

namespace Tests\Feature\Filament;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU024: cambio de contraseña obligatorio en el primer ingreso.
 * Con la contraseña temporal solo quedan disponibles "Escritorio" y
 * "Suscripción" (con un aviso para cambiarla); todo lo demás redirige a
 * la página de cambio de contraseña.
 */
class CambioContrasenaObligatorioTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    private const AVISO = 'Tenés que cambiar tu contraseña temporal';

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
        $this->owner->update(['must_change_password' => true, 'password' => Hash::make('temporal123')]);
    }

    public function test_con_contrasena_temporal_el_escritorio_esta_disponible_con_aviso(): void
    {
        $this->actingAs($this->owner)->get('/app')
            ->assertOk()
            ->assertSee(self::AVISO)
            ->assertSee('/app/cambiar-contrasena', false);
    }

    public function test_con_contrasena_temporal_la_suscripcion_esta_disponible_con_aviso(): void
    {
        $this->actingAs($this->owner)->get('/app/suscripcion')
            ->assertOk()
            ->assertSee(self::AVISO);
    }

    public function test_con_contrasena_temporal_el_resto_del_portal_redirige_a_cambiarla(): void
    {
        // CU024 flujo alternativo: intenta usar otra sección sin cambiar la contraseña
        foreach (['/app/calendario-local', '/app/local-configuracion'] as $url) {
            $this->actingAs($this->owner)->get($url)
                ->assertRedirect('/app/cambiar-contrasena');
        }
    }

    public function test_el_masajista_con_contrasena_temporal_ve_el_escritorio_pero_no_su_calendario(): void
    {
        $this->therapistUser->update(['must_change_password' => true]);

        $this->actingAs($this->therapistUser)->get('/app')->assertOk()->assertSee(self::AVISO);
        $this->actingAs($this->therapistUser)->get('/app/mi-calendario')
            ->assertRedirect('/app/cambiar-contrasena');
    }

    public function test_la_pagina_de_cambio_y_el_logout_siguen_disponibles(): void
    {
        $this->actingAs($this->owner)->get('/app/cambiar-contrasena')
            ->assertOk()
            ->assertDontSee(self::AVISO);

        $this->actingAs($this->owner)->post('/app/logout')->assertRedirect();
        $this->assertGuest();
    }

    public function test_tras_cambiar_la_contrasena_el_acceso_es_normal_y_sin_aviso(): void
    {
        $this->owner->update(['must_change_password' => false]);

        $this->actingAs($this->owner)->get('/app/calendario-local')->assertOk();
        $this->actingAs($this->owner)->get('/app')->assertOk()->assertDontSee(self::AVISO);
        $this->actingAs($this->owner)->get('/app/suscripcion')->assertOk()->assertDontSee(self::AVISO);
    }
}
