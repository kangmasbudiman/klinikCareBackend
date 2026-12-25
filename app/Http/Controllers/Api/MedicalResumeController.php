<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Admission;
use App\Models\DoctorSignature;
use App\Models\MedicalRecord;
use App\Models\MedicalResume;
use App\Models\MedicalResumeShare;
use App\Models\User;
use App\Notifications\MedicalResumeLink;
use App\Notifications\MedicalResumeReady;
use App\Services\MedicalResumeComposer;
use App\Services\MedicalResumePdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Resume medis: disusun otomatis dari kunjungan, dikunci dengan tanda tangan
 * dokter (PIN), lalu dikirim ke pasien lewat aplikasi, email, atau WhatsApp.
 */
class MedicalResumeController extends Controller
{
    public function __construct(private readonly MedicalResumeComposer $composer) {}

    /** Isi awal + status tanda tangan untuk satu kunjungan / rawat inap. */
    public function context(Request $request): JsonResponse
    {
        $source = $this->source($request);

        return $this->contextResponse($source, $request->user());
    }

    /** Tandatangani: isi disalin dan dikunci sebagai versi baru. */
    public function sign(Request $request): JsonResponse
    {
        $user = $request->user();
        $source = $this->source($request);
        $data = $request->validate([
            "pin" => ["required", "digits:6"],
            "anamnesis" => ["nullable", "string", "max:5000"],
            "findings" => ["nullable", "string", "max:5000"],
            "treatment" => ["nullable", "string", "max:5000"],
            "condition" => ["nullable", "string", "max:1000"],
            "advice" => ["nullable", "string", "max:5000"],
            "follow_up_date" => ["nullable", "date_format:Y-m-d"],
        ], ["pin.required" => "PIN wajib diisi", "pin.digits" => "PIN harus 6 angka"]);

        abort_unless($this->canSign($source, $user), 403, "Resume hanya bisa ditandatangani dokter yang menangani pasien ini.");
        $this->ensureFinished($source);
        $signature = $this->checkPin($user, $data["pin"]);

        $content = $this->composer($source);
        foreach (MedicalResumeComposer::EDITABLE as $field) {
            if (array_key_exists($field, $data)) {
                $content[$field] = trim((string) $data[$field]) ?: null;
            }
        }
        if (!$content["diagnoses"]) {
            throw ValidationException::withMessages(["diagnoses" => "Diagnosis belum diisi pada rekam medis."]);
        }

        $isRecord = $source instanceof MedicalRecord;
        $resume = DB::transaction(function () use ($source, $isRecord, $content, $signature, $user) {
            // Kunci sumbernya agar dua klik bersamaan tidak membuat dua versi sama
            $source->newQuery()->whereKey($source->id)->lockForUpdate()->first();
            $previous = $this->versions($source)->first();
            $this->versions($source)->update(["status" => MedicalResume::STATUS_SUPERSEDED]);

            $resume = new MedicalResume([
                "resume_number" => $previous?->resume_number ?? MedicalResume::generateNumber(),
                "version" => ($previous?->version ?? 0) + 1,
                "type" => $isRecord ? MedicalResume::TYPE_OUTPATIENT : MedicalResume::TYPE_INPATIENT,
                "status" => MedicalResume::STATUS_SIGNED,
                "medical_record_id" => $isRecord ? $source->id : null,
                "admission_id" => $isRecord ? null : $source->id,
                "patient_id" => $source->patient_id,
                "doctor_id" => $user->id,
                "content" => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                "signature_image" => $signature->image,
                "doctor_name" => $user->name,
                "sip_number" => $signature->sip_number,
                "verify_token" => Str::random(40),
                "signed_at" => now()->startOfSecond(),
            ]);
            $resume->clinic_id = $source->clinic_id;
            $resume->content_hash = $resume->computeHash();
            $resume->save();

            return $resume;
        });

        // Kabari aplikasi pasien; gagal mengirim tidak membatalkan tanda tangan
        try {
            $source->patient?->user?->notify(new MedicalResumeReady($resume->id, $user->name, $resume->version > 1));
        } catch (\Throwable $e) {
            report($e);
        }

        return $this->contextResponse($source, $user, "Resume medis ditandatangani", 201);
    }

    public function pdf(MedicalResume $resume, MedicalResumePdf $pdf): Response
    {
        return $pdf->response($resume);
    }

    /** Buat tautan untuk pasien; email dikirim server, WhatsApp dibuka di perangkat petugas. */
    public function share(Request $request, MedicalResume $resume): JsonResponse
    {
        $data = $request->validate([
            "channel" => ["required", "in:email,whatsapp,link"],
            "email" => ["required_if:channel,email", "nullable", "email", "max:255"],
            "phone" => ["required_if:channel,whatsapp", "nullable", "string", "max:25"],
        ], [
            "email.required_if" => "Email pasien wajib diisi",
            "phone.required_if" => "Nomor WhatsApp wajib diisi",
        ]);
        if ($resume->status !== MedicalResume::STATUS_SIGNED) {
            throw ValidationException::withMessages(["channel" => "Versi ini sudah diganti. Kirim versi terbaru."]);
        }

        $phone = null;
        if ($data["channel"] === "whatsapp") {
            $phone = preg_replace("/\D/", "", $data["phone"]);
            $phone = str_starts_with($phone, "0") ? "62" . substr($phone, 1) : $phone;
            if (strlen($phone) < 9 || strlen($phone) > 15) {
                throw ValidationException::withMessages(["phone" => "Nomor WhatsApp tidak valid"]);
            }
        }

        $token = Str::random(48);
        $url = MedicalResume::frontendUrl("/resume/{$token}");
        MedicalResumeShare::create([
            "medical_resume_id" => $resume->id,
            "channel" => $data["channel"],
            "recipient" => $data["channel"] === "email" ? $data["email"] : $phone,
            "token_hash" => hash("sha256", $token),
            "expires_at" => now()->addDays(MedicalResumeShare::VALID_DAYS),
            "created_by" => $request->user()->id,
        ]);

        $content = $resume->data();
        $patient = $content["patient"]["name"] ?? "Bapak/Ibu";
        $clinic = $content["clinic"]["name"] ?? "Klinik";
        if ($data["channel"] === "email") {
            Notification::route("mail", $data["email"])->notify(new MedicalResumeLink($patient, $clinic, $url));
        }

        $text = "Halo {$patient}, resume medis Anda dari {$clinic} sudah tersedia:\n{$url}\n\n" .
            "Masukkan tanggal lahir pasien untuk membukanya. Tautan berlaku " . MedicalResumeShare::VALID_DAYS . " hari.";

        return response()->json([
            "success" => true,
            "message" => $data["channel"] === "email" ? "Email sedang dikirim ke {$data['email']}" : "Tautan dibuat",
            "data" => [
                "url" => $url,
                "whatsapp_url" => $phone ? "https://wa.me/{$phone}?text=" . rawurlencode($text) : null,
                "shares" => $this->shares($resume),
            ],
        ], 201);
    }

    private function contextResponse(MedicalRecord|Admission $source, User $user, ?string $message = null, int $status = 200): JsonResponse
    {
        $versions = $this->versions($source)->get();
        $current = $versions->firstWhere("status", MedicalResume::STATUS_SIGNED);
        $patient = $source->patient;

        return response()->json([
            "success" => true,
            "message" => $message,
            "data" => [
                "draft" => $this->composer($source),
                "finished" => $this->isFinished($source),
                "resume" => $current,
                // Isi terkunci, dipakai sebagai isi awal bila dokter membuat koreksi
                "signed_content" => $current?->data(),
                "versions" => $versions->map->only(["id", "version", "status", "doctor_name", "signed_at"])->values(),
                "shares" => $current ? $this->shares($current) : [],
                "can_sign" => $this->canSign($source, $user),
                "signer_name" => $source->doctor?->name,
                "signature" => DoctorSignatureController::present($user->id),
                "patient" => [
                    "email" => $patient?->email ?: $patient?->user?->email,
                    "phone" => $patient?->phone,
                    "has_app_account" => (bool) $patient?->user_id,
                ],
            ],
        ], $status);
    }

    private function source(Request $request): MedicalRecord|Admission
    {
        $data = $request->validate([
            "medical_record_id" => ["required_without:admission_id", "integer"],
            "admission_id" => ["required_without:medical_record_id", "integer"],
        ]);

        return isset($data["medical_record_id"])
            ? MedicalRecord::findOrFail($data["medical_record_id"])
            : Admission::findOrFail($data["admission_id"]);
    }

    private function composer(MedicalRecord|Admission $source): array
    {
        return $source instanceof MedicalRecord
            ? $this->composer->forRecord($source)
            : $this->composer->forAdmission($source);
    }

    private function versions(MedicalRecord|Admission $source)
    {
        return MedicalResume::where($source instanceof MedicalRecord ? "medical_record_id" : "admission_id", $source->id)
            ->orderByDesc("version");
    }

    private function shares(MedicalResume $resume)
    {
        return $resume->shares()->limit(10)->get()
            ->map->only(["id", "channel", "recipient", "created_at", "expires_at", "opened_at"])->values();
    }

    private function isFinished(MedicalRecord|Admission $source): bool
    {
        return $source->status === ($source instanceof MedicalRecord ? "completed" : Admission::STATUS_DISCHARGED);
    }

    private function ensureFinished(MedicalRecord|Admission $source): void
    {
        if (!$this->isFinished($source)) {
            throw ValidationException::withMessages([
                "status" => $source instanceof MedicalRecord
                    ? "Selesaikan pemeriksaan sebelum menandatangani resume."
                    : "Pulangkan pasien sebelum menandatangani resume.",
            ]);
        }
    }

    /** Hanya dokter yang menangani; bila belum tercatat, dokter mana pun di klinik. */
    private function canSign(MedicalRecord|Admission $source, User $user): bool
    {
        return $source->doctor_id ? $source->doctor_id === $user->id : $user->isDoctor();
    }

    private function checkPin(User $user, string $pin): DoctorSignature
    {
        $signature = DoctorSignature::where("user_id", $user->id)->first();
        if (!$signature) {
            throw ValidationException::withMessages(["signature" => "Atur tanda tangan Anda terlebih dahulu."]);
        }
        $key = DoctorSignatureController::pinKey($user->id);
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(["pin" => "PIN salah 5 kali. Coba lagi dalam 15 menit atau atur ulang PIN."]);
        }
        if (!Hash::check($pin, $signature->pin)) {
            RateLimiter::hit($key, 900);
            throw ValidationException::withMessages(["pin" => "PIN salah"]);
        }
        RateLimiter::clear($key);

        return $signature;
    }
}
