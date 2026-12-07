<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CU015 - Flujo alternativo 5B: no puede haber dos locales con el mismo CUIT o email.
 * Antes de crear los índices normaliza los CUIT existentes (solo dígitos), igual que
 * hace ahora el formulario de registro. local_registrations no lleva unique porque las
 * solicitudes rechazadas pueden repetirse (lo cubre StoreLocalRegistrationRequest).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['locals', 'local_registrations'] as $table) {
            DB::table($table)->select('id', 'cuit')->orderBy('id')->each(function ($row) use ($table) {
                $normalized = preg_replace('/[\s.\-]+/', '', (string) $row->cuit);

                if ($normalized !== $row->cuit) {
                    DB::table($table)->where('id', $row->id)->update(['cuit' => $normalized]);
                }
            });
        }

        Schema::table('locals', function (Blueprint $table) {
            $table->unique('cuit');
            $table->unique('email');
        });
    }

    public function down(): void
    {
        Schema::table('locals', function (Blueprint $table) {
            $table->dropUnique(['cuit']);
            $table->dropUnique(['email']);
        });
    }
};
