<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordResult;
use App\Models\Prescription;
use App\Models\SatuSehatSetting;
use App\Services\SatuSehat\DispenseSender;
use App\Services\SatuSehat\EncounterSender;
use App\Services\SatuSehat\ResultSender;
use App\Services\SatuSehat\SatuSehatClient;
use App\Services\SatuSehat\SatuSehatException;
use App\Services\SatuSehat\SatuSehatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * SATUSEHAT tahap 2: pantau & kirim ulang kunjungan (Encounter + Condition + Observation).
 */
class SatuSehatEncounterController extends Controller
{
    private const BATCH = 10;

    /** Daftar kunjungan selesai beserta status kirimnya. */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            "status" => ["nullable", Rule::in(["unsent", "pending", "sending", "sent", "failed"])],
            "search" => ["nullable", "string", "max:100"],
        ]);

        $query = MedicalRecord::query()
            ->where("status", "completed")
            ->with([
                "patient:id,name,medical_record_number", "doctor:id,name", "department:id,name",
                "prescriptions:id,medical_record_id,status,satusehat_status,satusehat_error",
                "results:id,medical_record_id,loinc_code,satusehat_status,satusehat_error,satusehat_resource_ids",
            ])
            ->select([
                "id", "record_number", "patient_id", "doctor_id", "department_id", "visit_date", "completed_at",
                "satusehat_status", "satusehat_encounter_id", "satusehat_error", "satusehat_attempts", "satusehat_sent_at",
                "satusehat_resource_ids",
            ])
            ->latest("completed_at")
            ->latest("id");

        if ($status = $request->input("status")) {
            $status === "unsent"
                ? $query->whereNull("satusehat_status")
                : $query->where("satusehat_status", $status);
        }
        if ($search = $request->input("search")) {
            $query->where(function ($q) use ($search) {
                $q->where("record_number", "like", "%{$search}%")
                    ->orWhereHas("patient", fn ($p) => $p->where("name", "like", "%{$search}%"));
            });
        }

        $page = $query->paginate((int) $request->input("per_page", 15));

        return response()->json([
            "success" => true,
            "data" => collect($page->items())->map(fn (MedicalRecord $r) => [
                "id" => $r->id,
                "record_number" => $r->record_number,
                "visit_date" => $r->visit_date?->toDateString(),
                "completed_at" => $r->completed_at,
                "patient" => $r->patient ? ["id" => $r->patient->id, "name" => $r->patient->name, "medical_record_number" => $r->patient->medical_record_number] : null,
                "doctor" => $r->doctor ? ["id" => $r->doctor->id, "name" => $r->doctor->name] : null,
                "department" => $r->department ? ["id" => $r->department->id, "name" => $r->department->name] : null,
                "satusehat_status" => $r->satusehat_status,
                "satusehat_encounter_id" => $r->satusehat_encounter_id,
                "satusehat_error" => $r->satusehat_error,
                "satusehat_attempts" => $r->satusehat_attempts,
                "satusehat_sent_at" => $r->satusehat_sent_at,
                "resources" => $this->resourceCounts([
                    ...($r->satusehat_resource_ids ?? []),
                    ...$r->results->flatMap(fn ($res) => collect($res->satusehat_resource_ids ?? [])
                        ->mapWithKeys(fn ($id, $key) => ["{$key}:{$res->id}" => $id]))->all(),
                ]),
                "warnings" => $r->satusehat_resource_ids["_warnings"] ?? [],
                "dispense" => $this->dispenseSummary($r),
                "results" => $this->resultsSummary($r),
            ])->values(),
            "meta" => [
                "current_page" => $page->currentPage(),
                "last_page" => $page->lastPage(),
                "total" => $page->total(),
            ],
            "summary" => $this->summary(),
        ]);
    }

    /** Kirim (ulang) satu kunjungan sekarang juga dan kembalikan hasilnya. */
    public function send(MedicalRecord $medicalRecord): JsonResponse
    {
        if ($error = $this->cannotSend($medicalRecord)) {
            return response()->json(["success" => false, "message" => $error], 422);
        }

        $this->markPending($medicalRecord);
        $record = (new EncounterSender())->send($medicalRecord->id) ?? $medicalRecord->fresh();

        $sent = $record->satusehat_status === MedicalRecord::SS_SENT;

        return response()->json([
            "success" => $sent,
            "message" => $sent
                ? "Kunjungan {$record->record_number} terkirim ke SATUSEHAT."
                : ($record->satusehat_error ?: "Kunjungan sedang dikirim, coba muat ulang sebentar lagi."),
            "data" => $record->only([
                "id", "satusehat_status", "satusehat_encounter_id", "satusehat_error", "satusehat_attempts", "satusehat_sent_at",
            ]),
        ], $sent ? 200 : 422);
    }

    /** Tampilkan kunjungan sebagaimana tersimpan di server SATUSEHAT. */
    public function remote(MedicalRecord $medicalRecord): JsonResponse
    {
        if (!$medicalRecord->satusehat_encounter_id) {
            return response()->json([
                "success" => false,
                "message" => "Kunjungan ini belum terkirim ke SATUSEHAT.",
            ], 422);
        }

        try {
            $service = new SatuSehatService(new SatuSehatClient(SatuSehatSetting::current()));
            $data = $service->fetchEncounter($medicalRecord->satusehat_encounter_id, $medicalRecord);
        } catch (SatuSehatException $e) {
            return response()->json(["success" => false, "message" => $e->getMessage()], 422);
        }

        return response()->json(["success" => true, "message" => "OK", "data" => $data]);
    }

    /**
     * Kirim sekelompok kunjungan yang belum terkirim / gagal (maks. 10 per panggilan).
     * Panggil berulang selama "remaining" > 0.
     */
    public function sendBatch(Request $request): JsonResponse
    {
        $setting = SatuSehatSetting::current();
        if (!$setting->is_enabled || !$setting->hasCredentials()) {
            return response()->json([
                "success" => false,
                "message" => "Aktifkan integrasi SATUSEHAT dan lengkapi kredensial terlebih dahulu.",
            ], 422);
        }

        $afterId = (int) $request->input("after_id", 0);
        $candidates = fn () => MedicalRecord::query()
            ->where("status", "completed")
            ->where(fn ($q) => $q->whereNull("satusehat_status")
                ->orWhereIn("satusehat_status", [MedicalRecord::SS_PENDING, MedicalRecord::SS_FAILED]));

        $batch = $candidates()->where("id", ">", $afterId)->orderBy("id")->limit(self::BATCH)->get();

        $sender = new EncounterSender();
        $sent = 0;
        $failed = 0;
        foreach ($batch as $record) {
            $this->markPending($record);
            $result = $sender->send($record->id);
            $result?->satusehat_status === MedicalRecord::SS_SENT ? $sent++ : $failed++;
        }

        $lastId = $batch->last()?->id ?? $afterId;

        return response()->json([
            "success" => true,
            "message" => "{$sent} terkirim, {$failed} gagal.",
            "data" => [
                "sent" => $sent,
                "failed" => $failed,
                "last_id" => $lastId,
                "remaining" => $candidates()->where("id", ">", $lastId)->count(),
            ],
        ]);
    }

    /** Kirim ulang penyerahan obat (MedicationDispense) resep-resep kunjungan ini. */
    public function sendDispense(MedicalRecord $medicalRecord): JsonResponse
    {
        if ($medicalRecord->satusehat_status !== MedicalRecord::SS_SENT) {
            return response()->json(["success" => false, "message" => "Kirim kunjungannya ke SATUSEHAT terlebih dahulu."], 422);
        }

        $sender = new DispenseSender();
        $results = $medicalRecord->prescriptions()
            ->where("status", "completed")
            ->where(fn ($q) => $q->whereNull("satusehat_status")->orWhere("satusehat_status", "!=", MedicalRecord::SS_SENT))
            ->get()
            ->map(function (Prescription $p) use ($sender) {
                $p->forceFill(["satusehat_status" => MedicalRecord::SS_PENDING, "satusehat_attempts" => 0])->saveQuietly();
                return $sender->send($p->id);
            })
            ->filter();

        if ($results->isEmpty()) {
            return response()->json(["success" => false, "message" => "Tidak ada penyerahan obat yang perlu dikirim."], 422);
        }
        $failed = $results->where("satusehat_status", "!=", MedicalRecord::SS_SENT);

        return response()->json([
            "success" => $failed->isEmpty(),
            "message" => $failed->isEmpty()
                ? "Penyerahan obat terkirim ke SATUSEHAT."
                : ($failed->first()->satusehat_error ?: "Sebagian penyerahan obat gagal dikirim."),
        ], $failed->isEmpty() ? 200 : 422);
    }

    /** Jumlah resource yang tersimpan di SATUSEHAT per jenis. */
    private function resourceCounts(array $ids): array
    {
        $labels = [
            "encounter" => "Encounter", "condition" => "Condition", "observation" => "Observation",
            "procedure" => "Procedure", "medication_request" => "MedicationRequest",
            "service_request" => "ServiceRequest", "specimen" => "Specimen", "diagnostic_report" => "DiagnosticReport",
        ];
        $counts = [];
        foreach (array_keys($ids) as $key) {
            $type = explode(":", $key)[0];
            if (isset($labels[$type])) {
                $counts[$labels[$type]] = ($counts[$labels[$type]] ?? 0) + 1;
            }
        }
        return $counts;
    }

    /** Status penyerahan obat: hanya resep yang sudah "Selesai" di farmasi. */
    private function dispenseSummary(MedicalRecord $record): ?array
    {
        $done = $record->prescriptions->where("status", "completed");
        if ($done->isEmpty()) {
            return null;
        }
        $failed = $done->firstWhere("satusehat_status", MedicalRecord::SS_FAILED);
        return [
            "total" => $done->count(),
            "sent" => $done->where("satusehat_status", MedicalRecord::SS_SENT)->count(),
            "failed" => $done->where("satusehat_status", MedicalRecord::SS_FAILED)->count(),
            "error" => $failed?->satusehat_error,
        ];
    }

    /** Status hasil penunjang yang punya kode LOINC (yang bisa dikirim). */
    private function resultsSummary(MedicalRecord $record): ?array
    {
        $results = $record->results->filter(fn ($r) => filled($r->loinc_code));
        if ($results->isEmpty()) {
            return null;
        }
        $failed = $results->firstWhere("satusehat_status", MedicalRecord::SS_FAILED);
        return [
            "total" => $results->count(),
            "sent" => $results->where("satusehat_status", MedicalRecord::SS_SENT)->count(),
            "failed" => $results->where("satusehat_status", MedicalRecord::SS_FAILED)->count(),
            "error" => $failed?->satusehat_error,
        ];
    }

    /** Kirim (ulang) hasil lab/radiologi kunjungan yang belum terkirim. */
    public function sendResults(MedicalRecord $medicalRecord): JsonResponse
    {
        if ($medicalRecord->satusehat_status !== MedicalRecord::SS_SENT) {
            return response()->json(["success" => false, "message" => "Kirim kunjungannya ke SATUSEHAT terlebih dahulu."], 422);
        }

        $sender = new ResultSender();
        $results = $medicalRecord->results()
            ->whereNotNull("loinc_code")
            ->where(fn ($q) => $q->whereNull("satusehat_status")->orWhere("satusehat_status", "!=", MedicalRecord::SS_SENT))
            ->get()
            ->map(function (MedicalRecordResult $r) use ($sender) {
                $r->forceFill(["satusehat_status" => MedicalRecord::SS_PENDING, "satusehat_attempts" => 0])->saveQuietly();
                return $sender->send($r->id);
            })
            ->filter();

        if ($results->isEmpty()) {
            return response()->json(["success" => false, "message" => "Tidak ada hasil pemeriksaan yang perlu dikirim."], 422);
        }
        $failed = $results->where("satusehat_status", "!=", MedicalRecord::SS_SENT);

        return response()->json([
            "success" => $failed->isEmpty(),
            "message" => $failed->isEmpty()
                ? "Hasil pemeriksaan terkirim ke SATUSEHAT."
                : ($failed->first()->satusehat_error ?: "Sebagian hasil pemeriksaan gagal dikirim."),
        ], $failed->isEmpty() ? 200 : 422);
    }

        private function cannotSend(MedicalRecord $record): ?string
    {
        if ($record->status !== "completed") {
            return "Hanya kunjungan yang sudah selesai yang bisa dikirim.";
        }
        if ($record->satusehat_status === MedicalRecord::SS_SENT) {
            return "Kunjungan ini sudah terkirim ke SATUSEHAT.";
        }
        if ($record->satusehat_status === MedicalRecord::SS_SENDING) {
            return "Kunjungan ini sedang dikirim.";
        }
        $setting = SatuSehatSetting::current();
        if (!$setting->is_enabled || !$setting->hasCredentials()) {
            return "Aktifkan integrasi SATUSEHAT dan lengkapi kredensial terlebih dahulu.";
        }
        return null;
    }

    /** Kirim manual: mulai lagi hitungan percobaan otomatis. */
    private function markPending(MedicalRecord $record): void
    {
        $record->forceFill([
            "satusehat_status" => MedicalRecord::SS_PENDING,
            "satusehat_queued_at" => now(),
            "satusehat_attempts" => 0,
        ])->saveQuietly();
    }

    private function summary(): array
    {
        $counts = MedicalRecord::query()
            ->where("status", "completed")
            ->selectRaw("COALESCE(satusehat_status, 'unsent') as s, COUNT(*) as n")
            ->groupBy("s")
            ->pluck("n", "s");

        return [
            "unsent" => (int) ($counts["unsent"] ?? 0),
            "pending" => (int) (($counts["pending"] ?? 0) + ($counts["sending"] ?? 0)),
            "sent" => (int) ($counts["sent"] ?? 0),
            "failed" => (int) ($counts["failed"] ?? 0),
        ];
    }
}
