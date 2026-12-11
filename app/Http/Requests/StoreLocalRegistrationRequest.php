<?php

namespace App\Http\Requests;

use App\Enums\LocalRegistrationStatus;
use App\Models\Local;
use App\Models\LocalRegistration;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * CU015 - Registrar local de masajes (formulario de la landing).
 *
 * Flujo alternativo 5B: el email y el CUIT no pueden pertenecer a un local
 * existente ni a una solicitud pendiente o aprobada. Las rechazadas no bloquean.
 */
class StoreLocalRegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Quita guiones, espacios y puntos del CUIT ("30-71234567-8" -> "30712345678").
     */
    public static function normalizeCuit(?string $cuit): ?string
    {
        return $cuit === null ? null : preg_replace('/[\s.\-]+/', '', $cuit);
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        if (is_string($this->input('cuit'))) {
            $normalized['cuit'] = self::normalizeCuit(trim($this->input('cuit')));
        }

        if (is_string($this->input('email'))) {
            $normalized['email'] = mb_strtolower(trim($this->input('email')));
        }

        $this->merge($normalized);
    }

    public function rules(): array
    {
        return [
            'nombre' => 'required|string|max:100',
            'apellido' => 'required|string|max:100',
            'nombre_local' => 'required|string|max:200',
            'direccion' => 'required|string|max:300',
            'piso' => 'nullable|string|max:30',
            'cuit' => ['required', 'string', 'regex:/^\d{11}$/', $this->notTaken('cuit', 'CUIT')],
            'instagram' => 'nullable|string|max:100',
            'email' => ['required', 'email', 'max:200', $this->notTaken('email', 'email')],
            'telefono' => 'required|string|max:20',
            'descripcion' => 'nullable|string|max:1000',
            'localidad' => ['required', 'string', \Illuminate\Validation\Rule::in(\App\Support\BarriosCaba::all())],
            'latitude' => 'nullable|numeric|between:-90,90|required_with:longitude',
            'longitude' => 'nullable|numeric|between:-180,180|required_with:latitude',
        ];
    }

    /** CU015: la ubicación elegida en el buscador tiene que estar en CABA. */
    public function after(): array
    {
        return [
            function (\Illuminate\Validation\Validator $validator) {
                $lat = $this->input('latitude');
                $lng = $this->input('longitude');

                if (is_numeric($lat) && is_numeric($lng) && $validator->errors()->isEmpty()
                    && ! \App\Services\Geo\CabaBounds::contains((float) $lat, (float) $lng)) {
                    $validator->errors()->add('direccion', 'La dirección tiene que estar en CABA.');
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'cuit.required' => 'El CUIT es requerido.',
            'latitude.required_with' => 'Falta la latitud de la ubicación.',
            'longitude.required_with' => 'Falta la longitud de la ubicación.',
            'cuit.regex' => 'El CUIT tiene que tener 11 dígitos (por ejemplo, 30-71234567-8).',
            'localidad.in' => 'Elegí un barrio de CABA: por ahora BodyFix funciona solo en la Ciudad.',
            'email.required' => 'El correo electrónico es requerido.',
            'email.email' => 'Ingresá un email válido.',
        ];
    }

    private function notTaken(string $column, string $label): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($column, $label): void {
            $registrations = LocalRegistration::query()->where($column, $value);

            $registered = Local::query()->where($column, $value)->exists()
                || (clone $registrations)->where('status', LocalRegistrationStatus::APPROVED)->exists();

            if ($registered) {
                $fail("Ya existe un local registrado con este {$label}.");

                return;
            }

            if ($registrations->where('status', LocalRegistrationStatus::PENDING)->exists()) {
                $fail("Ya hay una solicitud en revisión con este {$label}.");
            }
        };
    }
}
