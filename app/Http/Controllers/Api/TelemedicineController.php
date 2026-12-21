<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\MedicalRecord;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\Teleconsultation;
use App\Models\TeleconsultationMessage;
use App\Models\TelemedicineDoctor;
use App\Models\TelemedicineSetting;
use App\Models\User;
use App\Notifications\TeleconsultationNotification;
use App\Services\TeleconsultationChat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Telemedisin dari sisi klinik (web): daftar konsultasi, konfirmasi
 * pembayaran (admin/kasir), sesi chat + video dan penyelesaian (dokter),
 * serta pengaturan rekening & dokter (admin klinik).
 *
 * Dokter hanya melihat konsultasi miliknya sendiri.
 */
class TelemedicineController extends Controller
{
    public function __construct(private TeleconsultationChat $chat) {}

    // =====================================================================
    // Konsultasi
    // =====================================================================

    public function index(Request $request): JsonResponse
    {
        $this->expireOverdue();
        $user = $request->user();

        $query = Teleconsultation::with([
            "patient",
            "doctor:id,name",
            "department:id,name",
        ])->withCount(["messages as unread_count" => fn ($q) => $q
            ->whereNull("read_at")
            ->where("sender_type", TeleconsultationMessage::FROM_PATIENT)]);

        if ($user->role === User::ROLE_DOKTER) {
            $query->where("doctor_id", $user->id);
        } elseif ($request->filled("doctor_id")) {
            $query->where("doctor_id", $request->integer("doctor_id"));
        }

        if ($request->filled("status")) {
            $query->whereIn("status", explode(",", $request->query("status")));
        }
        if ($request->filled("date")) {
            $query->whereDate("scheduled_at", $request->query("date"));
        }
        if ($request->filled("search")) {
            $term = "%" . $request->query("search") . "%";
            $query->where(fn ($q) => $q
                ->where("consult_number", "like", $term)
                ->orWhereHas("patient", fn ($p) => $p->where("name", "like", $term)
                    ->orWhere("medical_record_number", "like", $term)));
        }

        $sort = $request->query("sort") === "latest" ? "desc" : "asc";
        $page = $query->orderBy("scheduled_at", $sort)
            ->paginate(min(max((int) $request->get("per_page", 20), 1), 100));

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

    /** Jumlah per status untuk lencana menu & kartu ringkasan. */
    public function summary(Request $request): JsonResponse
    {
        $this->expireOverdue();
        $user = $request->user();
        $base = Teleconsultation::query()
            ->when($user->role === User::ROLE_DOKTER, fn ($q) => $q->where("doctor_id", $user->id));

        $counts = (clone $base)->selectRaw("status, count(*) as total")->groupBy("status")->pluck("total", "status");

        return response()->json([
            "success" => true,
            "data" => [
                "by_status" => (object) $counts->all(),
                "awaiting_confirmation" => (int) ($counts[Teleconsultation::AWAITING_CONFIRMATION] ?? 0),
                "today" => (clone $base)
                    ->whereDate("scheduled_at", today())
                    ->whereIn("status", [Teleconsultation::CONFIRMED, Teleconsultation::IN_PROGRESS, Teleconsultation::COMPLETED])
                    ->count(),
                "in_progress" => (int) ($counts[Teleconsultation::IN_PROGRESS] ?? 0),
                "upcoming" => (clone $base)
                    ->where("status", Teleconsultation::CONFIRMED)
                    ->where("scheduled_at", ">=", now()->subHour())
                    ->count(),
                "unread_messages" => TeleconsultationMessage::whereNull("read_at")
                    ->where("sender_type", TeleconsultationMessage::FROM_PATIENT)
                    ->whereIn("teleconsultation_id", (clone $base)->whereIn("status", [
                        Teleconsultation::CONFIRMED,
                        Teleconsultation::IN_PROGRESS,
                    ])->select("id"))
                    ->count(),
            ],
        ]);
    }

    public function show(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->visible($request, $teleconsultation);
        if ($c instanceof JsonResponse) {
            return $c;
        }
        $c->expireIfOverdue();

        return response()->json(["success" => true, "data" => $this->detail($c)]);
    }

    public function proof(Request $request, Teleconsultation $teleconsultation)
    {
        $c = $this->visible($request, $teleconsultation);
        if ($c instanceof JsonResponse) {
            return $c;
        }
        if (!$c->proof_path || !Storage::disk("local")->exists($c->proof_path)) {
            return response()->json(["success" => false, "message" => "Bukti pembayaran belum diunggah"], 404);
        }

        return Storage::disk("local")->response($c->proof_path);
    }

    public function confirmPayment(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->visible($request, $teleconsultation);
        if ($c instanceof JsonResponse) {
            return $c;
        }
        if ($c->status !== Teleconsultation::AWAITING_CONFIRMATION) {
            throw ValidationException::withMessages(["status" => ["Konsultasi ini tidak sedang menunggu konfirmasi pembayaran."]]);
        }

        DB::transaction(function () use ($c, $request) {
            // Pembayaran tercatat sebagai transaksi lunas agar masuk laporan pendapatan
            $invoice = Invoice::create([
                "invoice_number" => Invoice::generateInvoiceNumber(),
                "patient_id" => $c->patient_id,
                "subtotal" => $c->fee,
                "total_amount" => $c->fee,
                "paid_amount" => $c->fee,
                "change_amount" => 0,
                "payment_method" => "transfer",
                "payment_status" => "paid",
                "payment_date" => now(),
                "notes" => "Telemedisin {$c->consult_number}" .
                    ($c->payer_name ? " · transfer a.n. {$c->payer_name} ({$c->payer_bank})" : ""),
                "cashier_id" => $request->user()->id,
            ]);
            InvoiceItem::create([
                "invoice_id" => $invoice->id,
                "item_type" => "service",
                "item_name" => "Konsultasi telemedisin" . ($c->doctor ? " - {$c->doctor->name}" : ""),
                "quantity" => 1,
                "unit_price" => $c->fee,
                "total_price" => $c->fee,
            ]);

            $c->update([
                "status" => Teleconsultation::CONFIRMED,
                "payment_confirmed_by" => $request->user()->id,
                "payment_confirmed_at" => now(),
                "payment_note" => $request->input("note"),
                "invoice_id" => $invoice->id,
            ]);
        });

        $this->chat->systemMessage($c, "Pembayaran dikonfirmasi. Konsultasi terjadwal " .
            $c->scheduled_at->format("d/m/Y H:i") . ". Anda bisa mengirim pesan ke dokter dari sekarang.");
        $c->patient?->user?->notify(new TeleconsultationNotification($c, TeleconsultationNotification::PAYMENT_CONFIRMED));

        return response()->json(["success" => true, "message" => "Pembayaran dikonfirmasi", "data" => $this->detail($c->fresh())]);
    }

    public function rejectPayment(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->visible($request, $teleconsultation);
        if ($c instanceof JsonResponse) {
            return $c;
        }
        $validated = $request->validate(["reason" => ["required", "string", "max:500"]]);

        if ($c->status !== Teleconsultation::AWAITING_CONFIRMATION) {
            throw ValidationException::withMessages(["status" => ["Konsultasi ini tidak sedang menunggu konfirmasi pembayaran."]]);
        }

        $window = TelemedicineSetting::current()->payment_window_minutes;
        $c->update([
            "status" => Teleconsultation::REJECTED,
            "payment_note" => $validated["reason"],
            // Beri waktu lagi untuk upload ulang
            "payment_due_at" => now()->addMinutes($window),
        ]);

        $c->patient?->user?->notify(new TeleconsultationNotification(
            $c,
            TeleconsultationNotification::PAYMENT_REJECTED,
            $validated["reason"],
        ));

        return response()->json(["success" => true, "message" => "Bukti pembayaran ditolak", "data" => $this->detail($c->fresh())]);
    }

    public function start(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->visible($request, $teleconsultation);
        if ($c instanceof JsonResponse) {
            return $c;
        }
        if ($c->status === Teleconsultation::IN_PROGRESS) {
            return response()->json(["success" => true, "data" => $this->detail($c)]);
        }
        if ($c->status !== Teleconsultation::CONFIRMED) {
            throw ValidationException::withMessages(["status" => ["Konsultasi belum dibayar atau sudah tidak aktif."]]);
        }

        $c->update(["status" => Teleconsultation::IN_PROGRESS, "started_at" => now()]);
        $this->chat->systemMessage($c, "{$request->user()->name} memulai konsultasi.");
        $c->patient?->user?->notify(new TeleconsultationNotification($c, TeleconsultationNotification::STARTED));

        return response()->json(["success" => true, "data" => $this->detail($c->fresh())]);
    }

    /**
     * Dokter menutup sesi: catatan SOAP disimpan sebagai rekam medis
     * (kanal telemedisin), resep opsional langsung masuk ke farmasi.
     */
    public function complete(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->visible($request, $teleconsultation);
        if ($c instanceof JsonResponse) {
            return $c;
        }
        if (!in_array($c->status, [Teleconsultation::CONFIRMED, Teleconsultation::IN_PROGRESS], true)) {
            throw ValidationException::withMessages(["status" => ["Hanya konsultasi yang terjadwal/berlangsung yang bisa diselesaikan."]]);
        }

        $validated = $request->validate([
            "soap_subjective" => ["nullable", "string", "max:5000"],
            "soap_objective" => ["nullable", "string", "max:5000"],
            "soap_assessment" => ["required", "string", "max:5000"],
            "soap_plan" => ["nullable", "string", "max:5000"],
            "diagnosis" => ["nullable", "string", "max:500"],
            "recommendations" => ["nullable", "string", "max:5000"],
            "follow_up_date" => ["nullable", "date", "after_or_equal:today"],
            "prescription" => ["nullable", "array"],
            "prescription.notes" => ["nullable", "string"],
            "prescription.items" => ["nullable", "array"],
            ...PrescriptionItem::rules("prescription.items.*."),
        ]);

        $departmentId = $c->department_id
            ?? $c->doctor?->primaryDepartment()?->id
            ?? Department::query()->value("id");
        if (!$departmentId) {
            throw ValidationException::withMessages(["status" => ["Klinik belum punya poli. Tambahkan poli dulu di Master Data."]]);
        }

        $record = DB::transaction(function () use ($c, $validated, $departmentId) {
            $record = MedicalRecord::create([
                "record_number" => MedicalRecord::generateRecordNumber(),
                "queue_id" => null,
                "visit_channel" => "telemedicine",
                "patient_id" => $c->patient_id,
                "department_id" => $departmentId,
                "doctor_id" => $c->doctor_id,
                "visit_date" => ($c->started_at ?? now())->toDateString(),
                "chief_complaint" => $c->complaint,
                "soap_subjective" => $validated["soap_subjective"] ?? $c->complaint,
                "soap_objective" => $validated["soap_objective"] ?? null,
                "soap_assessment" => $validated["soap_assessment"],
                "soap_plan" => $validated["soap_plan"] ?? null,
                "diagnosis" => $validated["diagnosis"] ?? null,
                "recommendations" => $validated["recommendations"] ?? null,
                "follow_up_date" => $validated["follow_up_date"] ?? null,
                "treatment_notes" => "Konsultasi telemedisin {$c->consult_number}",
                "status" => "completed",
                "completed_at" => now(),
            ]);

            $items = $validated["prescription"]["items"] ?? [];
            if ($items) {
                $prescription = Prescription::create([
                    "medical_record_id" => $record->id,
                    "prescription_number" => Prescription::generatePrescriptionNumber(),
                    "notes" => $validated["prescription"]["notes"] ?? "Resep telemedisin {$c->consult_number}",
                    "status" => "pending",
                ]);
                foreach ($items as $item) {
                    PrescriptionItem::createFor($prescription, $item);
                }
            }

            if ($c->invoice_id) {
                Invoice::whereKey($c->invoice_id)->update(["medical_record_id" => $record->id]);
            }

            $c->update([
                "status" => Teleconsultation::COMPLETED,
                "started_at" => $c->started_at ?? now(),
                "ended_at" => now(),
                "medical_record_id" => $record->id,
            ]);

            return $record;
        });

        $this->chat->systemMessage($c, "Konsultasi selesai. Catatan dokter tersimpan di riwayat kunjungan.");
        $c->patient?->user?->notify(new TeleconsultationNotification($c, TeleconsultationNotification::COMPLETED));

        return response()->json([
            "success" => true,
            "message" => "Konsultasi selesai dan rekam medis tersimpan",
            "data" => [...$this->detail($c->fresh()), "medical_record_id" => $record->id],
        ]);
    }

    public function cancel(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->visible($request, $teleconsultation);
        if ($c instanceof JsonResponse) {
            return $c;
        }
        $validated = $request->validate(["reason" => ["required", "string", "max:500"]]);

        if (!in_array($c->status, Teleconsultation::HOLDS_SLOT, true)) {
            throw ValidationException::withMessages(["status" => ["Konsultasi ini sudah tidak aktif."]]);
        }

        $c->update([
            "status" => Teleconsultation::CANCELLED,
            "cancel_reason" => $validated["reason"],
            "cancelled_by" => $request->user()->id,
            "ended_at" => now(),
        ]);
        $this->chat->systemMessage($c, "Konsultasi dibatalkan klinik: {$validated["reason"]}");
        $c->patient?->user?->notify(new TeleconsultationNotification(
            $c,
            TeleconsultationNotification::CANCELLED,
            $validated["reason"],
        ));

        return response()->json(["success" => true, "data" => $this->detail($c->fresh())]);
    }

    public function messages(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->visible($request, $teleconsultation);

        return $c instanceof JsonResponse ? $c : $this->chat->list($request, $c, $this->senderType($request->user(), $c));
    }

    public function sendMessage(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->visible($request, $teleconsultation);

        return $c instanceof JsonResponse
            ? $c
            : $this->chat->send($request, $c, $request->user(), $this->senderType($request->user(), $c));
    }

    public function attachment(Request $request, Teleconsultation $teleconsultation, TeleconsultationMessage $message)
    {
        $c = $this->visible($request, $teleconsultation);

        return $c instanceof JsonResponse ? $c : $this->chat->attachment($c, $message);
    }

    public function video(Request $request, Teleconsultation $teleconsultation): JsonResponse
    {
        $c = $this->visible($request, $teleconsultation);
        if ($c instanceof JsonResponse) {
            return $c;
        }
        if (!$c->videoIsOpen()) {
            return response()->json([
                "success" => false,
                "message" => "Ruang video dibuka " . Teleconsultation::VIDEO_OPEN_BEFORE_MINUTES .
                    " menit sebelum jadwal untuk konsultasi yang sudah dibayar.",
            ], 409);
        }

        return response()->json(["success" => true, "data" => $c->videoPayload($request->user()->name)]);
    }

    // =====================================================================
    // Pengaturan (admin klinik)
    // =====================================================================

    public function settings(): JsonResponse
    {
        return response()->json(["success" => true, "data" => TelemedicineSetting::current()]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            "bank_name" => ["required", "string", "max:60"],
            "account_number" => ["required", "string", "max:40"],
            "account_name" => ["required", "string", "max:120"],
            "payment_window_minutes" => ["required", "integer", "min:15", "max:1440"],
            "payment_instructions" => ["nullable", "string", "max:500"],
        ]);

        $settings = TelemedicineSetting::current();
        $settings->update($validated);

        return response()->json(["success" => true, "message" => "Pengaturan telemedisin disimpan", "data" => $settings]);
    }

    /** Semua dokter klinik + konfigurasi telemedisinnya (bila ada). */
    public function doctors(): JsonResponse
    {
        $configs = TelemedicineDoctor::with("department:id,name")->get()->keyBy("doctor_id");

        $doctors = User::where("role", User::ROLE_DOKTER)
            ->where("is_active", true)
            ->orderBy("name")
            ->get(["id", "name", "email"]);

        return response()->json([
            "success" => true,
            "data" => $doctors->map(function ($d) use ($configs) {
                $cfg = $configs[$d->id] ?? null;

                return [
                    "doctor_id" => $d->id,
                    "name" => $d->name,
                    "email" => $d->email,
                    "configured" => $cfg !== null,
                    "is_active" => (bool) $cfg?->is_active,
                    "fee" => $cfg?->fee ?? 0,
                    "duration_minutes" => $cfg?->duration_minutes ?? 15,
                    "department" => $cfg?->department ? ["id" => $cfg->department->id, "name" => $cfg->department->name] : null,
                    "department_id" => $cfg?->department_id ?? $d->primaryDepartment()?->id,
                    "bio" => $cfg?->bio,
                ];
            }),
        ]);
    }

    public function updateDoctor(Request $request, int $doctor): JsonResponse
    {
        $user = User::where("role", User::ROLE_DOKTER)->find($doctor);
        if (!$user) {
            return response()->json(["success" => false, "message" => "Dokter tidak ditemukan"], 404);
        }

        $validated = $request->validate([
            "is_active" => ["required", "boolean"],
            "fee" => ["required", "integer", "min:0", "max:10000000"],
            "duration_minutes" => ["required", "integer", "in:10,15,20,30,45,60"],
            "department_id" => ["nullable", "integer", "exists:departments,id"],
            "bio" => ["nullable", "string", "max:500"],
        ]);
        if (isset($validated["department_id"]) && !Department::whereKey($validated["department_id"])->exists()) {
            throw ValidationException::withMessages(["department_id" => ["Poli tidak ditemukan."]]);
        }

        $cfg = TelemedicineDoctor::updateOrCreate(["doctor_id" => $user->id], $validated);

        return response()->json(["success" => true, "message" => "Pengaturan dokter disimpan", "data" => $cfg->load("department:id,name")]);
    }

    // =====================================================================
    // helper
    // =====================================================================

    private function detail(Teleconsultation $c): array
    {
        $c->loadMissing([
            "patient",
            "doctor:id,name",
            "department:id,name",
            "confirmer:id,name",
            "medicalRecord.prescriptions.items",
        ]);

        return [
            ...$c->toArray(),
            "payer_name" => $c->payer_name,
            "unread_count" => $c->messages()
                ->whereNull("read_at")
                ->where("sender_type", TeleconsultationMessage::FROM_PATIENT)
                ->count(),
        ];
    }

    private function senderType(User $user, Teleconsultation $c): string
    {
        return $user->id === $c->doctor_id ? TeleconsultationMessage::FROM_DOCTOR : TeleconsultationMessage::FROM_STAFF;
    }

    /** Dokter hanya boleh membuka konsultasi miliknya. */
    private function visible(Request $request, Teleconsultation $c): Teleconsultation|JsonResponse
    {
        $user = $request->user();
        if ($user->role === User::ROLE_DOKTER && $c->doctor_id !== $user->id) {
            return response()->json(["success" => false, "message" => "Konsultasi tidak ditemukan"], 404);
        }

        return $c;
    }

    private function expireOverdue(): void
    {
        Teleconsultation::overdue()->update(["status" => Teleconsultation::EXPIRED]);
    }
}
