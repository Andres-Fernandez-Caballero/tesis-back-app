<?php

namespace App\Filament\App\Pages;

use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Models\Subscriptions\Plan;
use App\Models\Subscriptions\Subscription;
use App\Services\Payments\MercadoPagoWebhookHandler;
use App\Services\SubscriptionService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Log;

class Suscripcion extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-credit-card';

    protected static ?string $navigationLabel = 'Suscripción';

    protected static ?string $title = 'Suscripción';

    protected static ?int $navigationSort = 0;

    protected static string $view = 'filament.app.pages.suscripcion';

    // Siempre visible para el dueño de local: es la única opción accesible
    // cuando el local no tiene una suscripción activa.
    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole(Role::SPA_OWNER) ?? false;
    }

    public function mount(): void
    {
        $status = request()->query('status');

        // Plan B del webhook: si hay un pago pendiente, se le pregunta a MP.
        if ($this->sincronizarConMercadoPago()) {
            Notification::make()->success()->title('¡Pago aprobado! Tu suscripción ya está activa.')->send();

            return;
        }

        match ($status) {
            'success' => Notification::make()->warning()->title('Pago recibido: Mercado Pago todavía lo está confirmando. Tocá "Ya pagué, verificar" en unos segundos.')->send(),
            'failure' => Notification::make()->danger()->title('El pago no se pudo completar')->send(),
            'pending' => Notification::make()->warning()->title('Tu pago está pendiente de confirmación. Si ya pagaste, tocá "Ya pagué, verificar".')->send(),
            default => null,
        };
    }

    public function verificarPago(): void
    {
        if ($this->sincronizarConMercadoPago()) {
            Notification::make()->success()->title('¡Pago aprobado! Tu suscripción ya está activa.')->send();
            $this->redirect(static::getUrl());

            return;
        }

        Notification::make()->warning()->title('Todavía no vemos un pago aprobado en Mercado Pago. Probá de nuevo en unos segundos.')->send();
    }

    /**
     * Busca en MP pagos aprobados de la suscripción y los aplica con el mismo
     * handler (validado e idempotente) que el webhook. Devuelve true si la
     * suscripción quedó activa por esta consulta.
     */
    private function sincronizarConMercadoPago(): bool
    {
        $subscription = $this->getSubscription();

        if (! $subscription || $subscription->isActive()) {
            return false;
        }

        $tienePagoPendiente = $subscription->payments()
            ->where('status', PaymentStatus::PENDING)
            ->whereNotNull('preference_id')
            ->exists();

        if (! $tienePagoPendiente) {
            return false;
        }

        try {
            app(MercadoPagoWebhookHandler::class)->syncSubscriptionPayments($subscription);
        } catch (\Throwable $e) {
            Log::warning('Suscripción: no se pudo consultar el pago en Mercado Pago', [
                'subscription_id' => $subscription->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return $subscription->fresh()->isActive();
    }

    public function getSubscription(): ?Subscription
    {
        return auth()->user()?->local?->subscription;
    }

    public function getPlan(): ?Plan
    {
        return Plan::active()->first();
    }

    public function pay(SubscriptionService $subscriptionService): void
    {
        $local = auth()->user()?->local;
        $plan = $this->getPlan();

        if (! $local || ! $plan) {
            Notification::make()->danger()->title('No se encontró el local o el plan de suscripción')->send();

            return;
        }

        $subscription = $subscriptionService->subscribe($local, $plan);
        $result = $subscriptionService->createPaymentIntent($subscription);

        $this->redirect($result['init_point']);
    }
}
