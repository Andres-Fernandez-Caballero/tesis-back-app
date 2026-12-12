<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * CU001: registrarse no puede depender del mail de bienvenida. Antes, si el
 * servidor de correo rechazaba el envío (Mailtrap sin cupo), la app mostraba
 * "Error en el servidor" pero la cuenta ya había quedado creada, y al reintentar
 * decía que el mail ya estaba registrado.
 */
class RegistroConMailCaidoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        Mail::extend('rechaza', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Email limit is reached.');
            }

            public function __toString(): string
            {
                return 'rechaza';
            }
        });
        config(['mail.mailers.rechaza' => ['transport' => 'rechaza'], 'mail.default' => 'rechaza']);
    }

    public function test_el_cliente_se_registra_aunque_falle_el_mail_de_bienvenida(): void
    {
        $this->postJson('/api/v1/auth/register/client', [
            'name' => 'Ana', 'last_name' => 'Diaz', 'phone' => '1132009988',
            'birth_date' => '1995-01-12', 'gender' => 'female', 'email' => 'cliente9@test.com',
            'password' => 'secreta12', 'password_confirmation' => 'secreta12',
        ])->assertCreated()->assertJsonStructure(['token']);

        $this->assertSame(1, User::where('email', 'cliente9@test.com')->count());
    }
}
