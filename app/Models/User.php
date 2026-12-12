<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;

use App\Enums\Role;
use App\Models\Users\States\AbstractUserState;
use App\Models\Users\Traits\HasNotifications;
use App\Models\Users\Traits\HasScore;
use App\Models\Users\Traits\HasTherapist;
use App\Models\Users\Traits\HasUserData;
use App\Models\Users\Traits\HasUserFilamentConfig;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Spatie\ModelStates\HasStates;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser, HasName
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    use HasNotifications;
    use HasRoles;
    use HasScore;
    use HasStates;
    use HasTherapist;
    use HasUserData;
    use HasUserFilamentConfig;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'last_name',
        'email',
        'password',
        'must_change_password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    /**
     * Si cambia la contraseña (desde el portal, la app, el reset del local o "olvidé mi contraseña"),
     * se cierran las sesiones de la app con la contraseña vieja. Si el cambio lo hizo la propia app,
     * esa sesión sigue abierta.
     */
    protected static function booted(): void
    {
        static::updated(function (User $user): void {
            if (! $user->wasChanged('password')) {
                return;
            }

            $current = auth()->user()?->is($user) ? auth()->user()->currentAccessToken() : null;

            $user->tokens()
                ->when($current instanceof \Laravel\Sanctum\PersonalAccessToken, fn ($q) => $q->whereKeyNot($current->getKey()))
                ->delete();
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'state' => AbstractUserState::class,
            'banned_to' => 'datetime',
            'must_change_password' => 'boolean',
        ];
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->map(fn (string $name) => Str::of($name)->substr(0, 1))
            ->implode('');
    }

    public function getIsAdminAttribute(): bool
    {
        return $this->hasRole([Role::ADMIN]);
    }

    public function local(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Local::class);
    }

    /**
     * El local del que depende este usuario: el propio (dueño) o el de su
     * masajista (colaborador). Null si no está asociado a ningún local.
     */
    public function associatedLocal(): ?Local
    {
        return $this->local ?? $this->therapist?->local;
    }
}
