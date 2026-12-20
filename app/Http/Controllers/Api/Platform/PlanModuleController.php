<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\PlatformSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Paket langganan → modul yang termasuk. Hanya admin platform. Perubahan
 * langsung berlaku untuk semua klinik di paket tersebut.
 */
class PlanModuleController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(["success" => true, "data" => self::payload()]);
    }

    public function update(Request $request): JsonResponse
    {
        $rules = ["plans" => ["required", "array"]];
        foreach (Clinic::PLANS as $plan) {
            $rules["plans.{$plan}"] = ["required", "array"];
            $rules["plans.{$plan}.*"] = ["string", Rule::in(array_keys(Clinic::MODULES))];
        }
        $validated = $request->validate($rules);

        $map = [];
        foreach (Clinic::PLANS as $plan) {
            $map[$plan] = Clinic::normalizeModules($validated["plans"][$plan]);
        }
        PlatformSetting::setValue("plan_modules", $map);

        return response()->json([
            "success" => true,
            "message" => "Modul per paket disimpan",
            "data" => self::payload(),
        ]);
    }

    public function updateContact(Request $request): JsonResponse
    {
        $validated = $request->validate([
            "whatsapp" => ["nullable", "string", "regex:/^[0-9+\\-\\s]{8,20}$/"],
            "email" => ["nullable", "email", "max:255"],
        ]);
        // Simpan nomor WA dalam format internasional tanpa simbol (62xxx)
        $wa = preg_replace("/\\D/", "", (string) ($validated["whatsapp"] ?? ""));
        if (str_starts_with($wa, "0")) {
            $wa = "62" . substr($wa, 1);
        }
        PlatformSetting::setValue("sales_contact", [
            "whatsapp" => $wa ?: null,
            "email" => $validated["email"] ?? null,
        ]);

        return response()->json([
            "success" => true,
            "message" => "Kontak penjualan disimpan",
            "data" => self::payload(),
        ]);
    }

    private static function payload(): array
    {
        $counts = Clinic::query()->selectRaw("plan, count(*) c")->groupBy("plan")->pluck("c", "plan");

        return [
            "plans" => collect(Clinic::PLANS)->map(fn ($p) => [
                "key" => $p,
                "label" => Clinic::PLAN_LABELS[$p] ?? $p,
                "clinic_count" => (int) ($counts[$p] ?? 0),
            ])->values(),
            "modules" => collect(Clinic::MODULES)->map(fn ($m, $key) => ["key" => $key, ...$m])->values(),
            "matrix" => Clinic::planModules(),
            "defaults" => Clinic::DEFAULT_PLAN_MODULES,
            "contact" => \App\Http\Controllers\Api\SubscriptionController::contact(),
        ];
    }
}
