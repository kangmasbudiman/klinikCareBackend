<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\SatuSehatSetting;
use App\Support\CurrentClinic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Jenis klinik & modul fitur yang aktif. Admin klinik hanya bisa menyalakan/
 * mematikan modul yang termasuk paket langganannya (+ add-on); menambah hak
 * modul hanya lewat admin platform (/platform/clinics, /platform/plans).
 */
class ClinicModuleController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(["success" => true, "data" => self::payload(CurrentClinic::get())]);
    }

    public function update(Request $request): JsonResponse
    {
        $clinic = CurrentClinic::get();
        $data = self::validated($request);

        $dropped = [];
        if (array_key_exists("modules", $data)) {
            $entitled = $clinic->entitledModules();
            $dropped = array_values(array_diff(Clinic::normalizeModules($data["modules"]), $entitled));
            $data["modules"] = array_values(array_intersect(Clinic::normalizeModules($data["modules"]), $entitled));
        }
        self::apply($clinic, $data);

        $message = "Jenis & modul klinik disimpan";
        if ($dropped) {
            $labels = collect($dropped)->map(fn ($k) => Clinic::MODULES[$k]["label"] ?? $k)->implode(", ");
            $message .= ". Tidak termasuk paket: {$labels}";
        }

        return response()->json([
            "success" => true,
            "message" => $message,
            "data" => self::payload($clinic),
        ]);
    }

    public static function validated(Request $request): array
    {
        return $request->validate([
            "type" => ["sometimes", "required", "string", Rule::in(array_keys(Clinic::TYPES))],
            "modules" => ["sometimes", "array"],
            "modules.*" => ["string", Rule::in(array_keys(Clinic::MODULES))],
        ]);
    }

    /** Simpan jenis/modul; mematikan modul SATUSEHAT juga menghentikan pengiriman. */
    public static function apply(Clinic $clinic, array $data): void
    {
        if (array_key_exists("modules", $data)) {
            $data["modules"] = Clinic::normalizeModules($data["modules"]);
        }
        $clinic->fill($data)->save();
        self::stopSatuSehatIfOff($clinic);
    }

    public static function stopSatuSehatIfOff(Clinic $clinic): void
    {
        if (!$clinic->hasModule("satusehat")) {
            CurrentClinic::run($clinic, function () {
                SatuSehatSetting::query()->where("is_enabled", true)->update(["is_enabled" => false]);
            });
        }
    }

    public static function payload(Clinic $clinic): array
    {
        return [
            "type" => $clinic->type,
            "type_label" => $clinic->type_label,
            "modules" => $clinic->activeModules(),
            "plan" => $clinic->plan,
            "plan_label" => Clinic::PLAN_LABELS[$clinic->plan] ?? $clinic->plan,
            "entitled_modules" => $clinic->entitledModules(),
            "extra_modules" => $clinic->extra_modules ?? [],
            "types" => collect(Clinic::TYPES)->map(fn ($t, $key) => [
                "key" => $key, "label" => $t["label"], "modules" => $t["modules"],
            ])->values(),
            "available_modules" => collect(Clinic::MODULES)->map(fn ($m, $key) => [
                "key" => $key, ...$m,
            ])->values(),
        ];
    }
}
