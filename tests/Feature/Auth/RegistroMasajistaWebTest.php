<?php

namespace Tests\Feature\Auth;

use Tests\TestCase;

class RegistroMasajistaWebTest extends TestCase
{
    public function test_la_pagina_publica_de_registro_de_masajistas_ya_no_existe(): void
    {
        $this->get('/register/therapist')->assertNotFound();
    }
}
