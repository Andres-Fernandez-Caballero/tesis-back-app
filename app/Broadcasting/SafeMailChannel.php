<?php

namespace App\Broadcasting;

use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * Canal de mail que no corta el aviso si el correo falla (p. ej. el servidor de
 * mail sin cupo): registra el error y sigue. En el hosting los avisos se mandan en
 * el momento, así que un mail caído no puede romper un pago, una cancelación ni la
 * acción del panel que manda el aviso. El aviso igual queda en la app y en el push.
 */
class SafeMailChannel extends MailChannel
{
    public function send($notifiable, Notification $notification)
    {
        try {
            return parent::send($notifiable, $notification);
        } catch (\Throwable $e) {
            Log::warning('No se pudo enviar el mail de un aviso', [
                'notifiable_id' => $notifiable->id ?? null,
                'notification' => $notification::class,
                'title' => $notification->title ?? null,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
