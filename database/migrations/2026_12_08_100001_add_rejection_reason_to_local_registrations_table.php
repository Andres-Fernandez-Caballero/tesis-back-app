<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CU016 flujos 5A y 7A: motivo por el que el admin rechazó la solicitud de alta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('local_registrations', function (Blueprint $table) {
            $table->text('rejection_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('local_registrations', function (Blueprint $table) {
            $table->dropColumn('rejection_reason');
        });
    }
};
