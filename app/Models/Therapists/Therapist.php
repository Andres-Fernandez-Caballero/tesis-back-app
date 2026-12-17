<?php

namespace App\Models\Therapists;

use App\Models\Especialidad;
use App\Models\Local;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;

class Therapist extends Model
{
    use HasFactory;
    use Notifiable;

    protected $guarded = [];

    // Datos personales fuera de las respuestas JSON públicas (/api/v1/therapists)
    protected $hidden = [
        'field_m', 'field_o', 'email', 'dni', 'telefono_propio', 'user_id',
        'certificate_file', 'certificate_file_name',
        'certificate_file_create_date', 'certificate_file_expiration_date',
    ];

    protected static function booted(): void
    {
        // Un masajista con cuenta de usuario propia (login al portal) no debe
        // dejar un usuario huérfano al eliminarse.
        static::deleted(function (Therapist $therapist) {
            $therapist->user?->delete();
        });
    }

    public function newFromBuilder($attributes = [], $connection = null)
    {
        $attributes = (array) $attributes;

        if (isset($attributes['type'])) {
            $class = '\\App\\Models\\'.$attributes['type'];

            if (class_exists($class)) {
                $instance = (new $class)->newInstance([], true);
                $instance->setRawAttributes($attributes, true);
                $instance->setConnection($connection ?: $this->getConnectionName());

                return $instance;
            }
        }

        return parent::newFromBuilder($attributes, $connection);
    }

    public function announcements(): HasMany
    {
        return $this->hasMany(Announcement::class);
    }

    /** CU010: reseñas de los turnos que atendió (therapist_score es opcional). */
    public function reviews(): HasMany
    {
        return $this->hasMany(\App\Models\Review::class, 'therapist_id');
    }

    public function availabilities(): HasMany
    {
        return $this->hasMany(Availability::class, 'therapist_id');
    }

    public function availabilyExceptions(): HasMany
    {
        return $this->hasMany(AvailabilityException::class, 'therapist_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function local(): BelongsTo
    {
        return $this->belongsTo(Local::class);
    }

    public function especialidades(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(
            Especialidad::class,
            'especialidad_therapist',
            'therapist_id',     // FK de este modelo en la pivot
            'especialidad_id'   // FK del otro modelo en la pivot
        );
    }
}
