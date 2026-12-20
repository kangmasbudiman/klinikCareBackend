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
 * Jenis klinik & modul fitur yang aktif. Diatur admin klinik sendiri
 * (dan admin platform lewat /platform/clinics).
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
        self::apply($clinic, self::validated($request));

        return response()->json([
            "success" => true,
            "message" => "Jenis & modul klinik disimpan",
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
            "modules" => $clinic->modules ?? array_keys(Clinic::MODULES),
            "types" => collect(Clinic::TYPES)->map(fn ($t, $key) => [
                "key" => $key, "label" => $t["label"], "modules" => $t["modules"],
            ])->values(),
            "available_modules" => collect(Clinic::MODULES)->map(fn ($m, $key) => [
                "key" => $key, ...$m,
            ])->values(),
        ];
    }
}
