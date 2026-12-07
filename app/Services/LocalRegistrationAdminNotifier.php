<?php

namespace App\Services;

use App\Enums\Role;
use App\Filament\Admin\Resources\LocalRegistrationResource;
use App\Mail\NewLocalRegistrationAdminMail;
use App\Models\LocalRegistration;
use App\Models\User;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * CU015 - Paso 7: avisa a los administradores que llegó una nueva solicitud de alta de local.
 * Nunca debe romper el registro: cualquier fallo se loguea y se sigue.
 */
class LocalRegistrationAdminNotifier
{
    public function notify(LocalRegistration $registration): void
    {
        $admins = User::role(Role::ADMIN->value)->get();

        if ($admins->isEmpty()) {
            return;
        }

        $url = self::registrationUrl($registration);

        try {
            Notification::make()
                ->title('Nueva solicitud de alta de local')
                ->body("{$registration->nombre_local} ({$registration->localidad}) pidió sumarse a BodyFix.")
                ->icon('heroicon-o-clipboard-document-list')
                ->info()
                ->actions([
                    Action::make('ver')
                        ->label('Ver solicitud')
                        ->url($url)
                        ->markAsRead(),
                ])
                ->sendToDatabase($admins);
        } catch (\Throwable $e) {
            Log::error('No se pudo crear la notificación de Filament para la nueva solicitud de local', [
                'local_registration_id' => $registration->id,
                'error' => $e->getMessage(),
            ]);
        }

        foreach ($admins as $admin) {
            try {
                Mail::to($admin->email)->send(new NewLocalRegistrationAdminMail($registration, $url));
            } catch (\Throwable $e) {
                Log::error('No se pudo enviar el mail al admin por la nueva solicitud de local', [
                    'local_registration_id' => $registration->id,
                    'admin_id' => $admin->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    public static function registrationUrl(LocalRegistration $registration): string
    {
        return LocalRegistrationResource::getUrl('view', ['record' => $registration], panel: 'admin');
    }
}
