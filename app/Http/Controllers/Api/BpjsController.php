<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BpjsLog;
use App\Models\BpjsSetting;
use App\Models\Department;
use App\Models\MedicalRecord;
use App\Models\Queue;
use App\Models\User;
use App\Services\Bpjs\BpjsException;
use App\Services\Bpjs\BpjsSync;
use App\Services\Bpjs\PcareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Bridging BPJS PCare: pengaturan, pemetaan, cek peserta, monitor & kirim ulang. */
class BpjsController extends Controller
{
    private const SECRETS = ["secret_key", "user_key", "pcare_password"];

    public function showSettings(): JsonResponse
    {
        return response()->json(["success" => true, "data" => $this->settingsPayload(BpjsSetting::current())]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            "environment" => ["required", Rule::in(BpjsSetting::ENVIRONMENTS)],
            "cons_id" => ["nullable", "string", "max:50"],
            "secret_key" => ["nullable", "string", "max:255"],
            "user_key" => ["nullable", "string", "max:255"],
            "pcare_username" => ["nullable", "string", "max:100"],
            "pcare_password" => ["nullable", "string", "max:255"],
            "app_code" => ["nullable", "string", "max:10"],
            "provider_code" => ["nullable", "string", "max:20"],
            "is_enabled" => ["boolean"],
            "auto_register" => ["boolean"],
            "auto_send_visit" => ["boolean"],
        ]);

        $setting = BpjsSetting::current();
        // Kosong = rahasia lama tidak diubah (tidak pernah dikirim balik ke browser)
        foreach (self::SECRETS as $key) {
            if (blank($validated[$key] ?? null)) {
                unset($validated[$key]);
            }
        }
        $validated["app_code"] = ($validated["app_code"] ?? null) ?: "095";

        $changed = collect(["environment", "cons_id", "pcare_username", "app_code", ...self::SECRETS])
            ->contains(fn ($k) => array_key_exists($k, $validated) && $validated[$k] !== $setting->{$k});

        $setting->fill($validated);
        if ($changed) {
            $setting->fill(["last_tested_at" => null, "last_test_ok" => null, "last_test_message" => null]);
        }
        if ($setting->is_enabled && !$setting->hasCredentials()) {
            return response()->json([
                "success" => false,
                "message" => "Lengkapi Cons ID, Secret Key, User Key, username & password PCare sebelum mengaktifkan BPJS.",
            ], 422);
        }
        $setting->save();

        return response()->json(["success" => true, "message" => "Pengaturan BPJS disimpan", "data" => $this->settingsPayload($setting)]);
    }

    public function testConnection(): JsonResponse
    {
        $setting = BpjsSetting::current();
        if (!$setting->hasCredentials()) {
            return response()->json(["success" => false, "message" => "Lengkapi kredensial BPJS terlebih dahulu."], 422);
        }

        try {
            $count = PcareService::forCurrentClinic()->testConnection();
            $setting->fill(["last_test_ok" => true, "last_test_message" => "Terhubung ke PCare ({$setting->environment}); {$count} referensi kesadaran diterima."]);
        } catch (BpjsException $e) {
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

    /** Cek kepesertaan dari nomor kartu (13 digit) atau NIK (16 digit). */
    public function peserta(Request $request): JsonResponse
    {
        $validated = $request->validate([
            "number" => ["required", "string", "regex:/^\d{13}(\d{3})?$/"],
        ], ["number.regex" => "Masukkan nomor kartu BPJS 13 digit atau NIK 16 digit."]);

        return $this->run(fn (PcareService $s) => [
            "message" => "Data peserta ditemukan",
            "data" => $s->peserta($validated["number"]),
        ]);
    }

    public function references(string $type): JsonResponse
    {
        abort_unless(in_array($type, ["poli", "dokter", "kesadaran", "statuspulang"], true), 404);

        return $this->run(fn (PcareService $s) => ["data" => $s->references($type)]);
    }

    /** Pemetaan poli & dokter klinik ke kode PCare. */
    public function mapping(): JsonResponse
    {
        return response()->json([
            "success" => true,
            "data" => [
                "departments" => Department::orderBy("name")->get(["id", "code", "name", "is_active", "bpjs_poli_code"]),
                "doctors" => User::where("role", User::ROLE_DOKTER)->orderBy("name")
                    ->get(["id", "name", "is_active", "bpjs_doctor_code"]),
            ],
        ]);
    }

    public function setDepartmentPoli(Request $request, Department $department): JsonResponse
    {
        $validated = $request->validate(["code" => ["nullable", "string", "max:10", "regex:/^[0-9A-Za-z]+$/"]]);
        $department->forceFill(["bpjs_poli_code" => $validated["code"] ?: null])->save();

        return response()->json(["success" => true, "message" => "Kode poli PCare {$department->name} disimpan.", "data" => $department->only(["id", "bpjs_poli_code"])]);
    }

    public function setDoctorCode(Request $request, User $user): JsonResponse
    {
        abort_unless($user->role === User::ROLE_DOKTER, 422, "Hanya dokter yang dipetakan ke kode dokter PCare.");
        $validated = $request->validate(["code" => ["nullable", "string", "max:20", "regex:/^[0-9A-Za-z]+$/"]]);
        $user->forceFill(["bpjs_doctor_code" => $validated["code"] ?: null])->save();

        return response()->json(["success" => true, "message" => "Kode dokter PCare {$user->name} disimpan.", "data" => $user->only(["id", "bpjs_doctor_code"])]);
    }

    /** Monitor kunjungan pasien BPJS (pendaftaran + kunjungan) per rentang tanggal. */
    public function visits(Request $request): JsonResponse
    {
        $validated = $request->validate([
            "date_from" => ["nullable", "date"],
            "date_to" => ["nullable", "date"],
            "status" => ["nullable", Rule::in(["all", "unsent", "sent", "failed"])],
            "per_page" => ["nullable", "integer", "min:1", "max:100"],
        ]);
        $from = $validated["date_from"] ?? now()->subDays(6)->toDateString();
        $to = $validated["date_to"] ?? now()->toDateString();

        $base = Queue::query()
            ->whereBetween("queue_date", [$from, $to])
            ->whereHas("patient", fn ($q) => $q->where("patient_type", "bpjs"));

        $counts = [
            "total" => (clone $base)->count(),
            "registered" => (clone $base)->where("bpjs_status", BpjsSync::REGISTERED)->count(),
            "visit_sent" => (clone $base)->whereHas("medicalRecord", fn ($q) => $q->where("bpjs_status", BpjsSync::SENT))->count(),
            "failed" => (clone $base)->where(fn ($q) => $q->where("bpjs_status", BpjsSync::FAILED)
                ->orWhereHas("medicalRecord", fn ($m) => $m->where("bpjs_status", BpjsSync::FAILED)))->count(),
        ];

        $query = (clone $base)->with([
            "patient",
            "department",
            "medicalRecord:id,queue_id,record_number,status,doctor_id,bpjs_status,bpjs_visit_no,bpjs_error,bpjs_attempts,bpjs_sent_at",
            "medicalRecord.doctor:id,name",
        ]);
        match ($validated["status"] ?? "all") {
            "failed" => $query->where(fn ($q) => $q->where("bpjs_status", BpjsSync::FAILED)
                ->orWhereHas("medicalRecord", fn ($m) => $m->where("bpjs_status", BpjsSync::FAILED))),
            "sent" => $query->whereHas("medicalRecord", fn ($q) => $q->where("bpjs_status", BpjsSync::SENT)),
            "unsent" => $query->whereDoesntHave("medicalRecord", fn ($q) => $q->where("bpjs_status", BpjsSync::SENT)),
            default => null,
        };

        $page = $query->orderByDesc("queue_date")->orderByDesc("id")->paginate((int) ($validated["per_page"] ?? 20));

        return response()->json([
            "success" => true,
            "data" => collect($page->items())->map(fn (Queue $q) => [
                "queue_id" => $q->id,
                "queue_code" => $q->queue_code,
                "queue_date" => $q->queue_date?->format("Y-m-d"),
                "queue_status" => $q->status,
                "patient" => $q->patient?->only(["id", "name", "medical_record_number", "bpjs_number"]),
                "department" => $q->department?->only(["id", "name", "bpjs_poli_code"]),
                "registration" => [
                    "status" => $q->bpjs_status,
                    "queue_no" => $q->bpjs_queue_no,
                    "card_no" => $q->bpjs_card_no,
                    "error" => $q->bpjs_error,
                    "attempts" => $q->bpjs_attempts,
                ],
                "visit" => $q->medicalRecord ? [
                    "medical_record_id" => $q->medicalRecord->id,
                    "record_number" => $q->medicalRecord->record_number,
                    "record_status" => $q->medicalRecord->status,
                    "doctor" => $q->medicalRecord->doctor?->name,
                    "status" => $q->medicalRecord->bpjs_status,
                    "visit_no" => $q->medicalRecord->bpjs_visit_no,
                    "error" => $q->medicalRecord->bpjs_error,
                    "attempts" => $q->medicalRecord->bpjs_attempts,
                    "sent_at" => $q->medicalRecord->bpjs_sent_at,
                ] : null,
            ])->values(),
            "meta" => [
                "current_page" => $page->currentPage(),
                "last_page" => $page->lastPage(),
                "total" => $page->total(),
                "counts" => $counts,
                "date_from" => $from,
                "date_to" => $to,
            ],
        ]);
    }

    /** Daftarkan (ulang) antrian ke PCare sekarang juga. */
    public function register(Queue $queue): JsonResponse
    {
        return $this->run(function (PcareService $s) use ($queue) {
            if ($queue->bpjs_status === BpjsSync::REGISTERED) {
                return ["message" => "Antrian sudah terdaftar di PCare (no. urut {$queue->bpjs_queue_no})."];
            }
            if (!BpjsSync::queueRegistration($queue, manual: true)) {
                throw new BpjsException("Antrian ini tidak bisa didaftarkan (pasien bukan BPJS, antrian batal, atau BPJS belum aktif).");
            }
            $queue = (new BpjsSync())->register($queue->id, $s) ?? $queue->fresh();
            if ($queue->bpjs_status !== BpjsSync::REGISTERED) {
                throw new BpjsException($queue->bpjs_error ?: "Pendaftaran gagal.");
            }
            return ["message" => "Terdaftar di PCare, no. urut {$queue->bpjs_queue_no}."];
        });
    }

    /** Kirim (ulang) kunjungan ke PCare sekarang juga. */
    public function sendVisit(MedicalRecord $medicalRecord): JsonResponse
    {
        return $this->run(function (PcareService $s) use ($medicalRecord) {
            if (!BpjsSync::queueVisit($medicalRecord, manual: true)) {
                throw new BpjsException("Kunjungan belum bisa dikirim: pemeriksaan harus selesai, pasien BPJS, dan BPJS aktif.");
            }
            $record = (new BpjsSync())->sendVisit($medicalRecord->id, $s) ?? $medicalRecord->fresh();
            if ($record->bpjs_status !== BpjsSync::SENT) {
                throw new BpjsException($record->bpjs_error ?: "Pengiriman kunjungan gagal.");
            }
            return ["message" => "Kunjungan terkirim ke PCare (no. {$record->bpjs_visit_no})."];
        });
    }

    public function logs(Request $request): JsonResponse
    {
        $query = BpjsLog::query()->latest("id");
        if ($request->filled("status")) {
            $query->where("success", $request->input("status") === "success");
        }
        $logs = $query->paginate(min(100, (int) $request->input("per_page", 20)));

        return response()->json([
            "success" => true,
            "data" => $logs->items(),
            "meta" => ["current_page" => $logs->currentPage(), "last_page" => $logs->lastPage(), "total" => $logs->total()],
        ]);
    }

    // ---------------------------------------------------------------

    private function run(callable $operation): JsonResponse
    {
        if (!BpjsSetting::current()->hasCredentials()) {
            return response()->json(["success" => false, "message" => "Atur kredensial BPJS PCare terlebih dahulu."], 422);
        }
        try {
            $result = $operation(PcareService::forCurrentClinic());
        } catch (BpjsException $e) {
            return response()->json(["success" => false, "message" => $e->getMessage()], 422);
        }

        return response()->json(["success" => true, ...$result]);
    }

    private function settingsPayload(BpjsSetting $s): array
    {
        return [
            "environment" => $s->environment,
            "cons_id" => $s->cons_id,
            "has_secret_key" => filled($s->secret_key),
            "has_user_key" => filled($s->user_key),
            "pcare_username" => $s->pcare_username,
            "has_pcare_password" => filled($s->pcare_password),
            "app_code" => $s->app_code,
            "provider_code" => $s->provider_code,
            "is_enabled" => $s->is_enabled,
            "auto_register" => $s->auto_register,
            "auto_send_visit" => $s->auto_send_visit,
            "is_configured" => $s->hasCredentials(),
            "last_tested_at" => $s->last_tested_at,
            "last_test_ok" => $s->last_test_ok,
            "last_test_message" => $s->last_test_message,
        ];
    }
}
