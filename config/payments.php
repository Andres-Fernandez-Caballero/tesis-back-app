<?php

return [
    /*
     * Pago simulado ("fake"): confirma el turno sin cobrar. Solo para pruebas locales.
     * Apagado por defecto: si se habilita en producción, cualquiera confirma turnos gratis.
     */
    'allow_fake' => (bool) env('PAYMENTS_ALLOW_FAKE', false),
];
