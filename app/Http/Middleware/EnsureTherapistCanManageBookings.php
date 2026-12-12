<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * App del masajista: mismos bloqueos que el portal /app.
 * - CU024: con la contraseña temporal primero la tiene que cambiar.
 * - Con el local suspendido no gestiona turnos.
 */
class EnsureTherapistCanManageBookings
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->must_change_password) {
            return response()->json([
                'message' => 'Por seguridad, cambiá tu contraseña temporal antes de continuar.',
                'reason' => 'cambio_de_contrasena',
            ], 403);
        }

        if ($user?->associatedLocal()?->isSuspended()) {
            return response()->json([
                'message' => 'El local está suspendido: no podés gestionar turnos por ahora.',
                'reason' => 'local_suspendido',
            ], 403);
        }

        return $next($request);
    }
}
