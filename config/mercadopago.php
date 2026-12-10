<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Mercado Pago Credentials
    |--------------------------------------------------------------------------
    |
    | Credenciales de la cuenta de Mercado Pago.
    | Usar SIEMPRE las credenciales de PRUEBA (empiezan con TEST-) para sandbox.
    | Nunca hardcodear estos valores — sólo a través de variables de entorno.
    |
    */

    'access_token' => env('MP_ACCESS_TOKEN'),
    'public_key' => env('MP_PUBLIC_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Sandbox Mode
    |--------------------------------------------------------------------------
    |
    | true  → usa sandbox_init_point y credenciales TEST-
    | false → usa init_point y credenciales reales (producción)
    |
    */

    'sandbox' => env('MP_SANDBOX', true),

    /*
    |--------------------------------------------------------------------------
    | Mobile App URL Scheme
    |--------------------------------------------------------------------------
    |
    | Scheme del deep link de la app mobile, registrado en app.json como "scheme".
    | Se usa para las back_urls de Mercado Pago en mobile checkout.
    | En Expo Go, Expo registra este scheme en el dispositivo automáticamente.
    |
    */

    'mobile_scheme' => env('MOBILE_APP_SCHEME', 'bodyfix'),

    // En producción, aceptar la URL de retorno de Expo Go (exp:// hacia una IP de red local).
    // Solo para probar la app con Expo Go contra el servidor; apagar al publicar la app.
    'allow_expo_go_return' => (bool) env('MP_ALLOW_EXPO_GO', false),

    /*
    | URL pública base (p. ej. dominio de ngrok en desarrollo) para las URLs que
    | se le pasan a Mercado Pago (notification_url y back_urls web). Si está
    | vacía se usa route() normal, que toma el host del request actual.
    */
    'public_url' => env('MP_PUBLIC_URL'),

    /*
    | Clave secreta de los webhooks (panel de MP > Tus integraciones > tu
    | aplicación > Webhooks > "Clave secreta"). Con valor, se rechazan las
    | notificaciones sin firma x-signature válida; vacía, solo se loguea un
    | warning (útil en desarrollo).
    */
    'webhook_secret' => env('MP_WEBHOOK_SECRET'),

    /*
    | Antigüedad máxima (en segundos) del ts de la firma x-signature. Evita que
    | se reuse una notificación firmada vieja. Por defecto 10 minutos.
    */
    'webhook_max_age_seconds' => (int) env('MP_WEBHOOK_MAX_AGE_SECONDS', 600),

];
