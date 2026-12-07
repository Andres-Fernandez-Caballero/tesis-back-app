<?php

use App\Console\Commands\CancelUnpaidBookings;
use App\Console\Commands\ExpireStaleBookings;
use App\Console\Commands\MarkUnratedBookings;
use App\Console\Commands\ResetMonthlySubscriptions;
use App\Repositories\UserRepository;
use App\Services\UserManagementService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

// CU021: expira turnos pending/confirmed cuya fecha ya pasó — cada día a las 00:00 (hora argentina)
Schedule::command(ExpireStaleBookings::class)
    ->dailyAt('00:00')
    ->timezone('America/Argentina/Buenos_Aires')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/expire-bookings.log'));

// CU010: marca "no calificado" los turnos finalizados sin reseña con más de 48 hs
// y manda el recordatorio de las 24 hs — corre cada hora
Schedule::command(MarkUnratedBookings::class)
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/mark-unrated-bookings.log'));

// Cancela reservas en pending_payment sin pagar en 8 minutos — corre cada 2 minutos
Schedule::command(CancelUnpaidBookings::class)
    ->everyTwoMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/cancel-unpaid-bookings.log'));

// Reinicia a pago pendiente las suscripciones activas del período vencido — corre el 1 de cada mes
Schedule::command(ResetMonthlySubscriptions::class)
    ->monthlyOn(1, '00:10')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/reset-subscriptions.log'));

// Borra los tokens Sanctum vencidos (expiración de 30 días, auditoría B5) — corre a diario
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Desbaneos de usuarios
Schedule::call(function () {
    $userManagementService = new UserManagementService(new UserRepository());
    $userManagementService->unBanUsers();
})->daily();

// Heartbeat: confirma en Slack que el scheduler sigue corriendo — cada 30 minutos
Schedule::call(function () {
    Log::channel('slack')->info('cron funcionando');
})->everyThirtyMinutes();