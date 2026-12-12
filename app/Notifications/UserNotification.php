<?php

namespace App\Notifications;

use App\Broadcasting\PushChannel;
use App\Broadcasting\SafeMailChannel;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class UserNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $title,
        public string $body,
        public ?string $url = null,
        public ?string $view = null,
        public array $viewData = [],
        public array $data = [],
    ) {}

    /**
     * El mail va último: los avisos se mandan en el momento (sin cola en el hosting),
     * y si el correo falla (p. ej. sin cupo) igual tienen que quedar en la app y en el push.
     */
    public function via(object $notifiable): array
    {
        return ['database', PushChannel::class, SafeMailChannel::class];
    }

    public function toMail(object $notifiable): MailMessage
    {
        if ($this->view) {
            return (new MailMessage)
                ->subject($this->title)
                ->view($this->view, $this->viewData);
        }

        return (new MailMessage)
            ->subject($this->title)
            ->line($this->body)
            ->action('Ver detalles', $this->url ?? url('/'));
    }

    public function toPush(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'url' => $this->url,
            'data' => $this->data,
        ];
    }

    /**
     * Se guarda en el formato de Filament (format = filament) para que se vea en la
     * campanita de los paneles, y con title/body/url/data para la app (API /notifications).
     */
    public function toArray(object $notifiable): array
    {
        $filament = FilamentNotification::make()
            ->title($this->title)
            ->body($this->body)
            ->icon('heroicon-o-bell')
            ->getDatabaseMessage();

        return array_merge($filament, [
            'title' => $this->title,
            'body' => $this->body,
            'url' => $this->url,
            'data' => $this->data,
        ]);
    }
}
