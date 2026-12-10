<?php

namespace Tests\Feature\Api;

use App\Services\Payments\AppReturnUrl;
use Tests\TestCase;

/**
 * Fase 4 (M3), CU009: después del checkout el backend redirige a la URL de retorno
 * de la app. Las de Expo Go (exp://) solo valen en desarrollo y hacia la red local;
 * si no, cualquiera podría mandar al cliente a otro proyecto de Expo (open redirect).
 */
class UrlDeRetornoDeLaAppTest extends TestCase
{
    public function test_en_desarrollo_acepta_expo_go_en_la_red_local(): void
    {
        $this->assertTrue(AppReturnUrl::isAllowed('exp://192.168.68.105:8082/--/payment-callback'));
        $this->assertTrue(AppReturnUrl::isAllowed('exp://localhost:8082/--/payment-callback'));
        $this->assertTrue(AppReturnUrl::isAllowed('bodyfix://payment-callback'));
    }

    public function test_expo_go_hacia_un_host_publico_no_se_acepta(): void
    {
        $this->assertFalse(AppReturnUrl::isAllowed('exp://u.expo.dev/proyecto-ajeno/--/x'));
        $this->assertFalse(AppReturnUrl::isAllowed('exps://8.8.8.8/--/x'));
    }

    public function test_en_produccion_solo_se_acepta_el_esquema_de_la_app(): void
    {
        $this->app['env'] = 'production';

        $this->assertFalse(AppReturnUrl::isAllowed('exp://192.168.68.105:8082/--/payment-callback'));
        $this->assertTrue(AppReturnUrl::isAllowed('bodyfix://payment-callback'));
    }

    public function test_un_esquema_web_configurado_por_error_no_habilita_cualquier_url(): void
    {
        config(['mercadopago.mobile_scheme' => 'https']);

        $this->assertFalse(AppReturnUrl::isAllowed('https://atacante.example/'));
    }

    /** Para probar con Expo Go contra el servidor de producción (Hostinger) se habilita a propósito. */
    public function test_en_produccion_expo_go_se_puede_habilitar_con_una_variable(): void
    {
        $this->app['env'] = 'production';
        config(['mercadopago.allow_expo_go_return' => true]);

        $this->assertTrue(AppReturnUrl::isAllowed('exp://192.168.1.91:8082/--/payment-callback'));
        $this->assertFalse(AppReturnUrl::isAllowed('exp://u.expo.dev/proyecto-ajeno/--/x'));
    }
}
