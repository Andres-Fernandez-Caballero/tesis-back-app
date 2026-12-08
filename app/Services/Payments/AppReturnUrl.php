<?php

namespace App\Services\Payments;

/**
 * URL de retorno a la app después del checkout de Mercado Pago.
 *
 * La app manda la suya (Linking.createURL('payment-callback')):
 * - Expo Go:  exp://192.168.x.x:8082/--/payment-callback
 * - build:    bodyfix://payment-callback
 *
 * Solo se aceptan esquemas de la app: el backend redirige ahí desde
 * /payments/mp-return, así que aceptar cualquier URL sería un open redirect.
 */
final class AppReturnUrl
{
    public static function isAllowed(?string $url): bool
    {
        if ($url === null || $url === '' || strlen($url) > 300 || preg_match('/\s/', $url)) {
            return false;
        }

        $schemes = array_unique([(string) config('mercadopago.mobile_scheme', 'bodyfix'), 'exp', 'exps']);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, $schemes, true) && str_starts_with(strtolower($url), $scheme.'://');
    }

    /** Agrega status y booking_id a la URL de retorno. */
    public static function withResult(string $url, string $status, int|string|null $bookingId): string
    {
        $query = http_build_query(['status' => $status, 'booking_id' => $bookingId]);

        return $url.(str_contains($url, '?') ? '&' : '?').$query;
    }
}
