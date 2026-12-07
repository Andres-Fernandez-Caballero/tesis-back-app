<?php

namespace App\Models\Users;

use Illuminate\Database\Eloquent\Model;

/**
 * Código de recuperación de contraseña (CU004) enviado por mail a la app móvil.
 *
 * @property string $email
 * @property string $code_hash
 * @property int $attempts
 * @property \Illuminate\Support\Carbon $expires_at
 */
class PasswordResetCode extends Model
{
    protected $fillable = ['email', 'code_hash', 'attempts', 'expires_at'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
