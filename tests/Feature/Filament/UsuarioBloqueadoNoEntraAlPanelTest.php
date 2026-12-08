<?php

namespace Tests\Feature\Filament;

use App\Models\Users\States\BannedUserState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * Fase 4 (M2), CU001: un usuario bloqueado por el admin tampoco entra a los paneles
 * web (/app y /admin). Antes solo se le cortaba la API de la app.
 */
class UsuarioBloqueadoNoEntraAlPanelTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
    }

    public function test_local_bloqueado_no_entra_al_panel(): void
    {
        $this->actingAs($this->owner)->get('/app')->assertSuccessful();

        $this->owner->state->transitionTo(BannedUserState::class);

        $this->actingAs($this->owner->fresh())->get('/app')->assertForbidden();
    }

    public function test_masajista_bloqueado_no_entra_al_panel(): void
    {
        $this->therapistUser->state->transitionTo(BannedUserState::class);

        $this->actingAs($this->therapistUser->fresh())->get('/app')->assertForbidden();
    }
}
