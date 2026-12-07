<?php

namespace Database\Seeders;

use App\Enums\LocalStatus;
use App\Enums\Role;
use App\Enums\SubscriptionStatus;
use App\Models\Especialidad;
use App\Models\Local;
use App\Models\Subscriptions\Plan;
use App\Models\Subscriptions\Subscription;
use App\Models\Therapists\Availability;
use App\Models\Therapists\Therapist;
use App\Models\User;
use App\Models\Users\UserData;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Datos de demo para probar los casos de uso de punta a punta en local.
 * Uso: php artisan db:seed --class=DemoSeeder
 * Todas las cuentas usan la contraseña "password" y no requieren cambiarla.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $locales = [
            [
                'nombre_local' => 'Relax Palermo',
                'direccion'    => 'Av. Santa Fe 3200',
                'localidad'    => 'Palermo',
                'cuit'         => '30-71111111-1',
                'email'        => 'local@gmail.com',
                'latitude'     => -34.5880,
                'longitude'    => -58.4100,
                'masajistas'   => [['Lucía', 'Gómez', 'masajista@gmail.com'], ['Martín', 'Pérez', 'masajista2@gmail.com']],
            ],
            [
                'nombre_local' => 'Spa Belgrano',
                'direccion'    => 'Av. Cabildo 1800',
                'localidad'    => 'Belgrano',
                'cuit'         => '30-72222222-2',
                'email'        => 'local2@gmail.com',
                'latitude'     => -34.5600,
                'longitude'    => -58.4560,
                'masajistas'   => [['Sofía', 'López', 'masajista3@gmail.com']],
            ],
        ];

        $especialidades = [
            'Masaje descontracturante' => 25000,
            'Masaje relajante'         => 22000,
            'Piedras calientes'        => 30000,
        ];

        $plan = Plan::first();

        foreach ($locales as $data) {
            $owner = $this->user($data['email'], 'Dueño', $data['nombre_local'], Role::SPA_OWNER);

            $local = Local::updateOrCreate(['email' => $data['email']], [
                'nombre_local'          => $data['nombre_local'],
                'direccion'             => $data['direccion'],
                'localidad'             => $data['localidad'],
                'cuit'                  => $data['cuit'],
                'telefono'              => '1144445555',
                'descripcion'           => 'Local de demo para pruebas locales.',
                'latitude'              => $data['latitude'],
                'longitude'             => $data['longitude'],
                'status'                => LocalStatus::ACTIVE,
                'slot_duration_minutes' => 60,
                'user_id'               => $owner->id,
            ]);

            $esp = collect($especialidades)->map(fn ($price, $nombre) => Especialidad::updateOrCreate(
                ['local_id' => $local->id, 'nombre' => $nombre],
                ['price' => $price],
            ));

            if ($plan) {
                Subscription::updateOrCreate(['local_id' => $local->id], [
                    'plan_id'              => $plan->id,
                    'status'               => SubscriptionStatus::ACTIVE,
                    'current_period_start' => now()->startOfMonth(),
                    'current_period_end'   => now()->endOfMonth(),
                ]);
            }

            foreach ($data['masajistas'] as [$nombre, $apellido, $email]) {
                $user = $this->user($email, $nombre, $apellido, Role::MASSAGE_THERAPIST);

                $therapist = Therapist::updateOrCreate(['user_id' => $user->id], [
                    'type'     => 'MassageTherapist',
                    'local_id' => $local->id,
                    'nombre'   => $nombre,
                    'apellido' => $apellido,
                    'email'    => $email,
                    'activo'   => true,
                ]);

                $therapist->especialidades()->sync($esp->pluck('id'));

                Availability::updateOrCreate(['therapist_id' => $therapist->id], [
                    'day_of_week' => [1, 2, 3, 4, 5, 6],
                    'start_time'  => '09:00',
                    'end_time'    => '19:00',
                ]);
            }
        }
    }

    private function user(string $email, string $name, string $lastName, Role $role): User
    {
        $user = User::updateOrCreate(['email' => $email], [
            'name'                 => $name,
            'last_name'            => $lastName,
            'password'             => Hash::make('password'),
            'must_change_password' => false,
        ]);
        UserData::firstOrCreate(['user_id' => $user->id]);
        $user->syncRoles([$role->value]);

        return $user;
    }
}
