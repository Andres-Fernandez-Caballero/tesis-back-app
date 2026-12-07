<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CU010 (Calificación): ventana de 48 hs para calificar un turno finalizado.
 *
 * - completed_at: momento en que el turno pasó a "completed".
 * - review_status: pending | rated | not_rated (App\Enums\BookingReviewStatus).
 * - review_reminder_sent_at: cuándo se avisó "te quedan 24 hs para calificar".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('completed_at')->nullable()->after('state');
            $table->string('review_status', 20)->nullable()->after('completed_at')->index();
            $table->timestamp('review_reminder_sent_at')->nullable()->after('review_status');
        });

        // Backfill: los turnos ya finalizados no tienen completed_at registrado
        // (para ellos el plazo se calcula desde fecha + hora de fin del turno).
        // Los que ya tienen reseña quedan "rated"; el resto "pending" y el
        // comando bookings:mark-not-rated los pasa a "not_rated" si venció el plazo.
        $reviewedIds = DB::table('reviews')->pluck('booking_id');

        DB::table('bookings')
            ->where('state', 'completed')
            ->whereIn('id', $reviewedIds)
            ->update(['review_status' => 'rated']);

        DB::table('bookings')
            ->where('state', 'completed')
            ->whereNotIn('id', $reviewedIds)
            ->update(['review_status' => 'pending']);
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropIndex(['review_status']);
            $table->dropColumn(['completed_at', 'review_status', 'review_reminder_sent_at']);
        });
    }
};
