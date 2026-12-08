<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum PaymentStatus: string implements HasLabel
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case PROCESSING = 'processing';
    case FAILED = 'failed';
    case REFUNDED = 'refunded';
    // Reembolso parcial (R3: el cliente cancela con menos de 24 hs y se le devuelve el 50%).
    case PARTIALLY_REFUNDED = 'partially_refunded';
    // Reembolso pedido a Mercado Pago y todavía sin respuesta (evita reembolsar dos
    // veces el mismo pago si llegan dos cancelaciones a la vez). También queda así
    // un pago duplicado cuyo reembolso automático falló (lo hace el admin a mano).
    case REFUND_PENDING = 'refund_pending';

    public function getLabel(): ?string
    {
        return $this->name;
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function labels(): array
    {
        return array_map(fn($case) => $case->getLabel(), self::cases());
    }

    public static function asArray(): array
    {
        return array_combine(self::values(), self::labels());
    }
}
