<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** CU009: el admin puede registrar que devolvió un reembolso por fuera de Mercado Pago. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->timestamp('resolved_manually_at')->nullable()->after('error');
            $table->foreignId('resolved_by')->nullable()->after('resolved_manually_at')->constrained('users')->nullOnDelete();
            $table->string('manual_note', 500)->nullable()->after('resolved_by');
        });
    }

    public function down(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('resolved_by');
            $table->dropColumn(['resolved_manually_at', 'manual_note']);
        });
    }
};
