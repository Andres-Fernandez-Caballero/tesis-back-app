<?php

namespace Tests\Concerns;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\TransactionStatus;
use App\Models\Especialidad;
use App\Models\Local;
use App\Models\Payments\Payment;
use App\Models\Subscriptions\Plan;
use App\Models\Subscriptions\Subscription;
use App\Models\Therapists\Booking;
use App\Models\Therapists\Therapist;
use App\Models\User;
use App\Services\MercadoPagoService;
use App\Services\Payments\RefundOutcome;
use Carbon\Carbon;
use Database\Seeders\RoleSeeder;
use Mockery\MockInterface;

/**
 * Escenario completo de una reserva: dueño de local, local con suscripción
 * activa, masajista con usuario, cliente, turno, transacción y pago de MP.
 */
trait CreaReservaPagada
{
    protected User $owner;

    protected Local $local;

    protected User $therapistUser;

    protected Therapist $therapist;

    protected Especialidad $especialidad;

    protected User $client;

    protected function crearEscenario(): void
    {
        $this->seed(RoleSeeder::class);

        $this->owner = User::factory()->create(['must_change_password' => false]);
        $this->owner->assignRole(Role::SPA_OWNER);

        $this->local = Local::create([
            'nombre_local' => 'Spa de Prueba',
            'direccion' => 'Calle Falsa 123',
            'cuit' => '20304050607',
            'telefono' => '1122334455',
            'email' => 'spa@test.com',
            'status' => 'active',
            'slot_duration_minutes' => 60,
            'user_id' => $this->owner->id,
        ]);

        $plan = Plan::create(['name' => 'Básico', 'price' => 1000, 'currency' => 'ARS', 'is_active' => true]);
        Subscription::create([
            'local_id' => $this->local->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        $this->therapistUser = User::factory()->create(['must_change_password' => false]);
        $this->therapistUser->assignRole(Role::MASSAGE_THERAPIST);

        $this->therapist = Therapist::create([
            'type' => 'MassageTherapist',
            'local_id' => $this->local->id,
            'user_id' => $this->therapistUser->id,
            'nombre' => 'Masajista',
            'apellido' => 'De Prueba',
            'activo' => true,
        ]);

        $this->especialidad = Especialidad::create(['local_id' => $this->local->id, 'nombre' => 'Descontracturante', 'price' => 100]);

        $this->client = User::factory()->create(['name' => 'Ana', 'last_name' => 'Pérez', 'must_change_password' => false]);
        $this->client->assignRole(Role::CLIENT);
    }

    protected function crearReserva(string $state, ?Carbon $inicio = null, int $precio = 100): Booking
    {
        $inicio ??= now()->addDays(3)->setTime(10, 0);

        return Booking::create([
            'therapist_id' => $this->therapist->id,
            'local_id' => $this->local->id,
            'especialidad_id' => $this->especialidad->id,
            'user_id' => $this->client->id,
            'date' => $inicio->toDateString(),
            'start_time' => $inicio->format('H:i:s'),
            'end_time' => $inicio->copy()->addHour()->format('H:i:s'),
            'price' => $precio,
            'state' => $state,
        ]);
    }

    protected function agregarPago(
        Booking $booking,
        PaymentStatus $status = PaymentStatus::APPROVED,
        ?string $externalId = '1234567890',
        string $preferenceId = 'pref-123',
    ): Payment {
        $transaction = $booking->transaction()->create([
            'client_id' => $booking->user_id,
            'therapist_id' => $this->therapistUser->id,
            'amount' => $booking->price,
            'currency' => 'ARS',
            'status' => $status === PaymentStatus::APPROVED ? TransactionStatus::COMPLETED : TransactionStatus::PENDING,
            'description' => 'Monto de prueba',
        ]);

        return Payment::create([
            'user_id' => $booking->user_id,
            'transaction_id' => $transaction->id,
            'currency' => 'ARS',
            'payment_status' => $status,
            'payment_method' => PaymentMethod::MERCADO_PAGO,
            'amount' => $booking->price,
            'external_id' => $externalId,
            'preference_id' => $preferenceId,
        ]);
    }

    /**
     * Reemplaza solo refund() del servicio de MP (nunca se llama a la API real).
     * Devuelve las llamadas registradas: [[mpPaymentId, amount], ...].
     */
    /**
     * @param  float|null  $yaReembolsadoEnMp  lo que MP ya tiene devuelto de ese pago (null = no se pudo consultar)
     */
    protected function fakeRefunds(?RefundOutcome $outcome = null, ?float $yaReembolsadoEnMp = 0.0): \ArrayObject
    {
        $calls = new \ArrayObject;
        $outcome ??= RefundOutcome::success('refund-1');

        $this->partialMock(MercadoPagoService::class, function (MockInterface $mock) use ($calls, $outcome, $yaReembolsadoEnMp) {
            $mock->shouldReceive('refund')->andReturnUsing(function (string $id, ?float $amount = null) use ($calls, $outcome) {
                $calls[] = [$id, $amount];

                return $outcome;
            });
            $mock->shouldReceive('refundedAmount')->andReturn($yaReembolsadoEnMp);
        });

        return $calls;
    }
}
