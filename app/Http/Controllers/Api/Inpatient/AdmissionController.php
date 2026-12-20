<?php

namespace App\Http\Controllers\Api\Inpatient;

use App\Http\Controllers\Controller;
use App\Models\Admission;
use App\Models\AdmissionCharge;
use App\Models\InpatientBed;
use App\Models\Invoice;
use App\Models\Medicine;
use App\Models\Service;
use App\Services\StockService;
use App\Models\User;
use App\Support\CurrentClinic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Episode rawat inap: masuk, pindah kamar, catatan visite, biaya, dan
 * pulang (membuat tagihan untuk kasir).
 */
class AdmissionController extends Controller
{
    private const STOCK_REF = "admission_charge";

    public function index(Request $request): JsonResponse
    {
        $status = $request->input("status", Admission::STATUS_ACTIVE);

        $admissions = Admission::query()
            ->with(["patient", "doctor:id,name", "bed.room", "invoice:id,admission_id,invoice_number,payment_status,total_amount"])
            ->when($status !== "all", fn ($q) => $q->where("status", $status))
            ->when($request->filled("patient_id"), fn ($q) => $q->where("patient_id", $request->integer("patient_id")))
            ->when($request->filled("search"), function ($q) use ($request) {
                $term = "%" . $request->input("search") . "%";
                $q->where(fn ($w) => $w->where("admission_number", "like", $term)
                    ->orWhereHas("patient", fn ($p) => $p->where("name", "like", $term)
                        ->orWhere("medical_record_number", "like", $term)));
            })
            ->orderByDesc($status === Admission::STATUS_ACTIVE ? "admitted_at" : "updated_at")
            ->paginate($request->integer("per_page", 20));

        return response()->json(["success" => true, ...$admissions->toArray()]);
    }

    public function show(Admission $admission): JsonResponse
    {
        $admission->load([
            "patient", "doctor:id,name", "bed.room", "stays", "notes.author:id,name,role",
            "charges.user:id,name", "invoice",
        ]);

        return response()->json([
            "success" => true,
            "data" => [...$admission->toArray(), "billing" => $admission->billingSummary()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            "patient_id" => ["required", $this->inClinic("patients")],
            "doctor_id" => ["required", $this->inClinic("users")->where("role", User::ROLE_DOKTER)],
            "inpatient_bed_id" => ["required", $this->inClinic("inpatient_beds")],
            "medical_record_id" => ["nullable", $this->inClinic("medical_records")],
            "admission_diagnosis" => ["required", "string", "max:2000"],
            "admission_notes" => ["nullable", "string", "max:5000"],
            "admitted_at" => ["nullable", "date", "before_or_equal:now"],
        ], ["doctor_id.exists" => "Pilih dokter penanggung jawab (DPJP)."]);

        if (Admission::where("patient_id", $data["patient_id"])->where("status", Admission::STATUS_ACTIVE)->exists()) {
            throw ValidationException::withMessages(["patient_id" => "Pasien ini sedang dirawat inap."]);
        }

        $admission = DB::transaction(function () use ($data, $request) {
            $bed = $this->lockAvailableBed($data["inpatient_bed_id"]);
            $admittedAt = isset($data["admitted_at"]) ? \Illuminate\Support\Carbon::parse($data["admitted_at"]) : now();

            $admission = Admission::create([
                ...$data,
                "admission_number" => Admission::generateNumber(),
                "admitted_at" => $admittedAt,
                "status" => Admission::STATUS_ACTIVE,
                "created_by" => $request->user()->id,
            ]);
            $this->startStay($admission, $bed, $admittedAt);

            return $admission;
        });

        return response()->json([
            "success" => true,
            "message" => "Pasien masuk rawat inap ({$admission->admission_number})",
            "data" => $admission->load(["patient", "bed.room"]),
        ], 201);
    }

    /** Pindah kamar/bed. Bed lama menjadi "dibersihkan". */
    public function transfer(Request $request, Admission $admission): JsonResponse
    {
        $this->ensureActive($admission);
        $data = $request->validate(["inpatient_bed_id" => ["required", $this->inClinic("inpatient_beds")]]);
        if ((int) $data["inpatient_bed_id"] === (int) $admission->inpatient_bed_id) {
            throw ValidationException::withMessages(["inpatient_bed_id" => "Pasien sudah di bed ini."]);
        }

        DB::transaction(function () use ($admission, $data) {
            $bed = $this->lockAvailableBed($data["inpatient_bed_id"]);
            $now = now();
            $this->closeStay($admission, $now);
            $admission->update(["inpatient_bed_id" => $bed->id]);
            $this->startStay($admission, $bed, $now);
        });

        return response()->json(["success" => true, "message" => "Pasien dipindahkan", "data" => $admission->fresh(["bed.room"])]);
    }

    public function addNote(Request $request, Admission $admission): JsonResponse
    {
        $this->ensureActive($admission);
        $data = $request->validate([
            "noted_at" => ["nullable", "date", "before_or_equal:now"],
            "subjective" => ["nullable", "string", "max:5000"],
            "objective" => ["nullable", "string", "max:5000"],
            "assessment" => ["nullable", "string", "max:5000"],
            "plan" => ["nullable", "string", "max:5000"],
            "blood_pressure_systolic" => ["nullable", "integer", "between:40,300"],
            "blood_pressure_diastolic" => ["nullable", "integer", "between:20,200"],
            "heart_rate" => ["nullable", "integer", "between:20,250"],
            "respiratory_rate" => ["nullable", "integer", "between:4,80"],
            "temperature" => ["nullable", "numeric", "between:30,45"],
            "oxygen_saturation" => ["nullable", "integer", "between:40,100"],
        ]);
        if (!array_filter($data, fn ($v, $k) => $k !== "noted_at" && $v !== null && $v !== "", ARRAY_FILTER_USE_BOTH)) {
            throw ValidationException::withMessages(["subjective" => "Isi minimal satu bagian catatan."]);
        }

        $note = $admission->notes()->create([
            ...$data,
            "noted_at" => $data["noted_at"] ?? now(),
            "user_id" => $request->user()->id,
            "author_role" => $request->user()->role,
        ]);

        return response()->json(["success" => true, "message" => "Catatan disimpan", "data" => $note->load("author:id,name,role")], 201);
    }

    public function addCharge(Request $request, Admission $admission): JsonResponse
    {
        $this->ensureActive($admission);
        $data = $request->validate([
            "item_type" => ["required", Rule::in(AdmissionCharge::TYPES)],
            "service_id" => ["nullable", "required_if:item_type,service", $this->inClinic("services")],
            "medicine_id" => ["nullable", "required_if:item_type,medicine", $this->inClinic("medicines")],
            "item_name" => ["nullable", "required_if:item_type,other", "string", "max:255"],
            "quantity" => ["required", "integer", "min:1", "max:1000"],
            "unit_price" => ["nullable", "numeric", "min:0"],
            "notes" => ["nullable", "string", "max:1000"],
            "charged_at" => ["nullable", "date", "before_or_equal:now"],
        ]);

        $name = $data["item_name"] ?? null;
        $price = $data["unit_price"] ?? null;
        if ($data["item_type"] === "service") {
            $service = Service::findOrFail($data["service_id"]);
            $name ??= $service->name;
            $price ??= $service->total_price;
        } elseif ($data["item_type"] === "medicine") {
            $medicine = Medicine::findOrFail($data["medicine_id"]);
            $name ??= $medicine->name;
            $price ??= (float) $medicine->selling_price;
        }

        $charge = DB::transaction(function () use ($admission, $data, $name, $price, $request) {
            $charge = $admission->charges()->create([
                ...$data,
                "item_name" => $name,
                "unit_price" => $price ?? 0,
                "total_price" => ($price ?? 0) * $data["quantity"],
                "charged_at" => $data["charged_at"] ?? now(),
                "user_id" => $request->user()->id,
            ]);

            // Obat keluar dari stok farmasi (FEFO) bila modul farmasi dipakai.
            if ($charge->item_type === "medicine" && $this->tracksStock()) {
                StockService::dispense(
                    Medicine::findOrFail($charge->medicine_id),
                    (int) $charge->quantity,
                    self::STOCK_REF,
                    $charge->id,
                    $request->user()->id,
                    "Rawat inap {$admission->admission_number}",
                );
            }

            return $charge;
        });

        return response()->json(["success" => true, "message" => "Biaya ditambahkan", "data" => $charge->load("user:id,name")], 201);
    }

    public function removeCharge(Request $request, Admission $admission, AdmissionCharge $charge): JsonResponse
    {
        $this->ensureActive($admission);
        abort_unless($charge->admission_id === $admission->id, 404);
        DB::transaction(function () use ($admission, $charge, $request) {
            $this->restoreStock($charge, $request->user()->id, "Batal biaya rawat inap {$admission->admission_number}");
            $charge->delete();
        });

        return response()->json(["success" => true, "message" => "Biaya dihapus"]);
    }

    /** Pulangkan pasien: tutup kamar, bed dibersihkan, buat tagihan untuk kasir. */
    public function discharge(Request $request, Admission $admission): JsonResponse
    {
        $this->ensureActive($admission);
        $data = $request->validate([
            "discharge_type" => ["required", Rule::in(array_keys(Admission::DISCHARGE_TYPES))],
            "discharge_diagnosis" => ["nullable", "string", "max:2000"],
            "discharge_notes" => ["nullable", "string", "max:5000"],
        ]);

        $invoice = DB::transaction(function () use ($admission, $data, $request) {
            $now = now();
            $this->closeStay($admission, $now);
            $admission->update([
                ...$data,
                "status" => Admission::STATUS_DISCHARGED,
                "discharged_at" => $now,
                "discharged_by" => $request->user()->id,
                "inpatient_bed_id" => null,
            ]);

            return $this->createInvoice($admission->fresh(["stays", "charges"]));
        });

        return response()->json([
            "success" => true,
            "message" => "Pasien dipulangkan. Tagihan {$invoice->invoice_number} menunggu pembayaran di kasir.",
            "data" => $admission->fresh(["invoice"]),
        ]);
    }

    /** Batalkan pendaftaran yang salah input (tanpa tagihan). */
    public function cancel(Request $request, Admission $admission): JsonResponse
    {
        $this->ensureActive($admission);
        DB::transaction(function () use ($admission, $request) {
            foreach ($admission->charges()->where("item_type", "medicine")->get() as $charge) {
                $this->restoreStock($charge, $request->user()->id, "Batal rawat inap {$admission->admission_number}");
            }
            $this->closeStay($admission, now(), InpatientBed::STATUS_AVAILABLE);
            $admission->update(["status" => Admission::STATUS_CANCELLED, "inpatient_bed_id" => null]);
        });

        return response()->json(["success" => true, "message" => "Pendaftaran rawat inap dibatalkan"]);
    }

    /** Tagihan rawat inap yang belum dibayar (untuk kasir). */
    public function unpaidInvoices(): JsonResponse
    {
        $invoices = Invoice::with(["patient", "items", "admission:id,admission_number,admitted_at,discharged_at,doctor_id",
            "admission.doctor:id,name"])
            ->whereNotNull("admission_id")
            ->where("payment_status", "unpaid")
            ->orderBy("created_at")
            ->get();

        return response()->json(["success" => true, "data" => $invoices]);
    }

    /** Stok obat hanya dilacak bila klinik memakai modul farmasi. */
    private function tracksStock(): bool
    {
        return (bool) CurrentClinic::get()?->hasModule("farmasi");
    }

    private function restoreStock(AdmissionCharge $charge, int $userId, string $notes): void
    {
        if ($charge->item_type === "medicine") {
            StockService::restore(self::STOCK_REF, $charge->id, $userId, $notes);
        }
    }

    /** exists:* yang hanya melihat data klinik ini. */
    private function inClinic(string $table): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists($table, "id")->where("clinic_id", CurrentClinic::id());
    }

    private function ensureActive(Admission $admission): void
    {
        if ($admission->status !== Admission::STATUS_ACTIVE) {
            abort(response()->json([
                "success" => false,
                "message" => "Rawat inap ini sudah selesai atau dibatalkan.",
            ], 422));
        }
    }

    private function lockAvailableBed(int $bedId): InpatientBed
    {
        $bed = InpatientBed::with("room")->lockForUpdate()->findOrFail($bedId);
        if ($bed->status !== InpatientBed::STATUS_AVAILABLE || !$bed->room?->is_active) {
            throw ValidationException::withMessages(["inpatient_bed_id" => "Bed tidak tersedia. Pilih bed yang kosong."]);
        }

        return $bed;
    }

    private function startStay(Admission $admission, InpatientBed $bed, $at): void
    {
        $admission->stays()->create([
            "inpatient_bed_id" => $bed->id,
            "room_name" => $bed->room->name,
            "room_class" => $bed->room->room_class,
            "bed_code" => $bed->code,
            "daily_rate" => $bed->room->daily_rate,
            "started_at" => $at,
        ]);
        $bed->update(["status" => InpatientBed::STATUS_OCCUPIED]);
        $admission->update(["inpatient_bed_id" => $bed->id]);
    }

    private function closeStay(Admission $admission, $at, string $bedStatus = InpatientBed::STATUS_CLEANING): void
    {
        $admission->stays()->whereNull("ended_at")->update(["ended_at" => $at]);
        if ($admission->inpatient_bed_id) {
            InpatientBed::whereKey($admission->inpatient_bed_id)->update(["status" => $bedStatus]);
        }
    }

    private function createInvoice(Admission $admission): Invoice
    {
        $invoice = Invoice::create([
            "invoice_number" => Invoice::generateInvoiceNumber(),
            "admission_id" => $admission->id,
            "patient_id" => $admission->patient_id,
            "payment_status" => "unpaid",
            "notes" => "Rawat inap {$admission->admission_number}",
        ]);

        foreach ($admission->roomCharges() as $room) {
            if ($room["nights"] === 0) {
                continue;
            }
            $invoice->items()->create([
                "item_type" => "other",
                "item_name" => (stripos($room["room_name"], "kamar") === 0 ? "" : "Kamar ")
                    . "{$room['room_name']} · bed {$room['bed_code']}",
                "quantity" => $room["nights"],
                "unit_price" => $room["daily_rate"],
                "total_price" => $room["total"],
                "notes" => "{$room['nights']} malam",
            ]);
        }
        foreach ($admission->charges->sortBy("charged_at") as $charge) {
            $invoice->items()->create([
                "item_type" => $charge->item_type,
                "item_name" => $charge->item_name,
                "quantity" => $charge->quantity,
                "unit_price" => $charge->unit_price,
                "total_price" => $charge->total_price,
                "notes" => $charge->notes,
            ]);
        }

        $invoice->load("items");
        $invoice->calculateTotals();
        $invoice->save();

        return $invoice;
    }
}
