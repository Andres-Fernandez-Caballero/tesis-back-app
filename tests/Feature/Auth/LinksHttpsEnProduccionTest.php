<?php

namespace Tests\Feature\Auth;

use App\Providers\AppServiceProvider;
use Tests\TestCase;

/**
 * Despliegue en Hostinger: la CDN termina el https y le habla a Laravel por http.
 * En producción los links (estilos, redirects, mails) tienen que salir siempre con
 * el esquema y el host de APP_URL, aunque no se confíe en los encabezados del proxy.
 */
class LinksHttpsEnProduccionTest extends TestCase
{
    public function test_en_produccion_los_links_usan_https_de_app_url(): void
    {
        config(['app.url' => 'https://bodyfixtesis.com']);
        $this->app['env'] = 'production';
        (new AppServiceProvider($this->app))->boot();

        $this->assertSame('https://bodyfixtesis.com/build/app.css', asset('build/app.css'));
        $this->assertSame('https://bodyfixtesis.com/login', url('/login'));
    }
}
