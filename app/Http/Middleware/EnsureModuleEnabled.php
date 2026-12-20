<?php

namespace App\Http\Middleware;

use App\Support\CurrentClinic;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tolak rute milik modul yang tidak diaktifkan klinik, mis. "module:farmasi".
 * Tanpa klinik (admin platform) tidak dibatasi.
 */
class EnsureModuleEnabled
{
    public function handle(Request $request, Closure $next, string $module): Response
    {
        $clinic = CurrentClinic::get();

        if ($clinic && !$clinic->hasModule($module)) {
            return response()->json(
                [
                    "success" => false,
                    "code" => "module_disabled",
                    "module" => $module,
                    "message" => "Fitur ini tidak aktif untuk klinik Anda. Aktifkan di Pengaturan → Jenis & Modul Klinik.",
                ],
                403,
            );
        }

        return $next($request);
    }
}
