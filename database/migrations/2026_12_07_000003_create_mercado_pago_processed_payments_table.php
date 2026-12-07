<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotencia de los webhooks de Mercado Pago (auditoría M1): cada pago de MP
 * se procesa una sola vez, sea de una reserva o de una suscripción. El índice
 * único también impide usar el mismo pago para dos cosas distintas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mercado_pago_processed_payments', function (Blueprint $table) {
            $table->id();
            $table->string('mp_payment_id')->unique();
            $table->string('context');                 // booking | subscription
            $table->unsignedBigInteger('reference_id'); // booking_id o subscription_id
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mercado_pago_processed_payments');
    }
};
