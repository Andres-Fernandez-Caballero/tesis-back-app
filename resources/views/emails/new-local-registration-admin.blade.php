<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nueva solicitud de alta de local — BodyFix</title>
    <style>
        body { font-family: 'Segoe UI', Arial, sans-serif; background: #f5f5f5; margin: 0; padding: 0; }
        .container { max-width: 600px; margin: 40px auto; background: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 2px 12px rgba(0,0,0,0.08); }
        .header { background: #d97706; padding: 36px 40px; text-align: center; }
        .header h1 { color: #ffffff; margin: 0; font-size: 24px; font-weight: 700; }
        .body { padding: 36px 40px; }
        .body p { color: #444; line-height: 1.7; font-size: 15px; margin: 0 0 16px; }
        table { width: 100%; border-collapse: collapse; margin: 16px 0 24px; }
        td { padding: 8px 0; border-bottom: 1px solid #eee; font-size: 14px; color: #444; vertical-align: top; }
        td.label { font-weight: 600; width: 140px; color: #222; }
        .btn { display: inline-block; background: #d97706; color: #ffffff !important; text-decoration: none; padding: 12px 24px; border-radius: 8px; font-weight: 600; }
        .footer { background: #f9f9f9; padding: 24px 40px; text-align: center; border-top: 1px solid #eee; }
        .footer p { color: #999; font-size: 13px; margin: 0; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>Nueva solicitud de alta de local</h1>
        </div>
        <div class="body">
            <p>Llegó una nueva solicitud para sumar un local a BodyFix. Revisala y aprobala o rechazala desde el panel.</p>

            <table>
                <tr><td class="label">Local</td><td>{{ $registration->nombre_local }}</td></tr>
                <tr><td class="label">Responsable</td><td>{{ $registration->nombre }} {{ $registration->apellido }}</td></tr>
                <tr><td class="label">CUIT</td><td>{{ $registration->cuit }}</td></tr>
                <tr><td class="label">Email</td><td>{{ $registration->email }}</td></tr>
                <tr><td class="label">Teléfono</td><td>{{ $registration->telefono }}</td></tr>
                <tr><td class="label">Dirección</td><td>{{ $registration->direccion }}, {{ $registration->localidad }}</td></tr>
                @if ($registration->instagram)
                    <tr><td class="label">Instagram</td><td>{{ $registration->instagram }}</td></tr>
                @endif
                @if ($registration->descripcion)
                    <tr><td class="label">Descripción</td><td>{{ $registration->descripcion }}</td></tr>
                @endif
            </table>

            <p style="text-align: center;">
                <a href="{{ $url }}" class="btn">Ver solicitud en el panel</a>
            </p>
        </div>
        <div class="footer">
            <p>BodyFix &mdash; Este es un mensaje automático.</p>
        </div>
    </div>
</body>
</html>
