<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MedicalResume;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Resume medis milik pasien yang login (aplikasi pasien). */
class MeResumeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $resumes = MedicalResume::where("patient_id", $request->user()->patient?->id ?? 0)
            ->where("status", MedicalResume::STATUS_SIGNED)
            ->orderByDesc("signed_at")
            ->limit(100)
            ->get();

        return response()->json([
            "success" => true,
            "data" => $resumes->map(function (MedicalResume $r) {
                $visit = $r->data()["visit"] ?? [];
                return [
                    "id" => $r->id,
                    "resume_number" => $r->resume_number,
                    "type" => $r->type,
                    "visit_date" => $visit["date"] ?? null,
                    "unit" => $visit["unit"] ?? null,
                    "doctor_name" => $r->doctor_name,
                    "signed_at" => $r->signed_at?->toIso8601String(),
                ];
            }),
        ]);
    }

    /** Alamat PDF sementara, dibuka di peramban/penampil PDF ponsel. */
    public function link(Request $request, MedicalResume $resume): JsonResponse
    {
        // Jawaban sama dengan resume yang tidak ada, agar id tidak bisa ditebak
        abort_unless($resume->patient_id === $request->user()->patient?->id, 404, "Resume tidak ditemukan");

        return response()->json([
            "success" => true,
            "data" => ["url" => PublicResumeController::pdfUrl($resume->latestVersion())],
        ]);
    }
}
