<?php

namespace App\Services\Payments;

/**
 * Resultado de pedirle un reembolso a Mercado Pago.
 */
final class RefundOutcome
{
    private function __construct(
        public readonly bool $successful,
        public readonly ?string $refundId = null,
        public readonly ?string $error = null,
    ) {}

    public static function success(?string $refundId = null): self
    {
        return new self(true, $refundId);
    }

    public static function failure(string $error): self
    {
        return new self(false, null, $error);
    }
}
