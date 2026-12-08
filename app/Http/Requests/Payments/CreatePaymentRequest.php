<?php

namespace App\Http\Requests\Payments;

use Illuminate\Foundation\Http\FormRequest;

class CreatePaymentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // C1 (Fase 4): "fake" confirma sin cobrar, así que solo se acepta si se habilita a propósito.
            'payment_method' => ['required', 'string', \Illuminate\Validation\Rule::in(self::allowedMethods())],
            'booking_id' => 'required|exists:bookings,id',
            'platform' => 'sometimes|string|in:web,native',
            // A dónde vuelve la app después del checkout (solo esquemas de la app).
            'return_url' => ['nullable', 'string', 'max:300', function (string $attribute, mixed $value, \Closure $fail) {
                if (! \App\Services\Payments\AppReturnUrl::isAllowed((string) $value)) {
                    $fail('La URL de retorno no es válida.');
                }
            }],
        ];
    }

    /** @return list<string> */
    public static function allowedMethods(): array
    {
        $methods = [\App\Enums\PaymentMethod::MERCADO_PAGO->value];

        if (config('payments.allow_fake')) {
            $methods[] = \App\Enums\PaymentMethod::FAKE->value;
        }

        return $methods;
    }

    public function messages(): array
    {
        return [
            'payment_method.required' => 'El método de pago es obligatorio.',
            'payment_method.string' => 'El método de pago debe ser una cadena de texto.',
            'booking_id.required' => 'El ID de la reserva es obligatorio.',
            'booking_id.exists' => 'El ID de la reserva debe existir en la base de datos.',
            'payment_method.in' => 'Método de pago no disponible.',
            'platform.in' => 'La plataforma debe ser "web" o "native".',
        ];
    }
}
