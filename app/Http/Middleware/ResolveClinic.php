<?php

namespace App\Http\Middleware;

use App\Models\Clinic;
use App\Models\User;
use App\Support\CurrentClinic;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menentukan klinik aktif untuk setiap request API.
 *
 * - User klinik (staf/pasien) → selalu klinik miliknya. Header diabaikan,
 *   jadi user tidak bisa "pindah" ke klinik lain.
 * - Tamu (kiosk, layar antrian, aktivasi pasien) → dari header
 *   X-Clinic-Code atau query ?clinic=KODE.
 * - Admin platform (clinic_id null) → tanpa klinik; hanya boleh rute /platform.
 *
 * Klinik nonaktif/langganan habis ditolak 403, kecuali /auth/me dan
 * /auth/logout agar aplikasi bisa menampilkan pesan dan keluar.
 */
class ResolveClinic
{
    private const ALLOWED_WHEN_SUSPENDED = ["api/auth/me", "api/auth/logout"];

    /** Langganan habis: rute yang tetap terbuka untuk admin klinik. */
    private const ALLOWED_FOR_RENEWAL = [
        "api/subscription",
        "api/subscription/*",
        "api/auth/*",
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = auth("sanctum")->user();
        $clinic = null;

        if ($user instanceof User && $user->clinic_id) {
            $clinic = Clinic::find($user->clinic_id);
        } elseif (!$user) {
            $clinic = Clinic::findByCode(
                $request->header("X-Clinic-Code") ?? $request->query("clinic"),
            );
        }

        // Admin platform tidak punya klinik: hanya rute /platform dan /auth.
        if (
            $user instanceof User &&
            $user->clinic_id === null &&
            !$request->is("api/platform/*", "api/auth/*")
        ) {
            return response()->json(
                [
                    "success" => false,
                    "message" => "Rute ini khusus pengguna klinik.",
                ],
                403,
            );
        }

        if (
            $clinic &&
            !$clinic->canOperate() &&
            !$request->is(...self::ALLOWED_WHEN_SUSPENDED)
        ) {
            $expired = $clinic->isSubscriptionExpired();
            // Langganan habis: admin tetap bisa membuka halaman Langganan
            // (lihat paket, buat tagihan, upload bukti transfer).
            $renewing = $expired &&
                $user instanceof User &&
                $user->canManageSubscription() &&
                ($request->is(...self::ALLOWED_FOR_RENEWAL) ||
                    // kop/nama klinik untuk tampilan (baca saja)
                    ($request->isMethod("GET") && $request->is("api/clinic-settings")));

            if (!$renewing) {
                return response()->json(
                    [
                        "success" => false,
                        "code" => $expired ? "subscription_expired" : "clinic_suspended",
                        "message" => $expired
                            ? "Langganan klinik sudah berakhir. Hubungi admin klinik untuk memperpanjang."
                            : "Layanan klinik sedang tidak aktif. Hubungi pengelola klinik.",
                    ],
                    403,
                );
            }
        }

        $previous = CurrentClinic::get();
        CurrentClinic::set($clinic);
        try {
            return $next($request);
        } finally {
            CurrentClinic::set($previous);
        }
    }
}
