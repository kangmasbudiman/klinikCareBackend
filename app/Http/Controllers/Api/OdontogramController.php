<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MedicalRecord;
use App\Models\OdontogramEntry;
use App\Models\Patient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Odontogram pasien: peta kondisi gigi terkini + riwayat tindakan per gigi. */
class OdontogramController extends Controller
{
    public function show(Patient $patient): JsonResponse
    {
        $entries = OdontogramEntry::with(["creator:id,name", "medicalRecord"])
            ->where("patient_id", $patient->id)
            ->orderBy("created_at")
            ->orderBy("id")
            ->get();

        return response()->json([
            "success" => true,
            "data" => [
                "state" => (object) OdontogramEntry::currentState($entries),
                "entries" => $entries->map(fn (OdontogramEntry $e) => [
                    "id" => $e->id,
                    "tooth" => $e->tooth,
                    "surfaces" => $e->surfaces,
                    "condition" => $e->condition,
                    "treatment" => $e->treatment,
                    "notes" => $e->notes,
                    "created_at" => $e->created_at,
                    "medical_record_id" => $e->medical_record_id,
                    "record_number" => $e->medicalRecord?->record_number,
                    "visit_date" => $e->medicalRecord?->visit_date?->toDateString(),
                    "record_status" => $e->medicalRecord?->status,
                    "created_by_name" => $e->creator?->name,
                ])->values(),
                "conditions" => OdontogramEntry::CONDITIONS,
            ],
        ]);
    }

    public function store(Request $request, MedicalRecord $medicalRecord): JsonResponse
    {
        if ($medicalRecord->status !== "in_progress") {
            return response()->json([
                "success" => false,
                "message" => "Odontogram hanya bisa diisi saat pemeriksaan berlangsung",
            ], 422);
        }

        $validated = $request->validate([
            "entries" => ["required", "array", "min:1", "max:64"],
            "entries.*.tooth" => ["required", "integer", Rule::in(OdontogramEntry::validTeeth())],
            "entries.*.surfaces" => ["nullable", "array"],
            "entries.*.surfaces.*" => ["string", Rule::in(OdontogramEntry::SURFACES)],
            "entries.*.condition" => ["required", "string", Rule::in(array_keys(OdontogramEntry::CONDITIONS))],
            "entries.*.treatment" => ["nullable", "string", "max:150"],
            "entries.*.notes" => ["nullable", "string", "max:500"],
        ]);

        foreach ($validated["entries"] as $i => $e) {
            $scope = OdontogramEntry::CONDITIONS[$e["condition"]]["scope"];
            if ($scope === "surface" && empty($e["surfaces"])) {
                return response()->json([
                    "success" => false,
                    "message" => "Pilih permukaan gigi untuk kondisi " . OdontogramEntry::CONDITIONS[$e["condition"]]["label"],
                    "errors" => ["entries.$i.surfaces" => ["Permukaan gigi wajib dipilih."]],
                ], 422);
            }
        }

        $created = DB::transaction(function () use ($validated, $medicalRecord) {
            return collect($validated["entries"])->map(function ($e) use ($medicalRecord) {
                $scope = OdontogramEntry::CONDITIONS[$e["condition"]]["scope"];
                $surfaces = $scope === "tooth" ? null : array_values(array_unique($e["surfaces"] ?? []));

                return OdontogramEntry::create([
                    "patient_id" => $medicalRecord->patient_id,
                    "medical_record_id" => $medicalRecord->id,
                    "tooth" => $e["tooth"],
                    "surfaces" => $surfaces ?: null,
                    "condition" => $e["condition"],
                    "treatment" => $e["treatment"] ?? null,
                    "notes" => $e["notes"] ?? null,
                    "created_by" => auth()->id(),
                ]);
            });
        });

        return response()->json([
            "success" => true,
            "message" => "Odontogram disimpan",
            "data" => $created,
        ], 201);
    }

    /** Hapus catatan yang salah input — hanya selama pemeriksaannya belum selesai. */
    public function destroy(OdontogramEntry $entry): JsonResponse
    {
        $record = $entry->medicalRecord;
        if (!$record || $record->status !== "in_progress") {
            return response()->json([
                "success" => false,
                "message" => "Catatan dari pemeriksaan yang sudah selesai tidak bisa dihapus",
            ], 422);
        }

        $entry->delete();

        return response()->json(["success" => true, "message" => "Catatan dihapus"]);
    }
}
