<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restrict a route to users whose `users.role` is one of the given roles.
 *
 * Usage: ->middleware("role:admin_klinik,dokter")
 * Super admin always passes.
 */
class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(
                ["success" => false, "message" => "Unauthenticated."],
                401,
            );
        }

        if ($user->isSuperAdmin() || $user->hasAnyRole($roles)) {
            return $next($request);
        }

        return response()->json(
            [
                "success" => false,
                "message" => "Anda tidak memiliki akses ke fitur ini.",
            ],
            403,
        );
    }
}
