<?php

namespace Tests\Feature\Filament;

use App\Filament\App\Pages\LocalConfiguracion;
use App\Filament\App\Pages\MiPerfilMasajista;
use App\Filament\App\Resources\MasajistasResource\Pages\CreateMasajista;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU017/CU019: al subir la foto del masajista o la imagen del local se puede
 * recortar y encuadrar. La foto del masajista se recorta cuadrada (en la app
 * se ve en un círculo) y la del local en 2:1 (la tarjeta del listado y la portada del detalle).
 */
class EncuadreDeFotosTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    private function editorConProporcion(string $proporcion): \Closure
    {
        return fn (FileUpload $field) => $field->hasImageEditor() && $field->getImageCropAspectRatio() === $proporcion;
    }

    public function test_el_local_encuadra_la_foto_del_masajista_cuadrada()
    {
        $this->actingAs($this->owner);
        Livewire::test(CreateMasajista::class)->assertFormFieldExists('foto_url', 'form', $this->editorConProporcion('1:1'));
    }

    public function test_el_masajista_encuadra_su_foto_cuadrada()
    {
        $this->actingAs($this->therapistUser);
        Livewire::test(MiPerfilMasajista::class)->assertFormFieldExists('foto_url', 'fotoForm', $this->editorConProporcion('1:1'));
    }

    public function test_el_local_encuadra_su_imagen_apaisada()
    {
        $this->actingAs($this->owner);
        Livewire::test(LocalConfiguracion::class)->assertFormFieldExists('image', 'form', $this->editorConProporcion('2:1'));
    }
}
