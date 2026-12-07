<?php

namespace App\Http\Middleware;

use App\Models\Users\States\BannedUserState;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rechaza requests de la API hechas con el token de un usuario baneado
 * (los tokens de Sanctum no vencen, así que banear no alcanzaba).
 */
class RejectBannedUsers
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');

        if ($user && $user->state instanceof BannedUserState) {
            return response()->json(['message' => 'Tu cuenta está bloqueada.'], 403);
        }

        return $next($request);
    }
}
