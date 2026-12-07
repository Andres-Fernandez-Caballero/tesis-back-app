<?php

namespace App\Http\Middleware;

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
 * Con MP_WEBHOOK_SECRET configurado se rechaza (401) toda notificación sin
 * firma válida. Sin secret solo se loguea un warning para no romper el
 * desarrollo. En ambos casos el pago se re-consulta en la API de MP.
 */
class VerifyMercadoPagoSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('mercadopago.webhook_secret');

        if ($secret === '') {
            Log::warning('MercadoPago webhook: MP_WEBHOOK_SECRET no está configurado, no se valida la firma x-signature.');

            return $next($request);
        }

        if (! self::hasValidSignature($request, $secret)) {
            Log::warning('MercadoPago webhook: firma x-signature ausente o inválida, notificación rechazada.', [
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

        if (! $ts || ! $v1) {
            return false;
        }

        $manifest = '';

        $dataId = self::dataId($request);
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

    /** data.id del query string (es el que firma MP); si no viene, el del body. */
    private static function dataId(Request $request): ?string
    {
        // PHP convierte "data.id" del query string en "data_id".
        $id = $request->query('data_id') ?? $request->query('data.id') ?? $request->input('data.id');

        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }
}
