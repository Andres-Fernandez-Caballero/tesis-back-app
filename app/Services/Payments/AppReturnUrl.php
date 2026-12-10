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
 * Las de Expo Go (exp://) solo fuera de producción y hacia una IP de la red local.
 */
final class AppReturnUrl
{
    public static function isAllowed(?string $url): bool
    {
        if ($url === null || $url === '' || strlen($url) > 300 || preg_match('/\s/', $url)) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (! str_starts_with(strtolower($url), $scheme.'://')) {
            return false;
        }

        // El esquema propio de la app (bodyfix://). Nunca uno web: sería redirigir a cualquier sitio.
        $appScheme = strtolower((string) config('mercadopago.mobile_scheme', 'bodyfix'));
        if ($scheme === $appScheme && ! in_array($appScheme, ['http', 'https', 'exp', 'exps', ''], true)) {
            return true;
        }

        // Fase 4 (M3): Expo Go solo en desarrollo y hacia la compu de desarrollo (red local).
        return in_array($scheme, ['exp', 'exps'], true)
            && (! app()->isProduction() || config('mercadopago.allow_expo_go_return'))
            && self::isLocalHost((string) parse_url($url, PHP_URL_HOST));
    }

    private static function isLocalHost(string $host): bool
    {
        if ($host === 'localhost') {
            return true;
        }

        // IP privada (192.168.x.x, 10.x.x.x, 172.16-31.x.x) o loopback.
        return filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** Agrega status y booking_id a la URL de retorno. */
    public static function withResult(string $url, string $status, int|string|null $bookingId): string
    {
        $query = http_build_query(['status' => $status, 'booking_id' => $bookingId]);

        return $url.(str_contains($url, '?') ? '&' : '?').$query;
    }
}
