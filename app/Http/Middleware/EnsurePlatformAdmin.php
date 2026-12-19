<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Rute /platform: hanya pemilik aplikasi (bukan super_admin klinik). */
class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->user()?->isPlatformAdmin()) {
            return response()->json(
                ["success" => false, "message" => "Khusus admin platform."],
                403,
            );
        }

        return $next($request);
    }
}
