<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * R4: el cliente puede reagendar una sola vez. El default anterior era 2; solo
 * se pisa si sigue en ese valor (o no existe), para no tocar un valor que el
 * admin haya elegido a propósito desde Configuración de turnos.
 */
return new class extends Migration
{
    public function up(): void
    {
        $current = DB::table('settings')->where('key', 'booking_max_reschedules')->value('value');

        if ($current === null) {
            DB::table('settings')->insert([
                'key' => 'booking_max_reschedules',
                'value' => '1',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        if ($current === '2') {
            DB::table('settings')
                ->where('key', 'booking_max_reschedules')
                ->update(['value' => '1', 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('settings')
            ->where('key', 'booking_max_reschedules')
            ->where('value', '1')
            ->update(['value' => '2', 'updated_at' => now()]);
    }
};
