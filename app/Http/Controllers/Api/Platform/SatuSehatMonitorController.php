<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\Department;
use App\Models\MedicalRecord;
use App\Models\Medicine;
use App\Models\Prescription;
use App\Models\SatuSehatSetting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Dashboard admin platform: kepatuhan pengiriman SATUSEHAT semua klinik.
 *
 * Patokan KMK HK.02.01/MENKES/1030/2023: minimal 50% kunjungan (Encounter &
 * Condition) terkirim, dinilai per 4 minggu berturut-turut.
 */
class SatuSehatMonitorController extends Controller
{
    public const TARGET_PERCENT = 50;

    public function overview(Request $request): JsonResponse
    {
        $validated = $request->validate(["days" => ["nullable", "integer", "in:7,28,90"]]);
        $days = (int) ($validated["days"] ?? 28);
        $since = now()->subDays($days)->startOfDay();

        $clinics = Clinic::orderBy("name")->get(["id", "code", "name", "plan", "is_active"]);
        $ids = $clinics->pluck("id");

        $settings = SatuSehatSetting::withoutGlobalScopes()->whereIn("clinic_id", $ids)->get()->keyBy("clinic_id");

        $visits = $this->grouped(
            MedicalRecord::withoutGlobalScopes()->where("status", "completed")->where("completed_at", ">=", $since),
            "COALESCE(satusehat_status, 'unsent')",
        );
        $dispense = $this->grouped(
            Prescription::withoutGlobalScopes()->where("status", "completed")->where("updated_at", ">=", $since),
            "COALESCE(satusehat_status, 'unsent')",
        );
        $lastSent = MedicalRecord::withoutGlobalScopes()
            ->whereNotNull("satusehat_sent_at")
            ->selectRaw("clinic_id, MAX(satusehat_sent_at) as last_sent")
            ->groupBy("clinic_id")
            ->pluck("last_sent", "clinic_id");
        $lastError = MedicalRecord::withoutGlobalScopes()
            ->where("satusehat_status", MedicalRecord::SS_FAILED)
            ->whereNotNull("satusehat_error")
            ->orderByDesc("id")
            ->get(["clinic_id", "satusehat_error"])
            ->unique("clinic_id")
            ->pluck("satusehat_error", "clinic_id");

        $doctors = $this->ready(User::withoutGlobalScopes()->where("role", User::ROLE_DOKTER)->where("is_active", true), "satusehat_practitioner_id");
        $depts = $this->ready(Department::withoutGlobalScopes()->where("is_active", true), "satusehat_location_id");
        $medicines = $this->ready(Medicine::withoutGlobalScopes()->where("is_active", true), "kfa_code");

        $rows = $clinics->map(function (Clinic $clinic) use ($settings, $visits, $dispense, $lastSent, $lastError, $doctors, $depts, $medicines) {
            $setting = $settings->get($clinic->id);
            $v = $visits->get($clinic->id, collect());
            $d = $dispense->get($clinic->id, collect());

            $completed = (int) $v->sum();
            $sent = (int) ($v["sent"] ?? 0);
            $coverage = $completed > 0 ? round($sent / $completed * 100, 1) : null;

            return [
                "clinic" => $clinic->only(["id", "code", "name", "plan", "is_active"]),
                "connection" => [
                    "configured" => (bool) $setting?->hasCredentials(),
                    "enabled" => (bool) $setting?->is_enabled,
                    "environment" => $setting?->environment ?? "sandbox",
                    "last_test_ok" => $setting?->last_test_ok,
                    "last_tested_at" => $setting?->last_tested_at,
                ],
                "visits" => [
                    "completed" => $completed,
                    "sent" => $sent,
                    "failed" => (int) ($v["failed"] ?? 0),
                    "pending" => (int) (($v["pending"] ?? 0) + ($v["sending"] ?? 0)),
                    "unsent" => (int) ($v["unsent"] ?? 0),
                    "coverage" => $coverage,
                    "meets_target" => $coverage !== null && $coverage >= self::TARGET_PERCENT,
                    "last_sent_at" => $lastSent[$clinic->id] ?? null,
                    "last_error" => $lastError[$clinic->id] ?? null,
                ],
                "dispense" => [
                    "completed" => (int) $d->sum(),
                    "sent" => (int) ($d["sent"] ?? 0),
                    "failed" => (int) ($d["failed"] ?? 0),
                ],
                "readiness" => [
                    "doctors" => $doctors[$clinic->id] ?? ["total" => 0, "ready" => 0],
                    "departments" => $depts[$clinic->id] ?? ["total" => 0, "ready" => 0],
                    "medicines" => $medicines[$clinic->id] ?? ["total" => 0, "ready" => 0],
                ],
                "status" => $this->status($setting, $completed, $coverage),
            ];
        });

        $completed = $rows->sum("visits.completed");
        $sent = $rows->sum("visits.sent");

        return response()->json([
            "success" => true,
            "data" => $rows->values(),
            "summary" => [
                "days" => $days,
                "target_percent" => self::TARGET_PERCENT,
                "clinics" => $rows->count(),
                "connected" => $rows->where("connection.enabled", true)->where("connection.configured", true)->count(),
                "production" => $rows->where("connection.enabled", true)->where("connection.environment", "production")->count(),
                "meets_target" => $rows->where("visits.meets_target", true)->count(),
                "visits_completed" => $completed,
                "visits_sent" => $sent,
                "visits_failed" => $rows->sum("visits.failed"),
                "coverage" => $completed > 0 ? round($sent / $completed * 100, 1) : null,
                "dispense_sent" => $rows->sum("dispense.sent"),
            ],
        ]);
    }

    /** @return Collection<int, Collection<string,int>> clinic_id => [status => jumlah] */
    private function grouped($query, string $expr): Collection
    {
        return $query->selectRaw("clinic_id, {$expr} as s, COUNT(*) as n")
            ->groupBy("clinic_id", "s")
            ->get()
            ->groupBy("clinic_id")
            ->map(fn ($rows) => $rows->pluck("n", "s")->map(fn ($n) => (int) $n));
    }

    /** @return array<int, array{total:int, ready:int}> */
    private function ready($query, string $column): array
    {
        return $query->selectRaw("clinic_id, COUNT(*) as total, SUM(CASE WHEN {$column} IS NOT NULL AND {$column} != '' THEN 1 ELSE 0 END) as ready")
            ->groupBy("clinic_id")
            ->get()
            ->mapWithKeys(fn ($r) => [$r->clinic_id => ["total" => (int) $r->total, "ready" => (int) $r->ready]])
            ->all();
    }

    /** not_configured | disabled | connection_error | sandbox | no_visits | below_target | ok */
    private function status(?SatuSehatSetting $setting, int $completed, ?float $coverage): string
    {
        if (!$setting?->hasCredentials()) {
            return "not_configured";
        }
        if (!$setting->is_enabled) {
            return "disabled";
        }
        if ($setting->last_test_ok === false) {
            return "connection_error";
        }
        if ($setting->environment !== "production") {
            return "sandbox";
        }
        if ($completed === 0) {
            return "no_visits";
        }
        return $coverage >= self::TARGET_PERCENT ? "ok" : "below_target";
    }
}
