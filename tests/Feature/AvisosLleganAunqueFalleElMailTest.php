<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Models\Therapists\States\Booking\BookingConfirmed;
use App\Models\Therapists\States\Booking\BookingPendingPayment;
use App\Models\User;
use App\Notifications\UserNotification;
use App\Services\MercadoPagoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU003/CU007/CU010: los avisos de la app (campanita) no pueden depender del mail.
 * En producción los avisos se mandan en el momento (sin cola): si el servidor de
 * correo rechazaba el envío (p. ej. Mailtrap sin cupo), el aviso nunca se guardaba
 * y el cliente no veía ni el pago aprobado ni la cancelación.
 */
class AvisosLleganAunqueFalleElMailTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    private function mailQueRechazaTodo(): void
    {
        config(['queue.default' => 'sync']);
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

    /** CU003: con el mail caído, el pago se procesa y avisan al cliente, al local y al masajista. */
    public function test_el_pago_aprobado_avisa_a_todos_aunque_el_mail_falle(): void
    {
        config(['mercadopago.access_token' => 'TEST-fake-access-token', 'mercadopago.webhook_secret' => null]);
        $this->crearEscenario();
        $this->mailQueRechazaTodo();

        $booking = $this->crearReserva(BookingPendingPayment::$name);
        $this->agregarPago($booking, PaymentStatus::PENDING, externalId: null, preferenceId: 'pref-mail');

        $this->partialMock(MercadoPagoService::class, function (MockInterface $mock) use ($booking) {
            $mock->shouldReceive('getPaymentById')->andReturn((object) [
                'id' => 7301, 'status' => 'approved', 'transaction_amount' => (float) $booking->price,
                'currency_id' => 'ARS', 'external_reference' => 'booking:'.$booking->id,
                'date_created' => now()->toIso8601String(),
            ]);
        });

        $this->postJson('/api/v1/payments/webhook/mercado-pago?data.id=7301&type=payment', ['type' => 'payment', 'data' => ['id' => '7301']])
            ->assertOk()->assertJson(['status' => 'processed']);

        $this->assertInstanceOf(BookingConfirmed::class, $booking->fresh()->state);
        $this->assertSame('Pago Aprobado', $this->client->notifications()->first()?->data['title']);
        $this->assertSame(1, $this->owner->notifications()->count());
        $this->assertSame(1, $this->therapistUser->notifications()->count());
    }

    public function test_el_aviso_queda_en_la_app_aunque_el_mail_falle(): void
    {
        $this->mailQueRechazaTodo();

        $cliente = User::factory()->create();

        try {
            $cliente->notify(new UserNotification(title: 'Pago Aprobado', body: 'Tu turno está confirmado.'));
        } catch (\Throwable) {
            // quien manda el aviso ya registra el error del mail; lo que importa es la app
        }

        $this->assertSame(1, $cliente->notifications()->count());
        $this->assertSame('Pago Aprobado', $cliente->notifications()->first()->data['title']);
    }

    public function test_el_mail_es_el_ultimo_canal(): void
    {
        $canales = (new UserNotification(title: 't', body: 'b'))->via(User::factory()->make());

        $this->assertSame('database', $canales[0]);
        $this->assertSame(\App\Broadcasting\SafeMailChannel::class, end($canales));
    }

    /** CU010: finalizar un turno no tira error aunque el mail del aviso falle (el aviso queda en la app). */
    public function test_un_fallo_del_mail_no_corta_a_quien_manda_el_aviso(): void
    {
        $this->mailQueRechazaTodo();
        $cliente = User::factory()->create();

        // Sin try/catch: si el mail rompiera, este llamado tiraría la excepción.
        $cliente->notify(new UserNotification(title: '¡Turno finalizado! ⭐', body: 'Calificá el servicio.'));

        $this->assertSame(1, $cliente->notifications()->count());
    }
}
