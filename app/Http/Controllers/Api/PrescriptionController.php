<?php

namespace App\Http\Controllers\Api;

use App\Services\SatuSehat\DispenseSender;
use App\Http\Controllers\Controller;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Support\CurrentClinic;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class PrescriptionController extends Controller
{
    /**
     * Display a listing of prescriptions
     */
    public function index(Request $request): JsonResponse
    {
        $query = Prescription::with([
            "medicalRecord.patient",
            "medicalRecord.department",
            "items",
        ]);

        // Date filter
        if ($request->has("date")) {
            $query->whereDate("created_at", $request->date);
        }

        // Status filter
        if ($request->has("status") && $request->status) {
            $query->where("status", $request->status);
        }

        // Search
        if ($request->has("search") && $request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where(
                    "prescription_number",
                    "like",
                    "%{$search}%",
                )->orWhereHas("medicalRecord.patient", function ($q2) use (
                    $search,
                ) {
                    $q2->where("name", "like", "%{$search}%");
                });
            });
        }

        $query->orderBy("created_at", "desc");

        $perPage = min((int) $request->get("per_page", 20), 200);
        $prescriptions = $query->paginate($perPage);

        // Jumlah per tab: Menunggu/Diproses dari semua tanggal (resep yang
        // tertinggal dari kemarin tetap muncul), Selesai per tanggal.
        $completedDate = $request->input("date") ?: today()->toDateString();
        $counts = [
            "pending" => Prescription::where("status", "pending")->count(),
            "processed" => Prescription::where("status", "processed")->count(),
            "completed" => Prescription::where("status", "completed")
                ->whereDate("created_at", $completedDate)
                ->count(),
        ];

        return response()->json([
            "success" => true,
            "data" => $prescriptions->items(),
            "meta" => [
                "current_page" => $prescriptions->currentPage(),
                "last_page" => $prescriptions->lastPage(),
                "per_page" => $prescriptions->perPage(),
                "total" => $prescriptions->total(),
                "status_counts" => $counts,
            ],
        ]);
    }

    /**
     * Store a newly created prescription
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            "medical_record_id" => [
                "required",
                Rule::exists("medical_records", "id")->where("clinic_id", CurrentClinic::id()),
            ],
            "notes" => ["nullable", "string"],
            "items" => ["required", "array", "min:1"],
            ...PrescriptionItem::rules(),
        ]);

        DB::beginTransaction();
        try {
            $prescription = Prescription::create([
                "medical_record_id" => $validated["medical_record_id"],
                "prescription_number" => Prescription::generatePrescriptionNumber(),
                "notes" => $validated["notes"] ?? null,
                "status" => "pending",
            ]);

            foreach ($validated["items"] as $item) {
                PrescriptionItem::createFor($prescription, $item);
            }

            DB::commit();

            $prescription->load(["medicalRecord.patient", "items"]);

            return response()->json(
                [
                    "success" => true,
                    "message" => "Resep berhasil dibuat",
                    "data" => $prescription,
                ],
                201,
            );
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(
                [
                    "success" => false,
                    "message" => "Gagal membuat resep: " . $e->getMessage(),
                ],
                500,
            );
        }
    }

    /**
     * Display the specified prescription
     */
    public function show(Prescription $prescription): JsonResponse
    {
        $prescription->load([
            "medicalRecord.patient",
            "medicalRecord.department",
            "medicalRecord.doctor",
            "items",
        ]);

        return response()->json([
            "success" => true,
            "data" => $prescription,
        ]);
    }

    /**
     * Update the specified prescription
     */
    public function update(
        Request $request,
        Prescription $prescription,
    ): JsonResponse {
        if ($prescription->status === "completed") {
            return response()->json(
                [
                    "success" => false,
                    "message" => "Resep yang sudah selesai tidak dapat diubah",
                ],
                422,
            );
        }

        $validated = $request->validate([
            "notes" => ["nullable", "string"],
            "items" => ["nullable", "array"],
            ...PrescriptionItem::rules(),
        ]);

        DB::beginTransaction();
        try {
            $prescription->update([
                "notes" => $validated["notes"] ?? $prescription->notes,
            ]);

            if (isset($validated["items"])) {
                $prescription->items()->delete();

                foreach ($validated["items"] as $item) {
                    PrescriptionItem::createFor($prescription, $item);
                }
            }

            DB::commit();

            $prescription->load("items");

            return response()->json([
                "success" => true,
                "message" => "Resep berhasil diperbarui",
                "data" => $prescription,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(
                [
                    "success" => false,
                    "message" => "Gagal memperbarui resep: " . $e->getMessage(),
                ],
                500,
            );
        }
    }

    /**
     * Update prescription status
     */
    public function updateStatus(
        Request $request,
        Prescription $prescription,
    ): JsonResponse {
        $validated = $request->validate([
            "status" => [
                "required",
                "in:pending,processed,completed,cancelled",
            ],
        ]);

        $from = $prescription->status;
        $to = $validated["status"];
        $userId = $request->user()->id;
        $unlinked = [];

        DB::transaction(function () use ($prescription, $from, $to, $userId, &$unlinked) {
            // Obat diserahkan -> stok keluar; status ditarik mundur -> stok kembali.
            if ($to === "completed" && $from !== "completed") {
                $unlinked = $prescription->dispenseStock($userId);
            } elseif ($from === "completed" && $to !== "completed") {
                $prescription->restoreStock($userId, "Status resep {$prescription->prescription_number} diubah ke {$to}");
            }
            $prescription->update(["status" => $to]);
        });

        // Obat diserahkan: laporkan ke SATUSEHAT (bila integrasi aktif)
        if ($validated["status"] === "completed") {
            try {
                DispenseSender::queue($prescription->fresh());
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            "success" => true,
            "message" => "Status resep berhasil diperbarui",
            "data" => $prescription,
            // Obat racikan/bebas yang tidak tertaut master obat -> stok tidak dipotong.
            "unlinked_items" => $unlinked,
        ]);
    }

    /**
     * Remove the specified prescription
     */
    public function destroy(Prescription $prescription): JsonResponse
    {
        if ($prescription->status === "completed") {
            return response()->json(
                [
                    "success" => false,
                    "message" => "Resep yang sudah selesai tidak dapat dihapus",
                ],
                422,
            );
        }

        $prescription->update(["status" => "cancelled"]);

        return response()->json([
            "success" => true,
            "message" => "Resep dibatalkan",
        ]);
    }
}
