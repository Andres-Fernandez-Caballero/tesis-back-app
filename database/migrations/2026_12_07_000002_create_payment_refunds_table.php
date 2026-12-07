<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de cada intento de reembolso de un pago de reserva (R1–R3, CU009):
 * quién canceló, porcentaje, monto y si Mercado Pago lo aceptó o falló (en ese
 * caso queda el error y el admin recibe el aviso para hacerlo a mano).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('percentage');
            $table->decimal('amount', 10, 2);
            $table->string('status');          // succeeded | failed
            $table->string('cancelled_by');    // client | local | therapist | system
            $table->string('mp_refund_id')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');
    }
};
