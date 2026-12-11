<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Despliegue: la landing pide su CSS con la versión del archivo (?v=fecha de modificación).
 * Si no, el navegador sigue usando el CSS viejo guardado después de una actualización
 * (pasó en bodyfixtesis.com: las sugerencias de dirección se veían sin formato).
 */
class LandingCssVersionadoTest extends TestCase
{
    public function test_la_landing_pide_el_css_con_la_version_del_archivo(): void
    {
        $version = filemtime(public_path('css/landing.css'));

        $this->get('/')->assertOk()->assertSee('css/landing.css?v='.$version, false);
    }
}
