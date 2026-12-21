<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\Teleconsultation;
use App\Models\TeleconsultationMessage;
use App\Models\TelemedicineDoctor;
use App\Models\TelemedicineSetting;
use App\Services\TeleconsultationChat;
use App\Services\TelemedicineSlots;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Telemedisin dari sisi pasien (aplikasi mobile). Semua data dibatasi ke
 * pasien milik akun yang login; klien tidak pernah mengirim patient_id.
 */
class MeTelemedicineController extends Controller
{
    public function __construct(
        private TelemedicineSlots $slots,
        private TeleconsultationChat $chat,
    ) {}

    /** Dokter yang membuka telemedisin, beserta hari & jam praktiknya. */
    public function doctors(): JsonResponse
    {
        $doctors = TelemedicineDoctor::active()
            ->with(["doctor:id,name,role,is_active", "department:id,name"])
            ->get()
            ->filter(fn ($td) => $td->doctor && $td->doctor->is_active !== false)
            ->values();

        $schedules = DoctorSchedule::active()
            ->whereIn("doctor_id", $doctors->pluck("doctor_id"))
            ->orderBy("day_of_week")
            ->orderBy("start_time")
            ->get()
            ->groupBy("doctor_id");

        return response()->json([
            "success" => true,
            "data" => $doctors->map(fn ($td) => [
                ...$this->presentDoctor($td),
                "schedules" => ($schedules[$td->doctor_id] ?? collect())->map(fn ($s) => [
                    "day_of_week" => $s->day_of_week,
                    "day_label" => $s->day_label,
                    "start_time" => TelemedicineSlots::hm($s->start_time),
                    "end_time" => TelemedicineSlots::hm($s->end_time),
                ])->values(),
            ]),
            "meta" => [
                "payment_ready" => TelemedicineSetting::current()->isPaymentReady(),
                "max_days_ahead" => TelemedicineSlots::MAX_DAYS_AHEAD,
            ],
        ]);
    }

    public function slots(Request $request, int $doctor): JsonResponse
    {
        $validated = $request->validate(["date" => ["required", "date_format:Y-m-d"]]);
        $td = TelemedicineDoctor::active()->where("doctor_id", $doctor)->first();
        if (!$td) {
            return $this->notFound("Dokter tidak membuka telemedisin");
        }

        return response()->json([
            "success" => true,
            "data" => $this->slots->forDate($td, $validated["date"]),
        ]);
    }

    public function paymentInfo(): JsonResponse
    {
        $s = TelemedicineSetting::current();

        return response()->json([
            "success" => true,
            "data" => [
                "ready" => $s->isPaymentReady(),
                "bank_name" => $s->bank_name,
                "account_number" => $s->account_number,
                "account_name" => $s->account_name,
                "payment_window_minutes" => $s->payment_window_minutes,
                "payment_instructions" => $s->payment_instructions,
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $patient = $this->currentPatient($request);
        if ($patient instanceof JsonResponse) {
            return $patient;
        }
        $this->expireOverdue($patient);

        $query = Teleconsultation::with(["doctor:id,name", "department:id,name"])
            ->where("patient_id", $patient->id);

        // active = belum selesai/batal; history = sudah selesai/batal/kedaluwarsa
        if ($request->query("scope") === "active") {
            $query->whereIn("status", Teleconsultation::HOLDS_SLOT);
        } elseif ($request->query("scope") === "history") {
            $query->whereNotIn("status", Teleconsultation::HOLDS_SLOT);
        }

        $page = $query->orderByDesc("scheduled_at")->paginate(min(max((int) $request->get("per_page", 10), 1), 50));

        return response()->json([
            "success" => true,
            "data" => $page->items(),
            "meta" => [
                "current_page" => $page->currentPage(),
                "last_page" => $page->lastPage(),
                "per_page" => $page->perPage(),
                "total" => $page->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $patient = $this->currentPatient($request);
        if ($patient instanceof JsonResponse) {
            return $patient;
        }

        $validated = $request->validate([
            "doctor_id" => ["required", "integer"],
            "scheduled_at" => ["required", "date_format:Y-m-d H:i:s,Y-m-d H:i"],
            "complaint" => ["required", "string", "min:5", "max:2000"],
        ]);

        $settings = TelemedicineSetting::current();
        if (!$settings->isPaymentReady()) {
            throw ValidationException::withMessages([
                "doctor_id" => ["Klinik belum membuka pembayaran telemedisin. Silakan hubungi klinik."],
            ]);
        }

        $td = TelemedicineDoctor::active()->where("doctor_id", $validated["doctor_id"])->first();
        if (!$td) {
            throw ValidationException::withMessages(["doctor_id" => ["Dokter tidak membuka telemedisin."]]);
        }

        $start = Carbon::parse($validated["scheduled_at"])->seconds(0);

        // Satu pasien hanya boleh punya satu konsultasi yang belum dibayar
        $unpaid = Teleconsultation::where("patient_id", $patient->id)
            ->whereIn("status", Teleconsultation::AWAITING_PROOF)
            ->get()
            ->reject(fn ($c) => $c->expireIfOverdue());
        if ($unpaid->isNotEmpty()) {
            throw ValidationException::withMessages([
                "doctor_id" => ["Selesaikan atau batalkan dulu pembayaran konsultasi {$unpaid->first()->consult_number}."],
            ]);
        }

        $consultation = DB::transaction(function () use ($td, $start, $patient, $validated, $settings) {
            // Kunci baris dokter agar dua pasien tidak memesan slot yang sama
            TelemedicineDoctor::whereKey($td->id)->lockForUpdate()->first();

            if (!$this->slots->isBookable($td, $start)) {
                throw ValidationException::withMessages([
                    "scheduled_at" => ["Jadwal ini sudah tidak tersedia. Silakan pilih jam lain."],
                ]);
            }

            return Teleconsultation::create([
                "patient_id" => $patient->id,
                "doctor_id" => $td->doctor_id,
                "department_id" => $td->department_id,
                "scheduled_at" => $start,
                "duration_minutes" => $td->duration_minutes,
                "fee" => $td->fee,
                "complaint" => trim($validated["complaint"]),
                "status" => Teleconsultation::PENDING_PAYMENT,
                "payment_due_at" => now()->addMinutes($settings->payment_window_minutes),
            ]);
        });

        return response()->json([
            "success" => true,
            "message" => "Konsultasi dibuat. Silakan transfer dan unggah bukti pembayaran.",
            "data" => $this->detail($consultation),
        ], 201);
    }

    public function show(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->own($request, $teleconsultation);
        if ($c instanceof JsonResponse) {
            return $c;
        }
        $c->expireIfOverdue();

        return response()->json(["success" => true, "data" => $this->detail($c)]);
    }

    public function submitProof(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->own($request, $teleconsultation);
        if ($c instanceof JsonResponse) {
            return $c;
        }
        if ($c->expireIfOverdue()) {
            throw ValidationException::withMessages(["proof" => ["Batas waktu pembayaran sudah lewat. Silakan pesan jadwal baru."]]);
        }
        if (!in_array($c->status, Teleconsultation::AWAITING_PROOF, true)) {
            throw ValidationException::withMessages(["proof" => ["Konsultasi ini tidak sedang menunggu pembayaran."]]);
        }

        $validated = $request->validate([
            "proof" => ["required", "file", "mimes:jpg,jpeg,png,webp,pdf", "max:5120"],
            "payer_name" => ["required", "string", "max:120"],
            "payer_bank" => ["required", "string", "max:60"],
            "transfer_date" => ["required", "date", "before_or_equal:today"],
        ]);

        if ($c->proof_path) {
            Storage::disk("local")->delete($c->proof_path);
        }
        $path = $request->file("proof")->store("teleconsultation-proofs/{$c->clinic_id}", "local");

        $c->update([
            "proof_path" => $path,
            "payer_name" => $validated["payer_name"],
            "payer_bank" => $validated["payer_bank"],
            "transfer_date" => $validated["transfer_date"],
            "submitted_at" => now(),
            "status" => Teleconsultation::AWAITING_CONFIRMATION,
            "payment_note" => null,
        ]);

        return response()->json([
            "success" => true,
            "message" => "Bukti pembayaran terkirim. Klinik akan mengonfirmasi secepatnya.",
            "data" => $this->detail($c),
        ]);
    }

    public function cancel(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->own($request, $teleconsultation);
        if ($c instanceof JsonResponse) {
            return $c;
        }

        // Pasien hanya boleh membatalkan sebelum membayar; setelah transfer,
        // pembatalan & pengembalian dana diurus klinik.
        if (!in_array($c->status, Teleconsultation::AWAITING_PROOF, true)) {
            throw ValidationException::withMessages([
                "status" => ["Konsultasi yang sudah dibayar hanya bisa dibatalkan oleh klinik. Silakan hubungi klinik."],
            ]);
        }

        $c->update([
            "status" => Teleconsultation::CANCELLED,
            "cancel_reason" => $request->input("reason") ?: "Dibatalkan pasien",
            "cancelled_by" => $request->user()->id,
        ]);

        return response()->json(["success" => true, "data" => $this->detail($c)]);
    }

    public function messages(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->own($request, $teleconsultation);

        return $c instanceof JsonResponse ? $c : $this->chat->list($request, $c, TeleconsultationMessage::FROM_PATIENT);
    }

    public function sendMessage(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->own($request, $teleconsultation);

        return $c instanceof JsonResponse
            ? $c
            : $this->chat->send($request, $c, $request->user(), TeleconsultationMessage::FROM_PATIENT);
    }

    public function attachment(Request $request, Teleconsultation $teleconsultation, TeleconsultationMessage $message)
    {
        $c = $this->own($request, $teleconsultation);

        return $c instanceof JsonResponse ? $c : $this->chat->attachment($c, $message);
    }

    public function video(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->own($request, $teleconsultation);
        if ($c instanceof JsonResponse) {
            return $c;
        }
        if (!$c->videoIsOpen()) {
            return response()->json([
                "success" => false,
                "message" => "Ruang video dibuka " . Teleconsultation::VIDEO_OPEN_BEFORE_MINUTES .
                    " menit sebelum jadwal, setelah pembayaran dikonfirmasi.",
            ], 409);
        }

        return response()->json([
            "success" => true,
            "data" => $c->videoPayload($c->patient->name),
        ]);
    }

    // ---------- helper ----------

    private function detail(Teleconsultation $c): array
    {
        $c->loadMissing(["doctor:id,name", "department:id,name", "medicalRecord"]);
        $settings = TelemedicineSetting::current();

        // Rekam medis & invoice lengkap tidak dikirim ke pasien (berisi kolom
        // internal SATUSEHAT/BPJS); pasien cukup menerima doctor_notes.
        $base = collect($c->toArray())->except(["medical_record", "invoice", "payment_confirmed_by", "cancelled_by"])->all();

        return [
            ...$base,
            "unread_count" => $c->messages()
                ->whereNull("read_at")
                ->where("sender_type", "!=", TeleconsultationMessage::FROM_PATIENT)
                ->count(),
            "payment" => in_array($c->status, Teleconsultation::AWAITING_PROOF, true) ? [
                "bank_name" => $settings->bank_name,
                "account_number" => $settings->account_number,
                "account_name" => $settings->account_name,
                "amount" => $c->fee,
                "due_at" => $c->payment_due_at?->toISOString(),
                "instructions" => $settings->payment_instructions,
            ] : null,
            // Ringkasan dokter hanya setelah selesai
            "doctor_notes" => $c->status === Teleconsultation::COMPLETED && $c->medicalRecord ? [
                "diagnosis" => $c->medicalRecord->diagnosis,
                "assessment" => $c->medicalRecord->soap_assessment,
                "plan" => $c->medicalRecord->soap_plan,
                "recommendations" => $c->medicalRecord->recommendations,
                "medical_record_id" => $c->medicalRecord->id,
            ] : null,
        ];
    }

    private function presentDoctor(TelemedicineDoctor $td): array
    {
        return [
            "doctor_id" => $td->doctor_id,
            "name" => $td->doctor->name,
            "department" => $td->department ? ["id" => $td->department->id, "name" => $td->department->name] : null,
            "fee" => $td->fee,
            "duration_minutes" => $td->duration_minutes,
            "bio" => $td->bio,
        ];
    }

    private function expireOverdue(Patient $patient): void
    {
        Teleconsultation::overdue()->where("patient_id", $patient->id)->update(["status" => Teleconsultation::EXPIRED]);
    }

    private function own(Request $request, Teleconsultation $c): Teleconsultation|JsonResponse
    {
        $patient = $this->currentPatient($request);
        if ($patient instanceof JsonResponse) {
            return $patient;
        }

        // Sama dengan data tidak ada, agar id milik orang lain tidak bisa ditebak
        return $c->patient_id === $patient->id ? $c : $this->notFound("Konsultasi tidak ditemukan");
    }

    private function currentPatient(Request $request): Patient|JsonResponse
    {
        $patient = $request->user()->patient;
        if (!$patient) {
            return response()->json([
                "success" => false,
                "message" => "Akun ini belum terhubung dengan data pasien. Silakan aktivasi akun atau hubungi klinik.",
            ], 409);
        }

        return $patient;
    }

    private function notFound(string $message): JsonResponse
    {
        return response()->json(["success" => false, "message" => $message], 404);
    }
}
