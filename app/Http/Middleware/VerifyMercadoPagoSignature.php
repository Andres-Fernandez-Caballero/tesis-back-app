<?php

namespace App\Http\Middleware;

use App\Services\Payments\MercadoPagoNotification;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Valida el origen de las notificaciones de Mercado Pago (auditoría M1).
 *
 * MP firma cada webhook con el header x-signature ("ts=...,v1=...") donde v1 es
 * el HMAC SHA256 del manifest "id:{data.id};request-id:{x-request-id};ts:{ts};"
 * con la clave secreta de la aplicación (Tus integraciones > Webhooks). Si
 * algún dato no viene en la notificación, se omite esa parte del manifest
 * (así lo indica la documentación "Validar origen de una notificación").
 *
 * Con MP_WEBHOOK_SECRET configurado:
 *  - Webhooks (type=payment / data.id): se exige firma válida y un ts reciente
 *    (por defecto 10 minutos, MP_WEBHOOK_MAX_AGE_SECONDS) para que no se pueda
 *    reusar una notificación vieja. El id firmado es el mismo que procesa el
 *    handler (ver MercadoPagoNotification::dataId).
 *  - IPN (?topic=merchant_order|payment&id=...): MP no las firma, así que se
 *    dejan pasar sin firma. Es seguro porque del IPN solo se usa el id: el
 *    handler re-consulta el pago/la orden en la API de MP con nuestro access
 *    token y valida referencia ('booking:{id}'), preference, monto y moneda, y
 *    cada pago se aplica una sola vez. Un IPN falso solo puede pedirnos que
 *    revisemos un pago real.
 *
 * Sin secret solo se loguea un warning para no romper el desarrollo.
 */
class VerifyMercadoPagoSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('mercadopago.webhook_secret');

        if ($secret === '') {
            // Fase 4 (B4): en producción no se aceptan notificaciones sin poder validar la firma.
            if (app()->isProduction()) {
                Log::error('MercadoPago webhook: falta MP_WEBHOOK_SECRET en producción; notificación rechazada.');

                return response()->json(['message' => 'Webhook no configurado.'], 503);
            }

            Log::warning('MercadoPago webhook: MP_WEBHOOK_SECRET no está configurado, no se valida la firma x-signature.');

            return $next($request);
        }

        if (MercadoPagoNotification::isIpn($request)) {
            Log::info('MercadoPago webhook: notificación IPN sin firma aceptada (se re-consulta en la API de MP).', [
                'path' => $request->path(),
                'topic' => $request->query('topic'),
                'id' => $request->query('id'),
            ]);

            return $next($request);
        }

        if (! self::hasValidSignature($request, $secret)) {
            Log::warning('MercadoPago webhook: firma x-signature ausente, inválida o vencida; notificación rechazada.', [
                'path' => $request->path(),
                'x_request_id' => $request->header('x-request-id'),
                'query' => $request->query(),
            ]);

            return response()->json(['message' => 'Firma inválida.'], 401);
        }

        return $next($request);
    }

    public static function hasValidSignature(Request $request, string $secret): bool
    {
        $header = (string) $request->header('x-signature', '');

        if ($header === '') {
            return false;
        }

        $parts = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);
            if ($key !== null && $value !== null) {
                $parts[trim($key)] = trim($value);
            }
        }

        $ts = $parts['ts'] ?? null;
        $v1 = $parts['v1'] ?? null;

        if (! $ts || ! $v1 || ! self::isFresh($ts)) {
            return false;
        }

        $manifest = '';

        $dataId = MercadoPagoNotification::dataId($request);
        if ($dataId !== null) {
            // Si el id es alfanumérico, MP lo firma en minúsculas.
            $manifest .= 'id:'.strtolower($dataId).';';
        }

        $requestId = $request->header('x-request-id');
        if ($requestId) {
            $manifest .= "request-id:{$requestId};";
        }

        $manifest .= "ts:{$ts};";

        return hash_equals(hash_hmac('sha256', $manifest, $secret), strtolower($v1));
    }

    /**
     * ¿El ts de la firma es reciente? MP lo manda en segundos o en milisegundos
     * según la integración; se aceptan los dos. Se tolera hasta 1 minuto de
     * desfase hacia el futuro por diferencias de reloj.
     */
    private static function isFresh(string $ts): bool
    {
        if (! ctype_digit($ts)) {
            return false;
        }

        $seconds = (int) $ts;
        if ($seconds > 100_000_000_000) {
            $seconds = intdiv($seconds, 1000);
        }

        $maxAge = (int) config('mercadopago.webhook_max_age_seconds', 600);
        $age = now()->timestamp - $seconds;

        return $age <= $maxAge && $age >= -60;
    }
}
