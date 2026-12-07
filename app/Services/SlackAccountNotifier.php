<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SlackAccountNotifier
{
    /**
     * Avisa al canal de Slack que se creó una cuenta. NUNCA incluye la
     * contraseña: las credenciales le llegan al usuario por mail.
     */
    public function notifyNewAccount(string $type, string $email): void
    {
        $webhookUrl = config('services.slack.accounts_webhook_url');

        if (! $webhookUrl) {
            return;
        }

        try {
            Http::post($webhookUrl, [
                'text' => "🆕 *Nueva cuenta creada — {$type}*\n*Email:* {$email}",
            ]);
        } catch (\Throwable $e) {
            // Nunca debe romper el flujo de creación de la cuenta por un fallo al notificar a Slack.
            Log::warning('No se pudo notificar la nueva cuenta a Slack', [
                'error' => $e->getMessage(),
                'type' => $type,
                'email' => $email,
            ]);
        }
    }
}
