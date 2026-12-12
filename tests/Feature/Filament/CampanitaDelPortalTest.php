<?php

namespace Tests\Feature\Filament;

use App\Models\User;
use App\Notifications\UserNotification;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CU003/CU007: el local y el masajista ven sus avisos (turno confirmado, cancelado,
 * etc.) en la campanita del portal /app, igual que el admin en /admin.
 */
class CampanitaDelPortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_los_dos_paneles_tienen_campanita()
    {
        $this->assertTrue(Filament::getPanel('app')->hasDatabaseNotifications());
        $this->assertTrue(Filament::getPanel('admin')->hasDatabaseNotifications());
    }

    public function test_los_avisos_se_guardan_en_el_formato_que_lee_la_campanita_y_la_app()
    {
        $local = User::factory()->create();
        $local->notify(new UserNotification(title: 'Nuevo turno confirmado', body: 'Ana reservó un turno.', data: ['bookingId' => 7]));

        $aviso = $local->notifications()->first();

        // La campanita de Filament solo muestra los avisos con format = filament
        $this->assertSame(1, $local->notifications()->where('data->format', 'filament')->count());
        // La app (API /notifications) sigue leyendo title, body y data
        $this->assertSame('Nuevo turno confirmado', $aviso->data['title']);
        $this->assertSame('Ana reservó un turno.', $aviso->data['body']);
        $this->assertSame(['bookingId' => 7], $aviso->data['data']);
    }
}
