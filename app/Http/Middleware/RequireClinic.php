<?php

namespace App\Http\Middleware;

use App\Support\CurrentClinic;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rute yang menyentuh data klinik tapi bisa diakses tamu (kiosk, layar
 * antrian, info klinik, aktivasi pasien) wajib menyebut klinik lewat
 * header X-Clinic-Code atau ?clinic=KODE. Tanpa ini, scope tidak memfilter.
 */
class RequireClinic
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!CurrentClinic::id()) {
            return response()->json(
                [
                    "success" => false,
                    "code" => "clinic_required",
                    "message" => "Kode klinik tidak ditemukan.",
                ],
                404,
            );
        }

        return $next($request);
    }
}
