<?php

namespace App\Services\Payments;

use Illuminate\Http\Request;

/**
 * Lectura de una notificación de Mercado Pago. MP manda dos formatos:
 *  - Webhook: ?data.id=123&type=payment  + body {type, data: {id}}  (firmado con x-signature)
 *  - IPN:     ?id=123&topic=payment|merchant_order                    (sin firma)
 *
 * El middleware de firma y el handler usan estos mismos métodos para que el id
 * que se valida en la firma sea exactamente el id que después se procesa.
 */
final class MercadoPagoNotification
{
    /**
     * data.id del webhook: el del query string (es el que firma MP); si no
     * viene, el del body (en ese caso la firma se calcula con ese mismo id).
     */
    public static function dataId(Request $request): ?string
    {
        // PHP convierte "data.id" del query string en "data_id".
        $id = $request->query('data_id') ?? $request->query('data.id') ?? $request->input('data.id');

        return self::scalarId($id);
    }

    /**
     * ¿Es una notificación IPN (?topic=...&id=...)? Solo si no trae data.id ni
     * type: un webhook no se puede "disfrazar" de IPN para saltear la firma.
     */
    public static function isIpn(Request $request): bool
    {
        return is_string($request->query('topic'))
            && self::scalarId($request->query('id')) !== null
            && self::dataId($request) === null
            && $request->input('type') === null;
    }

    /** @return array{0: ?string, 1: ?string} [tipo, id del recurso] */
    public static function parse(Request $request): array
    {
        if (self::isIpn($request)) {
            return [(string) $request->query('topic'), self::scalarId($request->query('id'))];
        }

        $type = $request->input('type') ?? $request->input('topic');

        return [
            is_string($type) ? $type : null,
            self::dataId($request) ?? self::scalarId($request->input('id')),
        ];
    }

    private static function scalarId(mixed $id): ?string
    {
        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }
}
