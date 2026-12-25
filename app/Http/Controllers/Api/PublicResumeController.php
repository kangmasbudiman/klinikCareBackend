<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\MedicalResume;
use App\Models\MedicalResumeShare;
use App\Services\MedicalResumePdf;
use App\Support\CurrentClinic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

/**
 * Resume medis tanpa login: dibuka pasien lewat tautan + tanggal lahir, dan
 * pemeriksaan keaslian lewat QR (tanpa isi medis).
 */
class PublicResumeController extends Controller
{
    private const PDF_MINUTES = 15;

    public function open(Request $request): JsonResponse
    {
        $data = $request->validate([
            "token" => ["required", "string", "size:48"],
            "birth_date" => ["required", "date_format:Y-m-d"],
        ]);

        return CurrentClinic::run(null, function () use ($data) {
            $share = MedicalResumeShare::with("resume.patient")
                ->where("token_hash", hash("sha256", $data["token"]))->first();
            if (!$share || !$share->resume || !$share->isUsable()) {
                return response()->json([
                    "success" => false,
                    "code" => "link_invalid",
                    "message" => "Tautan sudah tidak berlaku. Minta tautan baru ke klinik.",
                ], 410);
            }

            $birthDate = $share->resume->patient?->birth_date?->toDateString();
            if ($birthDate !== $data["birth_date"]) {
                $share->increment("failed_attempts");
                $left = MedicalResumeShare::MAX_ATTEMPTS - $share->failed_attempts;
                return response()->json([
                    "success" => false,
                    "message" => $left > 0
                        ? "Tanggal lahir tidak cocok. Sisa percobaan: {$left}."
                        : "Tautan dikunci karena terlalu banyak percobaan. Minta tautan baru ke klinik.",
                ], 422);
            }

            $share->update(["failed_attempts" => 0, "opened_at" => $share->opened_at ?? now()]);
            $resume = $share->resume->latestVersion();
            $content = $resume->data();

            return response()->json(["success" => true, "data" => [
                "resume_number" => $resume->resume_number,
                "clinic_name" => $content["clinic"]["name"] ?? null,
                "patient_name" => $content["patient"]["name"] ?? null,
                "doctor_name" => $resume->doctor_name,
                "visit_date" => $content["visit"]["date"] ?? null,
                "pdf_url" => self::pdfUrl($resume),
            ]]);
        });
    }

    public function pdf(int $id, MedicalResumePdf $pdf): Response
    {
        $resume = CurrentClinic::run(null, fn () => MedicalResume::findOrFail($id));

        // Zona waktu klinik dipakai untuk jam tanda tangan
        return CurrentClinic::run(Clinic::find($resume->clinic_id), fn () => $pdf->response($resume->fresh()));
    }

    public function verify(string $token): JsonResponse
    {
        $resume = CurrentClinic::run(null, fn () => MedicalResume::where("verify_token", $token)->first());
        if (!$resume) {
            return response()->json(["success" => false, "message" => "Dokumen tidak ditemukan"], 404);
        }
        $content = $resume->data();

        return response()->json(["success" => true, "data" => [
            // valid | superseded (ada versi baru) | altered (isi tidak cocok lagi)
            "result" => !$resume->isIntact() ? "altered"
                : ($resume->status === MedicalResume::STATUS_SIGNED ? "valid" : "superseded"),
            "resume_number" => $resume->resume_number,
            "version" => $resume->version,
            "type" => $resume->type,
            "clinic_name" => $content["clinic"]["name"] ?? null,
            "doctor_name" => $resume->doctor_name,
            "sip_number" => $resume->sip_number,
            "signed_at" => $resume->signed_at?->toIso8601String(),
            "patient_initials" => $this->mask((string) ($content["patient"]["name"] ?? "")),
        ]]);
    }

    /** Alamat relatif bertanda tangan; klien menambahkan alamat servernya. */
    public static function pdfUrl(MedicalResume $resume): string
    {
        return URL::temporarySignedRoute(
            "public.resume.pdf",
            now()->addMinutes(self::PDF_MINUTES),
            ["id" => $resume->id],
            absolute: false,
        );
    }

    /** "Budi Santoso" → "B*** S***": cukup untuk mencocokkan kertas di tangan. */
    private function mask(string $name): string
    {
        return collect(preg_split("/\s+/", trim($name), -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)) . "***")
            ->implode(" ");
    }
}
