<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordResult;
use App\Models\Service;
use App\Services\SatuSehat\ResultSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Hasil pemeriksaan penunjang (laboratorium/radiologi) pada kunjungan.
 * Hasil terkirim ke SATUSEHAT setelah kunjungannya terkirim.
 */
class MedicalRecordResultController extends Controller
{
    /** Layanan lab/radiologi pada kunjungan beserta hasilnya (bila sudah diisi). */
    public function index(MedicalRecord $medicalRecord): JsonResponse
    {
        return response()->json(["success" => true, "data" => $this->rows($medicalRecord)]);
    }

    public function upsert(Request $request, MedicalRecord $medicalRecord, Service $service): JsonResponse
    {
        if (!in_array($service->category, MedicalRecordResult::CATEGORIES, true)) {
            return response()->json(["success" => false, "message" => "Hasil hanya untuk layanan laboratorium atau radiologi."], 422);
        }
        $result = $medicalRecord->results()->where("service_id", $service->id)->first();
        $onRecord = $medicalRecord->services()->where("service_id", $service->id)->exists();
        if (!$onRecord && !$result) {
            return response()->json(["success" => false, "message" => "Layanan ini tidak ada di kunjungan."], 422);
        }
        if ($result?->satusehat_status === MedicalRecord::SS_SENT) {
            return response()->json(["success" => false, "message" => "Hasil sudah terkirim ke SATUSEHAT dan tidak bisa diubah."], 422);
        }

        $validated = $request->validate([
            "value" => ["nullable", "string", "max:255", "required_without:conclusion"],
            "unit" => ["nullable", "string", "max:30"],
            "reference_range" => ["nullable", "string", "max:100"],
            "interpretation" => ["nullable", Rule::in(array_keys(MedicalRecordResult::INTERPRETATIONS))],
            "conclusion" => ["nullable", "string", "max:5000", "required_without:value"],
            "observed_at" => ["nullable", "date", "before_or_equal:now"],
        ], [
            "value.required_without" => "Isi hasil atau kesimpulan.",
            "conclusion.required_without" => "Isi hasil atau kesimpulan.",
        ]);

        $result ??= new MedicalRecordResult(["medical_record_id" => $medicalRecord->id, "service_id" => $service->id]);
        $result->fill([
            ...$validated,
            "category" => $service->category,
            "loinc_code" => $service->loinc_code,
            "loinc_display" => $service->loinc_display,
            "observed_at" => $validated["observed_at"] ?? $result->observed_at ?? now(),
            "performer_id" => $request->user()->id,
        ])->save();

        $message = "Hasil {$service->name} disimpan.";
        if (!$service->loinc_code) {
            $message .= " Layanan ini belum punya kode LOINC, jadi tidak dikirim ke SATUSEHAT.";
        } elseif ($medicalRecord->satusehat_status === MedicalRecord::SS_SENT) {
            try {
                ResultSender::queue($result->setRelation("medicalRecord", $medicalRecord), true);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            "success" => true,
            "message" => $message,
            "data" => $this->rows($medicalRecord->fresh()),
        ]);
    }

    public function destroy(MedicalRecord $medicalRecord, Service $service): JsonResponse
    {
        $result = $medicalRecord->results()->where("service_id", $service->id)->firstOrFail();
        if ($result->satusehat_status === MedicalRecord::SS_SENT) {
            return response()->json(["success" => false, "message" => "Hasil sudah terkirim ke SATUSEHAT dan tidak bisa dihapus."], 422);
        }
        $result->delete();

        return response()->json(["success" => true, "message" => "Hasil dihapus.", "data" => $this->rows($medicalRecord)]);
    }

    private function rows(MedicalRecord $record): array
    {
        $services = Service::whereIn("id", $record->services()->pluck("service_id")->filter())
            ->whereIn("category", MedicalRecordResult::CATEGORIES)
            ->get(["id", "name", "category", "loinc_code", "loinc_display"])
            ->keyBy("id");
        $results = $record->results()->with("performer:id,name")->get()->keyBy("service_id");

        // Hasil untuk layanan yang sudah dihapus dari kunjungan tetap ditampilkan
        $missing = $results->keys()->diff($services->keys());
        if ($missing->isNotEmpty()) {
            $services = $services->union(Service::whereIn("id", $missing)->get(["id", "name", "category", "loinc_code", "loinc_display"])->keyBy("id"));
        }

        return $services->values()->map(function (Service $s) use ($results) {
            $r = $results->get($s->id);
            return [
                "service_id" => $s->id,
                "service_name" => $s->name,
                "category" => $s->category,
                "loinc_code" => $r?->loinc_code ?? $s->loinc_code,
                "loinc_display" => $r?->loinc_display ?? $s->loinc_display,
                "result" => $r ? [
                    "id" => $r->id,
                    "value" => $r->value,
                    "unit" => $r->unit,
                    "reference_range" => $r->reference_range,
                    "interpretation" => $r->interpretation,
                    "conclusion" => $r->conclusion,
                    "observed_at" => $r->observed_at,
                    "performer" => $r->performer?->name,
                    "satusehat_status" => $r->satusehat_status,
                    "satusehat_error" => $r->satusehat_error,
                    "satusehat_sent_at" => $r->satusehat_sent_at,
                ] : null,
            ];
        })->all();
    }
}
