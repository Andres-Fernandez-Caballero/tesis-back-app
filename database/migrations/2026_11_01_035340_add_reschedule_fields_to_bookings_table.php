<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->unsignedTinyInteger('reschedule_count')->default(0)->after('state');
            // Fecha/hora original de la reserva, para calcular reembolsos y el
            // límite de reprogramación aunque la reserva ya se haya reprogramado.
            $table->date('original_date')->nullable()->after('reschedule_count');
            $table->time('original_start_time')->nullable()->after('original_date');
        });

        // Backfill: en las reservas existentes, la fecha/hora actual es la original.
        DB::table('bookings')->update([
            'original_date' => DB::raw('date'),
            'original_start_time' => DB::raw('start_time'),
        ]);
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['reschedule_count', 'original_date', 'original_start_time']);
        });
    }
};
