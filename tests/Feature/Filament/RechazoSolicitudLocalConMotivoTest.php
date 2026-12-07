<?php

namespace Tests\Feature\Filament;

use App\Enums\LocalRegistrationStatus;
use App\Enums\Role;
use App\Filament\Admin\Resources\LocalRegistrationResource\Pages\ListLocalRegistrations;
use App\Filament\Admin\Resources\LocalRegistrationResource\Pages\ViewLocalRegistration;
use App\Mail\LocalRegistrationRejected;
use App\Models\LocalRegistration;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * CU016 flujos 5A y 7A: al rechazar una solicitud de alta de local el admin
 * tiene que indicar el motivo; se guarda en la solicitud, va en el mail al
 * responsable y se ve en el panel.
 */
class RechazoSolicitudLocalConMotivoTest extends TestCase
{
    use RefreshDatabase;

    private const MOTIVO = 'El CUIT informado no corresponde a la razón social del local.';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->admin = User::factory()->create(['must_change_password' => false]);
        $this->admin->assignRole(Role::ADMIN);

        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Mail::fake();
    }

    private function solicitud(array $overrides = []): LocalRegistration
    {
        static $n = 0;
        $n++;

        return LocalRegistration::create(array_merge([
            'nombre' => 'Ana',
            'apellido' => 'Pérez',
            'nombre_local' => "Spa Nuevo {$n}",
            'direccion' => 'Calle Falsa 123',
            'cuit' => '3071234567'.$n,
            'email' => "spa{$n}@example.com",
            'telefono' => '1122334455',
            'localidad' => 'Palermo',
            'status' => LocalRegistrationStatus::PENDING,
        ], $overrides));
    }

    // CU016 5A: rechazar con motivo → queda rechazada, con el motivo guardado y en el mail.
    public function test_admin_rechaza_solicitud_con_motivo_y_se_envia_en_el_mail()
    {
        $registration = $this->solicitud();

        Livewire::test(ListLocalRegistrations::class)
            ->callTableAction('rechazar', $registration, data: ['rejection_reason' => self::MOTIVO])
            ->assertHasNoTableActionErrors();

        $registration->refresh();
        $this->assertSame(LocalRegistrationStatus::REJECTED, $registration->status);
        $this->assertSame(self::MOTIVO, $registration->rejection_reason);

        Mail::assertSent(LocalRegistrationRejected::class, function (LocalRegistrationRejected $mail) use ($registration) {
            return $mail->hasTo($registration->email)
                && str_contains($mail->render(), self::MOTIVO);
        });
    }

    // CU016 5A: el motivo es obligatorio (y entre 10 y 500 caracteres).
    public function test_admin_no_puede_rechazar_sin_motivo()
    {
        $registration = $this->solicitud();

        Livewire::test(ListLocalRegistrations::class)
            ->callTableAction('rechazar', $registration, data: ['rejection_reason' => ''])
            ->assertHasTableActionErrors(['rejection_reason' => 'required']);

        Livewire::test(ListLocalRegistrations::class)
            ->callTableAction('rechazar', $registration, data: ['rejection_reason' => 'Corto'])
            ->assertHasTableActionErrors(['rejection_reason' => 'min']);

        Livewire::test(ListLocalRegistrations::class)
            ->callTableAction('rechazar', $registration, data: ['rejection_reason' => str_repeat('a', 501)])
            ->assertHasTableActionErrors(['rejection_reason' => 'max']);

        $this->assertSame(LocalRegistrationStatus::PENDING, $registration->fresh()->status);
        $this->assertNull($registration->fresh()->rejection_reason);
        Mail::assertNothingSent();
    }

    // CU016 7A: rechazo en lote con un motivo común para todas las pendientes.
    public function test_admin_rechaza_en_lote_con_motivo_y_se_guarda_en_cada_solicitud()
    {
        $a = $this->solicitud();
        $b = $this->solicitud();
        $aprobada = $this->solicitud(['status' => LocalRegistrationStatus::APPROVED]);

        Livewire::test(ListLocalRegistrations::class)
            ->callTableBulkAction('rechazar_lote', [$a, $b, $aprobada], data: ['rejection_reason' => self::MOTIVO])
            ->assertHasNoTableBulkActionErrors();

        foreach ([$a, $b] as $registration) {
            $this->assertSame(LocalRegistrationStatus::REJECTED, $registration->fresh()->status);
            $this->assertSame(self::MOTIVO, $registration->fresh()->rejection_reason);
        }

        // Las que no estaban pendientes se ignoran.
        $this->assertSame(LocalRegistrationStatus::APPROVED, $aprobada->fresh()->status);
        $this->assertNull($aprobada->fresh()->rejection_reason);

        Mail::assertSent(LocalRegistrationRejected::class, 2);
        Mail::assertSent(LocalRegistrationRejected::class, fn ($mail) => $mail->hasTo($a->email) && str_contains($mail->render(), self::MOTIVO));
    }

    public function test_rechazo_en_lote_sin_motivo_no_rechaza_nada()
    {
        $a = $this->solicitud();

        Livewire::test(ListLocalRegistrations::class)
            ->callTableBulkAction('rechazar_lote', [$a], data: ['rejection_reason' => ''])
            ->assertHasTableBulkActionErrors(['rejection_reason' => 'required']);

        $this->assertSame(LocalRegistrationStatus::PENDING, $a->fresh()->status);
        Mail::assertNothingSent();
    }

    // El motivo se ve en la tabla y en la vista de la solicitud.
    public function test_el_motivo_de_rechazo_se_muestra_en_la_tabla_y_en_la_vista()
    {
        $registration = $this->solicitud([
            'status' => LocalRegistrationStatus::REJECTED,
            'rejection_reason' => self::MOTIVO,
        ]);

        Livewire::test(ListLocalRegistrations::class)
            ->filterTable('status', LocalRegistrationStatus::REJECTED->value)
            ->assertCanSeeTableRecords([$registration])
            ->assertTableColumnExists('rejection_reason')
            ->assertSee(self::MOTIVO);

        Livewire::test(ViewLocalRegistration::class, ['record' => $registration->getRouteKey()])
            ->assertSee('Motivo del rechazo')
            ->assertSee(self::MOTIVO);
    }
}
