<?php

namespace Tests\Feature\Api;

use Tests\TestCase;

/**
 * CU020 — el local paga la suscripción desde el panel. Mercado Pago vuelve a
 * una back_url pública (ngrok), pero la sesión del panel está en APP_URL
 * (localhost): el retorno tiene que llevar al panel en APP_URL, no al host
 * público, o el dueño tendría que volver a iniciar sesión.
 */
class RetornoDelCheckoutDeSuscripcionTest extends TestCase
{
    public function test_el_retorno_de_mercado_pago_lleva_al_panel_en_app_url(): void
    {
        config(['app.url' => 'http://localhost:8000']);

        $this->get('https://bodyfix-test.ngrok-free.dev/api/v1/subscriptions/mp-return?status=success&subscription_id=3')
            ->assertRedirect('http://localhost:8000/app/suscripcion?status=success');
    }

    public function test_un_estado_desconocido_se_trata_como_pendiente(): void
    {
        config(['app.url' => 'http://localhost:8000']);

        $this->get('/api/v1/subscriptions/mp-return?status=<script>&subscription_id=3')
            ->assertRedirect('http://localhost:8000/app/suscripcion?status=pending');
    }
}
