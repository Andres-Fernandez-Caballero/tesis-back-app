<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CU015/CU013: piso o departamento del local (opcional), por ejemplo "3° B".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('local_registrations', function (Blueprint $table) {
            $table->string('piso', 30)->nullable()->after('direccion');
        });

        Schema::table('locals', function (Blueprint $table) {
            $table->string('piso', 30)->nullable()->after('direccion');
        });
    }

    public function down(): void
    {
        Schema::table('local_registrations', function (Blueprint $table) {
            $table->dropColumn('piso');
        });

        Schema::table('locals', function (Blueprint $table) {
            $table->dropColumn('piso');
        });
    }
};
