<?php

namespace Tests\Feature\Api;

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Fase 2 (seguridad): los listados de usuarios y el envío manual de
 * notificaciones eran públicos. Solo el admin puede usarlos.
 */
class RutasProtegidasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public static function rutasDeListadoDeUsuarios(): array
    {
        return [
            'todos'       => ['/api/v1/users'],
            'clientes'    => ['/api/v1/users/clients'],
            'masajistas'  => ['/api/v1/users/therapists'],
        ];
    }

    /** @dataProvider rutasDeListadoDeUsuarios */
    public function test_listado_de_usuarios_requiere_autenticacion(string $url): void
    {
        $this->getJson($url)->assertUnauthorized();
    }

    /** @dataProvider rutasDeListadoDeUsuarios */
    public function test_un_cliente_no_puede_listar_usuarios(string $url): void
    {
        Sanctum::actingAs(User::factory()->create()->assignRole(Role::CLIENT));

        $this->getJson($url)->assertForbidden();
    }

    /** @dataProvider rutasDeListadoDeUsuarios */
    public function test_el_admin_puede_listar_usuarios(string $url): void
    {
        Sanctum::actingAs(User::factory()->create()->assignRole(Role::ADMIN));

        $this->getJson($url)->assertOk();
    }

    public function test_enviar_notificacion_requiere_autenticacion(): void
    {
        Notification::fake();
        $destino = User::factory()->create();

        $this->postJson('/api/v1/notifications/send-notification', [
            'user_id' => $destino->id, 'title' => 'Hackeado', 'body' => 'spam',
        ])->assertUnauthorized();

        Notification::assertNothingSent();
    }

    public function test_un_cliente_no_puede_enviar_notificaciones_a_otros(): void
    {
        Notification::fake();
        $destino = User::factory()->create();
        Sanctum::actingAs(User::factory()->create()->assignRole(Role::CLIENT));

        $this->postJson('/api/v1/notifications/send-notification', [
            'user_id' => $destino->id, 'title' => 'Hackeado', 'body' => 'spam',
        ])->assertForbidden();

        Notification::assertNothingSent();
    }

    public function test_el_admin_puede_enviar_notificaciones_y_se_valida_el_destino(): void
    {
        Notification::fake();
        Sanctum::actingAs(User::factory()->create()->assignRole(Role::ADMIN));

        $this->postJson('/api/v1/notifications/send-notification', ['user_id' => 999999])
            ->assertUnprocessable();

        $destino = User::factory()->create();
        $this->postJson('/api/v1/notifications/send-notification', [
            'user_id' => $destino->id, 'title' => 'Aviso', 'body' => 'Mensaje del admin',
        ])->assertOk();

        Notification::assertSentTo($destino, \App\Notifications\UserNotification::class);
    }
}
