<?php

namespace Tests\Unit\Services;

use App\Services\MercadoPagoService;
use Tests\TestCase;

class MercadoPagoPublicUrlTest extends TestCase
{
    public function test_usa_mp_public_url_para_el_webhook_si_esta_configurada(): void
    {
        config(['mercadopago.public_url' => 'https://ejemplo.ngrok-free.dev/']);

        $url = app(MercadoPagoService::class)->publicRoute('payments.webhook.mercado-pago');

        $this->assertStringStartsWith('https://ejemplo.ngrok-free.dev/api/v1/payments/', $url);
    }

    public function test_sin_mp_public_url_usa_la_url_normal(): void
    {
        config(['mercadopago.public_url' => null]);

        $this->assertSame(
            route('payments.webhook.mercado-pago'),
            app(MercadoPagoService::class)->publicRoute('payments.webhook.mercado-pago')
        );
    }
}
