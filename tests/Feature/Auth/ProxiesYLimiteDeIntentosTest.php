<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Fase 4 (A1/A2), CU001/CU004: los encabezados X-Forwarded-* solo se aceptan de proxies
 * configurados. Si no, cualquiera cambia la IP (y esquiva el límite de intentos del
 * login) o el host de los links que arma la app.
 */
class ProxiesYLimiteDeIntentosTest extends TestCase
{
    use RefreshDatabase;

    private function loginFallido(string $email, array $server = []): \Illuminate\Testing\TestResponse
    {
        return $this->withServerVariables($server)
            ->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'incorrecta']);
    }

    public function test_cambiar_x_forwarded_for_no_esquiva_el_limite_del_login(): void
    {
        User::factory()->create(['email' => 'victima@gmail.com']);

        foreach (range(1, 5) as $i) {
            $this->loginFallido('victima@gmail.com', ['HTTP_X_FORWARDED_FOR' => "10.0.0.{$i}"]);
        }

        $this->loginFallido('victima@gmail.com', ['HTTP_X_FORWARDED_FOR' => '10.0.0.99'])
            ->assertStatus(429);
    }

    public function test_el_limite_por_email_frena_ataques_desde_muchas_ips(): void
    {
        User::factory()->create(['email' => 'victima@gmail.com']);

        foreach (range(1, 10) as $i) {
            $this->loginFallido('Victima@gmail.com', ['REMOTE_ADDR' => "10.0.1.{$i}"]);
        }

        $this->loginFallido('victima@gmail.com', ['REMOTE_ADDR' => '10.0.1.200'])->assertStatus(429);
    }

    public function test_x_forwarded_host_no_cambia_los_links_que_arma_la_app(): void
    {
        Route::get('/_link-de-prueba', fn () => url('/reset'));

        $this->withServerVariables(['HTTP_X_FORWARDED_HOST' => 'atacante.example'])
            ->get('/_link-de-prueba')
            ->assertDontSee('atacante.example');
    }
}
