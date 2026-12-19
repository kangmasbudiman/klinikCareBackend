<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\SatuSehatLog;
use App\Models\SatuSehatSetting;
use App\Models\User;
use App\Services\SatuSehat\SatuSehatClient;
use App\Services\SatuSehat\SatuSehatException;
use App\Services\SatuSehat\SatuSehatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pengaturan & sinkronisasi SATUSEHAT tahap 1 (khusus admin klinik).
 */
class SatuSehatController extends Controller
{
    /** Jumlah pasien yang dicari per klik "Sinkronkan pasien" (hindari timeout). */
    private const PATIENT_BATCH = 25;

    public function showSettings(): JsonResponse
    {
        return response()->json(["success" => true, "data" => $this->settingsPayload(SatuSehatSetting::current())]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            "environment" => ["required", Rule::in(SatuSehatSetting::ENVIRONMENTS)],
            "client_id" => ["nullable", "string", "max:255"],
            // Kosong = tidak diubah (secret tidak pernah dikirim balik ke browser)
            "client_secret" => ["nullable", "string", "max:500"],
            "organization_id" => ["nullable", "string", "max:100"],
            "is_enabled" => ["boolean"],
        ]);

        $setting = SatuSehatSetting::current();
        if (blank($validated["client_secret"] ?? null)) {
            unset($validated["client_secret"]);
        }

        $credentialsChanged = collect(["environment", "client_id", "client_secret", "organization_id"])
            ->contains(fn($key) => array_key_exists($key, $validated) && $validated[$key] !== $setting->{$key});

        $setting->fill($validated);
        if ($credentialsChanged) {
            // Hasil tes lama tidak berlaku untuk kredensial baru
            $setting->fill(["last_tested_at" => null, "last_test_ok" => null, "last_test_message" => null]);
        }

        if ($setting->is_enabled && !$setting->hasCredentials()) {
            return response()->json([
                "success" => false,
                "message" => "Lengkapi Client ID, Client Secret, dan Organization ID sebelum mengaktifkan SATUSEHAT.",
            ], 422);
        }

        $setting->save();

        return response()->json([
            "success" => true,
            "message" => "Pengaturan SATUSEHAT disimpan",
            "data" => $this->settingsPayload($setting),
        ]);
    }

    public function testConnection(): JsonResponse
    {
        $setting = SatuSehatSetting::current();
        if (!$setting->hasCredentials()) {
            return response()->json(["success" => false, "message" => "Lengkapi kredensial SATUSEHAT terlebih dahulu."], 422);
        }

        try {
            $name = SatuSehatService::forCurrentClinic()->testConnection();
            $setting->fill(["last_test_ok" => true, "last_test_message" => "Terhubung ke organisasi: {$name}"]);
        } catch (SatuSehatException $e) {
            $setting->fill(["last_test_ok" => false, "last_test_message" => $e->getMessage()]);
        }
        $setting->last_tested_at = now();
        $setting->save();

        return response()->json([
            "success" => $setting->last_test_ok,
            "message" => $setting->last_test_message,
            "data" => $this->settingsPayload($setting),
        ], $setting->last_test_ok ? 200 : 422);
    }

    /** Kesiapan data untuk dikirim ke SATUSEHAT. */
    public function readiness(): JsonResponse
    {
        $patients = Patient::query();
        $doctors = User::where("role", User::ROLE_DOKTER)
            ->orderBy("name")
            ->get(["id", "name", "nik", "satusehat_practitioner_id", "is_active"]);
        $departments = Department::orderBy("name")
            ->get(["id", "code", "name", "is_active", "satusehat_location_id"]);

        return response()->json([
            "success" => true,
            "data" => [
                "patients" => [
                    "total" => (clone $patients)->count(),
                    "with_nik" => (clone $patients)->whereNotNull("nik")->where("nik", "!=", "")->count(),
                    "with_ihs" => (clone $patients)->whereNotNull("satusehat_id")->count(),
                ],
                "doctors" => $doctors,
                "departments" => $departments,
                "medicines" => Medicine::where("is_active", true)
                    ->orderBy("name")
                    ->get(["id", "code", "name", "generic_name", "unit", "kfa_code", "kfa_name"])
                    ->map(fn (Medicine $m) => $m->only(["id", "code", "name", "generic_name", "unit", "kfa_code", "kfa_name"]))
                    ->values(),
            ],
        ]);
    }

    /** Cari obat di katalog KFA Kemenkes (untuk mengisi kode KFA obat klinik). */
    public function searchKfa(Request $request): JsonResponse
    {
        $validated = $request->validate(["keyword" => ["required", "string", "min:3", "max:100"]]);

        return $this->run(function () use ($validated) {
            $client = new SatuSehatClient(SatuSehatSetting::current());
            $result = $client->searchKfa($validated["keyword"], 15);
            $items = collect($result["items"]["data"] ?? [])->map(fn ($i) => [
                "kfa_code" => (string) ($i["kfa_code"] ?? ""),
                "name" => $i["name"] ?? "",
                "dosage_form" => $i["dosage_form"]["name"] ?? null,
                "manufacturer" => $i["manufacturer"] ?? null,
            ])->filter(fn ($i) => $i["kfa_code"] !== "")->values();

            return ["message" => "{$items->count()} produk ditemukan", "data" => $items];
        });
    }

    /** Simpan (atau hapus) kode KFA sebuah obat. */
    public function setMedicineKfa(Request $request, Medicine $medicine): JsonResponse
    {
        $validated = $request->validate([
            "kfa_code" => ["nullable", "string", "max:20", "regex:/^[0-9A-Za-z]+$/"],
            "kfa_name" => ["nullable", "string", "max:255"],
        ]);
        $medicine->forceFill([
            "kfa_code" => $validated["kfa_code"] ?: null,
            "kfa_name" => $validated["kfa_code"] ? ($validated["kfa_name"] ?? null) : null,
        ])->save();

        return response()->json([
            "success" => true,
            "message" => $medicine->kfa_code ? "Kode KFA {$medicine->name} disimpan." : "Kode KFA {$medicine->name} dihapus.",
            "data" => $medicine->only(["id", "kfa_code", "kfa_name"]),
        ]);
    }

    public function syncPractitioner(User $user): JsonResponse
    {
        abort_unless($user->role === User::ROLE_DOKTER, 422, "Hanya dokter yang didaftarkan sebagai Practitioner.");

        return $this->run(fn(SatuSehatService $s) => $this->describe($s->syncPractitioner($user), "Dokter"));
    }

    public function syncAllPractitioners(): JsonResponse
    {
        return $this->run(function (SatuSehatService $s) {
            $summary = $this->emptySummary();
            User::where("role", User::ROLE_DOKTER)->whereNull("satusehat_practitioner_id")
                ->get()
                ->each(function (User $doctor) use ($s, &$summary) {
                    $this->tally($summary, fn() => $s->syncPractitioner($doctor));
                });
            return $this->summaryResponse($summary, "dokter");
        });
    }

    public function syncPatient(Patient $patient): JsonResponse
    {
        return $this->run(fn(SatuSehatService $s) => $this->describe($s->syncPatient($patient), "Pasien"));
    }

    /** Cari ID IHS untuk sejumlah pasien ber-NIK yang belum punya ID IHS. */
    public function syncPatientsBatch(Request $request): JsonResponse
    {
        $afterId = (int) $request->input("after_id", 0);

        return $this->run(function (SatuSehatService $s) use ($afterId) {
            $pending = fn() => Patient::whereNull("satusehat_id")->whereNotNull("nik")->where("nik", "!=", "");
            $batch = $pending()->where("id", ">", $afterId)->orderBy("id")->limit(self::PATIENT_BATCH)->get();

            $summary = $this->emptySummary();
            foreach ($batch as $patient) {
                $this->tally($summary, fn() => $s->syncPatient($patient));
            }

            $lastId = $batch->last()?->id ?? $afterId;
            $response = $this->summaryResponse($summary, "pasien");
            $response["data"]["last_id"] = $lastId;
            $response["data"]["remaining"] = $pending()->where("id", ">", $lastId)->count();
            return $response;
        });
    }

    public function syncLocation(Department $department): JsonResponse
    {
        return $this->run(fn(SatuSehatService $s) => [
            "message" => "Poli {$department->name} terdaftar di SATUSEHAT",
            "data" => ["location_id" => $s->syncLocation($department)],
        ]);
    }

    public function syncAllLocations(): JsonResponse
    {
        return $this->run(function (SatuSehatService $s) {
            $ok = 0;
            $failed = [];
            foreach (Department::where("is_active", true)->whereNull("satusehat_location_id")->get() as $department) {
                try {
                    $s->syncLocation($department);
                    $ok++;
                } catch (SatuSehatException $e) {
                    $failed[] = "{$department->name}: {$e->getMessage()}";
                }
            }
            return [
                "message" => "{$ok} poli terdaftar" . ($failed ? ", " . count($failed) . " gagal" : ""),
                "data" => ["registered" => $ok, "failed" => $failed],
            ];
        });
    }

    public function logs(Request $request): JsonResponse
    {
        $query = SatuSehatLog::query()->latest("id");
        if ($request->filled("status")) {
            $query->where("success", $request->input("status") === "success");
        }
        $logs = $query->paginate((int) $request->input("per_page", 20));

        return response()->json([
            "success" => true,
            "data" => $logs->items(),
            "meta" => [
                "current_page" => $logs->currentPage(),
                "last_page" => $logs->lastPage(),
                "total" => $logs->total(),
            ],
        ]);
    }

    // ---------------------------------------------------------------

    /** Jalankan operasi; kredensial kosong/ditolak → 422 dengan pesan jelas. */
    private function run(callable $operation): JsonResponse
    {
        $setting = SatuSehatSetting::current();
        if (!$setting->hasCredentials()) {
            return response()->json(["success" => false, "message" => "Atur kredensial SATUSEHAT terlebih dahulu."], 422);
        }

        try {
            $result = $operation(SatuSehatService::forCurrentClinic());
        } catch (SatuSehatException $e) {
            return response()->json(["success" => false, "message" => $e->getMessage()], 422);
        }

        return response()->json(["success" => true, ...$result]);
    }

    private function describe(array $result, string $who): array
    {
        $message = match ($result["status"]) {
            SatuSehatService::FOUND => "{$who} ditemukan di SATUSEHAT (ID IHS {$result["ihs_id"]})",
            SatuSehatService::NOT_FOUND => "NIK {$who} tidak ditemukan di SATUSEHAT. Periksa kembali NIK-nya.",
            SatuSehatService::INVALID_NIK => "NIK {$who} belum diisi atau tidak 16 digit.",
        };
        return ["message" => $message, "data" => $result];
    }

    private function emptySummary(): array
    {
        return ["found" => 0, "not_found" => 0, "invalid_nik" => 0, "errors" => []];
    }

    private function tally(array &$summary, callable $sync): void
    {
        try {
            $summary[$sync()["status"]]++;
        } catch (SatuSehatException $e) {
            $summary["errors"][] = $e->getMessage();
        }
    }

    private function summaryResponse(array $summary, string $who): array
    {
        $parts = ["{$summary["found"]} {$who} ditemukan"];
        if ($summary["not_found"]) $parts[] = "{$summary["not_found"]} tidak ditemukan";
        if ($summary["invalid_nik"]) $parts[] = "{$summary["invalid_nik"]} NIK kosong/tidak valid";
        if ($summary["errors"]) $parts[] = count($summary["errors"]) . " gagal";

        return ["message" => implode(", ", $parts), "data" => $summary];
    }

    private function settingsPayload(SatuSehatSetting $setting): array
    {
        return [
            "environment" => $setting->environment,
            "client_id" => $setting->client_id,
            "has_client_secret" => filled($setting->client_secret),
            "organization_id" => $setting->organization_id,
            "is_enabled" => $setting->is_enabled,
            "is_configured" => $setting->hasCredentials(),
            "last_tested_at" => $setting->last_tested_at,
            "last_test_ok" => $setting->last_test_ok,
            "last_test_message" => $setting->last_test_message,
        ];
    }
}
