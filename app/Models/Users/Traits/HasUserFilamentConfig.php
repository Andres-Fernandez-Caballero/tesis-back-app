<?php

namespace App\Models\Users\Traits;

use App\Enums\Role;
use Filament\Panel;

/*
    * Este trait agrupa todas las configuraciones de paneles de Filament
    * debe implenentarse en el modelo User las siguientes interfaces
        - FilamentUser
        - HasAvatar
        - HasName
    * y el trait HasUserFilamentConfig
*/

trait HasUserFilamentConfig
{
    public function canAccessPanel(Panel $panel): bool
    {
        // Fase 4 (M2): un usuario bloqueado no entra a ningún panel.
        if ($this->state instanceof \App\Models\Users\States\BannedUserState) {
            return false;
        }

        $panelId = $panel->getId();
        switch ($panelId) {
            case 'admin':
                return $this->canAccessAdminPanel();
                // Agregar más casos para otros paneles si es necesario
            case 'app':
                return $this->canAccessAppPanel();
            default:
                return false;
        }

        return $this->hasRole(Role::ADMIN);
    }

    public function canAccessAdminPanel(): bool
    {
        return $this->hasRole(Role::ADMIN);
    }

    public function canAccessAppPanel(): bool
    {
        // Los clientes usan solo la app móvil
        return $this->hasRole([Role::MASSAGE_THERAPIST, Role::SPA_OWNER]);
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return $this->user_data?->profile_picture;
    }

    public function getFilamentName(): string
    {
        return "{$this->name}";
    }
}
