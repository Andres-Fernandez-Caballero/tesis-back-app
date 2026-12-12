<?php

namespace App\Listeners;

use App\Events\RegisterClientProcessed;
use App\Mail\WelcomeClientMail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendEmailNotificationCreateClient
{
    /**
     * Create the event listener.
     */
    public function __construct()
    {
        //
    }

    /**
     * Handle the event.
     */
    public function handle(RegisterClientProcessed $event): void
    {
        // CU001: si el mail falla (p. ej. sin cupo) la cuenta igual queda creada y el registro responde bien.
        try {
            Mail::to($event->user->email)->send(new WelcomeClientMail($event->user));
        } catch (\Throwable $e) {
            Log::warning('No se pudo enviar el mail de bienvenida', ['user_id' => $event->user->id, 'error' => $e->getMessage()]);
        }
    }
}
