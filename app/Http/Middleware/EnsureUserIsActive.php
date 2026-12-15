<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reject requests from users that were deactivated after their token
 * was issued (login already blocks inactive users, existing tokens did not).
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && !$user->is_active) {
            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken && $token->exists) {
                $token->delete();
            }

            return response()->json(
                [
                    "success" => false,
                    "message" => "Akun Anda tidak aktif. Hubungi administrator.",
                ],
                403,
            );
        }

        return $next($request);
    }
}
