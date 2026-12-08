<?php

use App\Support\BarriosCaba;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CU006: unifica la grafía de los barrios guardados con la lista oficial
 * (antes la landing y el panel del local usaban listas distintas).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['locals', 'local_registrations'] as $table) {
            foreach (BarriosCaba::ALIASES as $viejo => $oficial) {
                DB::table($table)->where('localidad', $viejo)->update(['localidad' => $oficial]);
            }
        }
    }

    public function down(): void
    {
        // Sin vuelta atrás: los nombres oficiales siguen siendo válidos.
    }
};
