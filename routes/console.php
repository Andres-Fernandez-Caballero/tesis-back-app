<?php

use App\Repositories\UserRepository;
use App\Services\UserManagementService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

/*
 * Las tareas corren DENTRO del proceso de schedule:run (Artisan::call), no como procesos
 * aparte: en el hosting compartido de Hostinger PHP no tiene proc_open, y con
 * Schedule::command() el scheduler decía "DONE" pero el comando nunca se ejecutaba.
 * La salida de cada tarea se agrega a su archivo en storage/logs.
 */
$enElMismoProceso = function (string $comando, string $archivoDeLog) {
    return Schedule::call(function () use ($comando, $archivoDeLog) {
        Artisan::call($comando);
        File::append(storage_path("logs/{$archivoDeLog}"), '['.now()->toDateTimeString().'] '.Artisan::output());
    })->name($comando);
};

// CU021: expira turnos pending/confirmed cuya fecha ya pasó — cada día a las 00:00 (hora argentina)
$enElMismoProceso('bookings:expire', 'expire-bookings.log')
    ->dailyAt('00:00')
    ->timezone('America/Argentina/Buenos_Aires')
    ->withoutOverlapping();

// CU010: marca "no calificado" los turnos finalizados sin reseña con más de 48 hs
// y manda el recordatorio de las 24 hs — corre cada hora
$enElMismoProceso('bookings:mark-not-rated', 'mark-unrated-bookings.log')
    ->hourly()
    ->withoutOverlapping();

// Cancela reservas en pending_payment sin pagar en 8 minutos — corre cada 2 minutos
$enElMismoProceso('bookings:cancel-unpaid', 'cancel-unpaid-bookings.log')
    ->everyTwoMinutes()
    ->withoutOverlapping();

// Reinicia a pago pendiente las suscripciones activas del período vencido — corre el 1 de cada mes
$enElMismoProceso('subscriptions:reset-monthly', 'reset-subscriptions.log')
    ->monthlyOn(1, '00:10')
    ->withoutOverlapping();

// Borra los tokens Sanctum vencidos (expiración de 30 días, auditoría B5) — corre a diario
$enElMismoProceso('sanctum:prune-expired --hours=24', 'sanctum-prune.log')->daily();

// Desbaneos de usuarios
Schedule::call(function () {
    $userManagementService = new UserManagementService(new UserRepository);
    $userManagementService->unBanUsers();
})->name('usuarios:desbanear')->daily();

// Heartbeat: confirma en Slack que el scheduler sigue corriendo — cada 30 minutos
Schedule::call(function () {
    Log::channel('slack')->info('cron funcionando');
})->name('heartbeat-slack')->everyThirtyMinutes();
