<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Recuperar contraseña — BodyFix</title>
    <style>
        body { font-family: 'Segoe UI', Arial, sans-serif; background: #f5f5f5; margin: 0; padding: 0; }
        .container { max-width: 600px; margin: 40px auto; background: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 2px 12px rgba(0,0,0,0.08); }
        .header { background: #F7901E; padding: 32px 40px; text-align: center; }
        .header h1 { color: #ffffff; margin: 0; font-size: 22px; font-weight: 700; }
        .body { padding: 32px 40px; }
        .body p { color: #444; line-height: 1.7; font-size: 15px; margin: 0 0 16px; }
        .code { font-size: 36px; font-weight: 700; letter-spacing: 10px; color: #1f2937; text-align: center; background: #f3f4f6; border-radius: 10px; padding: 18px 0; margin: 24px 0; }
        .muted { color: #888 !important; font-size: 13px !important; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>Recuperá tu contraseña</h1>
        </div>
        <div class="body">
            <p>Hola{{ $user->name ? ' ' . $user->name : '' }},</p>
            <p>Tu código para recuperar la contraseña de BodyFix es:</p>
            <div class="code">{{ $code }}</div>
            <p>Ingresalo en la app junto con tu nueva contraseña. El código vence en {{ $expiresInMinutes }} minutos y se puede usar una sola vez.</p>
            <p class="muted">Si no pediste recuperar tu contraseña, ignorá este mail: tu contraseña actual sigue funcionando.</p>
        </div>
    </div>
</body>
</html>
