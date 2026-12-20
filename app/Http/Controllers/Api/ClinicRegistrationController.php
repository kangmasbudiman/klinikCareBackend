<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Services\ClinicProvisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pendaftaran mandiri klinik baru (trial). Pemilik klinik mengisi data klinik
 * dan akun admin; klinik langsung aktif dengan paket trial selama
 * config('clinexa.trial_days') hari. Pemilik aplikasi memantau & memperpanjang
 * lewat panel platform.
 */
class ClinicRegistrationController extends Controller
{
    /** Cek ketersediaan kode klinik + usulan kode dari nama. */
    public function checkCode(Request $request): JsonResponse
    {
        $request->validate([
            "code" => ["nullable", "string", "max:30"],
            "name" => ["nullable", "string", "max:255"],
        ]);

        $code = strtoupper(trim((string) $request->input("code")));
        $valid = $code !== "" && preg_match(Clinic::CODE_PATTERN, $code) === 1;

        return response()->json([
            "success" => true,
            "data" => [
                "code" => $code ?: null,
                "valid" => $valid,
                "available" => $valid && !Clinic::where("code", $code)->exists(),
                "suggestion" => $request->filled("name")
                    ? Clinic::suggestCode($request->input("name"))
                    : null,
                // Info untuk halaman daftar: lama trial & apakah pendaftaran dibuka
                "trial_days" => config("clinexa.trial_days"),
                "open" => (bool) config("clinexa.self_signup"),
            ],
        ]);
    }

    public function register(Request $request, ClinicProvisioner $provisioner): JsonResponse
    {
        if (!config("clinexa.self_signup")) {
            return response()->json([
                "success" => false,
                "message" => "Pendaftaran klinik baru sedang ditutup. Hubungi kami untuk berlangganan.",
            ], 403);
        }

        $request->merge(["code" => strtoupper(trim((string) $request->input("code")))]);

        $validated = $request->validate([
            "clinic_name" => ["required", "string", "max:255"],
            "code" => ["required", "regex:" . Clinic::CODE_PATTERN, Rule::unique("clinics", "code")],
            "owner_name" => ["required", "string", "max:255"],
            "phone" => ["required", "string", "max:30"],
            "email" => ["required", "email", "max:255", "unique:users,email"],
            "password" => ["required", "string", "min:8", "confirmed"],
            "type" => ["nullable", "string", Rule::in(array_keys(Clinic::TYPES))],
            "modules" => ["nullable", "array"],
            "modules.*" => ["string", Rule::in(array_keys(Clinic::MODULES))],
        ], [
            "code.regex" => "Kode klinik 3–20 karakter, hanya huruf dan angka.",
            "code.unique" => "Kode klinik sudah dipakai, pilih kode lain.",
            "email.unique" => "Email sudah terdaftar. Silakan login.",
        ]);

        $trialDays = config("clinexa.trial_days");
        $clinic = $provisioner->provision(
            [
                "code" => $validated["code"],
                "name" => $validated["clinic_name"],
                "type" => $type = $validated["type"] ?? "umum",
                // Tanpa pilihan modul: pakai modul bawaan jenis klinik
                "modules" => Clinic::normalizeModules(
                    $validated["modules"] ?? Clinic::defaultModulesFor($type),
                ),
                "plan" => Clinic::PLAN_TRIAL,
                "registered_via" => Clinic::VIA_SELF_SIGNUP,
                "subscription_ends_at" => now()->addDays($trialDays)->toDateString(),
                "contact_name" => $validated["owner_name"],
                "contact_phone" => $validated["phone"],
                "contact_email" => $validated["email"],
            ],
            [
                "name" => $validated["owner_name"],
                "email" => $validated["email"],
                "password" => $validated["password"],
            ],
        );

        return response()->json([
            "success" => true,
            "message" => "Klinik berhasil didaftarkan. Masa trial {$trialDays} hari dimulai hari ini.",
            "data" => [
                "code" => $clinic->code,
                "name" => $clinic->name,
                "plan" => $clinic->plan,
                "type" => $clinic->type,
                "modules" => $clinic->modules,
                "trial_days" => $trialDays,
                "subscription_ends_at" => $clinic->subscription_ends_at?->toDateString(),
            ],
        ], 201);
    }
}
