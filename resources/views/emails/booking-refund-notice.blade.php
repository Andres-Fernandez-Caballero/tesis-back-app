<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reembolso pendiente — BodyFix</title>
    <style>
        body { font-family: 'Segoe UI', Arial, sans-serif; background: #f5f5f5; margin: 0; padding: 0; }
        .container { max-width: 600px; margin: 40px auto; background: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 2px 12px rgba(0,0,0,0.08); }
        .header { background: #b45309; padding: 32px 40px; text-align: center; }
        .header h1 { color: #ffffff; margin: 0; font-size: 22px; font-weight: 700; }
        .body { padding: 32px 40px; }
        .body p { color: #444; line-height: 1.7; font-size: 15px; margin: 0 0 16px; }
        .details { background: #fdf6ec; border-left: 4px solid #b45309; padding: 18px 22px; border-radius: 0 8px 8px 0; margin: 20px 0; }
        .details .row { display: flex; justify-content: space-between; margin: 6px 0; font-size: 14px; }
        .details .label { color: #8a6d3b; }
        .details .value { color: #3a2e1a; font-weight: 600; }
        .amount { font-size: 24px; font-weight: 700; color: #b45309; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>Reembolso pendiente</h1>
        </div>
        <div class="body">
            @if ($duplicatePayment ?? false)
                <p>Llegó un <strong>pago duplicado</strong> para un turno que ya estaba pago y el <strong>reembolso automático por Mercado Pago no se pudo completar</strong>. Reintentalo desde el panel del admin, en <strong>Reembolsos</strong> → <strong>Reintentar</strong>. Si sigue fallando, devolvé ese pago extra a mano (desde la actividad de Mercado Pago o por transferencia).</p>
            @else
                <p>Se canceló un turno pago y el <strong>reembolso automático por Mercado Pago no se pudo completar</strong>. Reintentalo desde el panel del admin, en <strong>Reembolsos</strong> → <strong>Reintentar</strong>. Si sigue fallando, hacelo a mano (desde la actividad de Mercado Pago o por transferencia).</p>
            @endif

            <div class="details">
                <div class="row"><span class="label">Turno</span><span class="value">#{{ $booking->id }}</span></div>
                <div class="row"><span class="label">Cliente</span><span class="value">{{ trim(($booking->user->name ?? '') . ' ' . ($booking->user->last_name ?? '')) }}</span></div>
                <div class="row"><span class="label">Email del cliente</span><span class="value">{{ $booking->user->email ?? '—' }}</span></div>
                <div class="row"><span class="label">Fecha del turno</span><span class="value">{{ \Carbon\Carbon::parse($booking->date)->format('d/m/Y') }} {{ substr($booking->start_time, 0, 5) }}</span></div>
                <div class="row"><span class="label">Monto abonado</span><span class="value">$ {{ number_format((float) $booking->price, 0, ',', '.') }}</span></div>
                <div class="row"><span class="label">% a reembolsar</span><span class="value">{{ $refundPercentage }}%</span></div>
                @if ($refundError)
                    <div class="row"><span class="label">Error de Mercado Pago</span><span class="value">{{ $refundError }}</span></div>
                @endif
            </div>

            <p>Monto a reembolsar:</p>
            <p class="amount">$ {{ number_format($refundAmount, 0, ',', '.') }}</p>
        </div>
    </div>
</body>
</html>
