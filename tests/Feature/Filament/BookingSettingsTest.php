<?php

namespace Tests\Feature\Filament;

use App\Enums\Role;
use App\Filament\Admin\Pages\BookingSettings;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BookingSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_admin_puede_cambiar_el_maximo_de_reprogramaciones()
    {
        $this->seed(RoleSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole(Role::ADMIN);

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(BookingSettings::class)
            ->assertFormSet(['booking_max_reschedules' => 1])
            ->fillForm(['booking_max_reschedules' => 4])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEquals('4', Setting::get('booking_max_reschedules'));
    }

    public function test_un_usuario_no_admin_no_puede_entrar_a_la_pagina_de_configuracion()
    {
        $this->seed(RoleSeeder::class);

        $client = User::factory()->create();
        $client->assignRole(Role::CLIENT);

        $response = $this->actingAs($client)->get('/admin/booking-settings');

        $response->assertForbidden();
    }

    public function test_no_se_puede_guardar_un_maximo_negativo()
    {
        $this->seed(RoleSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole(Role::ADMIN);

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(BookingSettings::class)
            ->fillForm(['booking_max_reschedules' => -1])
            ->call('save')
            ->assertHasFormErrors(['booking_max_reschedules']);

        // No se tocó el valor original.
        $this->assertEquals('1', Setting::get('booking_max_reschedules'));
    }
}
