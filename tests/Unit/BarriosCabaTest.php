<?php

namespace Tests\Unit;

use App\Support\BarriosCaba;
use PHPUnit\Framework\TestCase;

/** CU006/CU015: el nombre que da Google se lleva al barrio oficial de CABA. */
class BarriosCabaTest extends TestCase
{
    public function test_reconoce_barrios_con_o_sin_tildes_y_variantes(): void
    {
        $this->assertSame('Núñez', BarriosCaba::match('Nuñez'));
        $this->assertSame('Villa del Parque', BarriosCaba::match('villa del parque'));
        $this->assertSame('Monserrat', BarriosCaba::match('Montserrat'));
        $this->assertSame('Vélez Sarsfield', BarriosCaba::match('Velez Sarsfield'));
    }

    public function test_devuelve_null_si_no_es_un_barrio_de_caba(): void
    {
        $this->assertNull(BarriosCaba::match('Comuna 14'));
        $this->assertNull(BarriosCaba::match('Vicente López'));
        $this->assertNull(BarriosCaba::match(null));
    }
}
