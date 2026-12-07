<?php

namespace Tests\Feature;

use App\Enums\LocalRegistrationStatus;
use App\Enums\Role;
use App\Filament\Admin\Resources\LocalRegistrationResource\Pages\ListLocalRegistrations;
use App\Mail\NewLocalRegistrationAdminMail;
use App\Models\Local;
use App\Models\LocalRegistration;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * CU015 - Registrar local de masajes (formulario de la landing, POST /registrar-local).
 */
class LocalRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'nombre' => 'Ana',
            'apellido' => 'Pérez',
            'nombre_local' => 'Spa Nuevo',
            'direccion' => 'Av. Corrientes 1234',
            'cuit' => '30-71234567-8',
            'instagram' => '@spanuevo',
            'email' => 'spa-nuevo@example.com',
            'telefono' => '1122334455',
            'descripcion' => 'Un spa nuevo.',
            'localidad' => 'Palermo',
            'latitude' => -34.6,
            'longitude' => -58.4,
        ], $overrides);
    }

    private function postRegistro(array $overrides = [])
    {
        return $this->postJson('/registrar-local', $this->payload($overrides));
    }

    private function admin(string $email = 'admin@example.com'): User
    {
        $admin = User::factory()->create(['email' => $email, 'must_change_password' => false]);
        $admin->assignRole(Role::ADMIN->value);

        return $admin;
    }

    private function localExistente(array $overrides = []): Local
    {
        $owner = User::factory()->create();

        return Local::create(array_merge([
            'nombre_local' => 'Local Existente',
            'direccion' => 'Calle Falsa 123',
            'cuit' => '20304050607',
            'telefono' => '1122334455',
            'email' => 'existente@example.com',
            'status' => 'active',
            'user_id' => $owner->id,
        ], $overrides));
    }

    // CU015 - Flujo principal (pasos 1-7): se crea la solicitud pendiente con el CUIT normalizado y se notifica a los admins.
    public function test_registro_valido_crea_solicitud_pendiente_y_notifica_a_los_admins(): void
    {
        Mail::fake();
        $adminA = $this->admin('admin-a@example.com');
        $adminB = $this->admin('admin-b@example.com');
        $cliente = User::factory()->create();
        $cliente->assignRole(Role::CLIENT->value);

        $this->postRegistro(['email' => 'Spa-Nuevo@Example.com'])
            ->assertOk()
            ->assertJson(['message' => 'Registro exitoso']);

        $registration = LocalRegistration::sole();
        $this->assertSame('30712345678', $registration->cuit);
        $this->assertSame('spa-nuevo@example.com', $registration->email);
        $this->assertSame(LocalRegistrationStatus::PENDING, $registration->fresh()->status);

        // Notificación de base de datos de Filament (campanita del panel /admin)
        foreach ([$adminA, $adminB] as $admin) {
            $this->assertDatabaseHas('notifications', [
                'notifiable_type' => User::class,
                'notifiable_id' => $admin->id,
                'type' => \Filament\Notifications\DatabaseNotification::class,
            ]);
            $this->assertStringContainsString('Spa Nuevo', $admin->notifications()->first()->data['body'] ?? '');
        }
        $this->assertDatabaseMissing('notifications', ['notifiable_id' => $cliente->id]);

        // Mail a cada admin con el link a la solicitud
        Mail::assertSent(NewLocalRegistrationAdminMail::class, 2);
        Mail::assertSent(NewLocalRegistrationAdminMail::class, function (NewLocalRegistrationAdminMail $mail) use ($adminA, $registration) {
            return $mail->hasTo($adminA->email)
                && $mail->registration->is($registration)
                && str_contains($mail->render(), "/admin/local-registrations/{$registration->id}");
        });
        Mail::assertNotSent(NewLocalRegistrationAdminMail::class, fn ($mail) => $mail->hasTo($cliente->email));
    }

    // CU015 - Paso 7: si el mail al admin falla, la solicitud se registra igual.
    public function test_si_falla_el_mail_al_admin_la_solicitud_se_registra_igual(): void
    {
        $this->admin();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP caído'));
        Log::spy();

        $this->postRegistro()->assertOk();

        $this->assertDatabaseCount('local_registrations', 1);
        $this->assertDatabaseCount('notifications', 1);
        Log::shouldHaveReceived('error')->once();
    }

    // CU015 - Flujo alternativo 5B: el email ya pertenece a un local existente.
    public function test_email_de_local_existente_devuelve_error_de_validacion(): void
    {
        Mail::fake();
        $this->localExistente(['email' => 'existente@example.com']);

        $this->postRegistro(['email' => 'EXISTENTE@example.com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email' => 'Ya existe un local registrado con este email.']);

        $this->assertDatabaseCount('local_registrations', 0);
        Mail::assertNothingSent();
    }

    // CU015 - Flujo alternativo 5B: el CUIT ya pertenece a un local existente (con y sin guiones).
    public function test_cuit_de_local_existente_devuelve_error_con_y_sin_guiones(): void
    {
        $this->localExistente(['cuit' => '20304050607']);

        foreach (['20304050607', '20-30405060-7', '20 30405060 7'] as $cuit) {
            $this->postRegistro(['cuit' => $cuit])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['cuit' => 'Ya existe un local registrado con este CUIT.']);
        }

        $this->assertDatabaseCount('local_registrations', 0);
    }

    // CU015 - Flujo alternativo 5B: ya hay una solicitud pendiente con el mismo email o CUIT.
    public function test_solicitud_pendiente_con_mismo_email_o_cuit_bloquea_el_registro(): void
    {
        Mail::fake();
        $this->postRegistro()->assertOk();

        $this->postRegistro(['cuit' => '30-79999999-9'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email' => 'Ya hay una solicitud en revisión con este email.']);

        $this->postRegistro(['email' => 'otro@example.com', 'cuit' => '30712345678'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cuit' => 'Ya hay una solicitud en revisión con este CUIT.']);

        $this->assertDatabaseCount('local_registrations', 1);
    }

    // CU015 - Flujo alternativo 5B: una solicitud aprobada también bloquea (aunque no exista el local).
    public function test_solicitud_aprobada_con_mismo_cuit_bloquea_el_registro(): void
    {
        LocalRegistration::create(array_merge($this->payload(['cuit' => '30712345678']), [
            'email' => 'otro@example.com',
            'status' => LocalRegistrationStatus::APPROVED,
        ]));

        $this->postRegistro()
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cuit' => 'Ya existe un local registrado con este CUIT.']);
    }

    // CU015 - Flujo alternativo 5B: una solicitud rechazada previa no bloquea un nuevo intento.
    public function test_solicitud_rechazada_previa_no_bloquea_volver_a_registrarse(): void
    {
        Mail::fake();
        LocalRegistration::create(array_merge($this->payload(['cuit' => '30712345678']), [
            'status' => LocalRegistrationStatus::REJECTED,
        ]));

        $this->postRegistro()->assertOk();

        $this->assertSame(1, LocalRegistration::where('status', LocalRegistrationStatus::PENDING)->count());
    }

    // CU015 - Paso 5: el CUIT tiene que tener 11 dígitos.
    public function test_cuit_con_formato_invalido_devuelve_error(): void
    {
        foreach (['123', '30-7123456-78A', '307123456789'] as $cuit) {
            $this->postRegistro(['cuit' => $cuit])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['cuit' => 'El CUIT tiene que tener 11 dígitos (por ejemplo, 30-71234567-8).']);
        }
    }

    // Auditoría B6: POST /registrar-local limitado a 5 intentos por minuto.
    public function test_registro_tiene_throttle_de_cinco_por_minuto(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/registrar-local', [])->assertStatus(422);
        }

        $this->postJson('/registrar-local', [])->assertStatus(429);
    }

    // CU015 - Aprobación: si ya existe un local con el mismo CUIT, no se aprueba ni se crea nada (índice único).
    public function test_aprobar_solicitud_con_cuit_de_local_existente_no_rompe_y_queda_pendiente(): void
    {
        Mail::fake();
        Http::fake();
        $admin = $this->admin();
        $this->localExistente(['cuit' => '30712345678', 'email' => 'otro-local@example.com']);

        $registration = LocalRegistration::create(array_merge($this->payload(['cuit' => '30712345678']), [
            'status' => LocalRegistrationStatus::PENDING,
        ]));

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListLocalRegistrations::class)
            ->callTableAction('aprobar', $registration)
            ->assertNotified('No se puede aprobar: ya existe un local con el mismo CUIT o email.');

        $this->assertSame(LocalRegistrationStatus::PENDING, $registration->fresh()->status);
        $this->assertDatabaseCount('locals', 1);
        $this->assertDatabaseMissing('users', ['email' => 'spa-nuevo@example.com']);
        Mail::assertNothingSent();
    }

    // CU015 - Aprobación en lote: las solicitudes en conflicto se omiten y el resto se aprueba.
    public function test_aprobar_en_lote_omite_solicitudes_en_conflicto(): void
    {
        Mail::fake();
        Http::fake();
        $admin = $this->admin();
        $this->localExistente(['cuit' => '30712345678', 'email' => 'otro-local@example.com']);

        $conflicto = LocalRegistration::create(array_merge($this->payload(['cuit' => '30712345678']), [
            'status' => LocalRegistrationStatus::PENDING,
        ]));
        $ok = LocalRegistration::create(array_merge($this->payload([
            'cuit' => '30799999999',
            'email' => 'libre@example.com',
        ]), ['status' => LocalRegistrationStatus::PENDING]));

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListLocalRegistrations::class)
            ->callTableBulkAction('aprobar_lote', [$conflicto, $ok]);

        $this->assertSame(LocalRegistrationStatus::PENDING, $conflicto->fresh()->status);
        $this->assertSame(LocalRegistrationStatus::APPROVED, $ok->fresh()->status);
        $this->assertDatabaseCount('locals', 2);
    }
}
