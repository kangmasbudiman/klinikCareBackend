<?php

namespace App\Http\Controllers\Api\Inpatient;

use App\Http\Controllers\Controller;
use App\Models\InpatientBed;
use App\Models\InpatientRoom;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Master kamar & bed rawat inap, plus papan bed (status terkini). */
class InpatientRoomController extends Controller
{
    /** Kamar beserta bed dan pasien yang sedang menempati. */
    public function index(Request $request): JsonResponse
    {
        $rooms = InpatientRoom::query()
            ->when(!$request->boolean("all"), fn ($q) => $q->where("is_active", true))
            ->with(["beds.currentAdmission.patient", "beds.currentAdmission.doctor:id,name"])
            ->orderBy("code")
            ->get();

        $beds = $rooms->where("is_active", true)->flatMap->beds;

        return response()->json([
            "success" => true,
            "data" => $rooms,
            "stats" => [
                "total" => $beds->count(),
                ...collect(InpatientBed::STATUSES)->mapWithKeys(
                    fn ($label, $status) => [$status => $beds->where("status", $status)->count()],
                )->all(),
            ],
            "classes" => InpatientRoom::CLASSES,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $room = InpatientRoom::create($data);
        foreach ($request->input("bed_codes", []) as $code) {
            $room->beds()->create(["code" => strtoupper(trim($code))]);
        }

        return response()->json([
            "success" => true,
            "message" => "Kamar ditambahkan",
            "data" => $room->load("beds"),
        ], 201);
    }

    public function update(Request $request, InpatientRoom $room): JsonResponse
    {
        $room->update($this->validated($request, $room));

        return response()->json(["success" => true, "message" => "Kamar diperbarui", "data" => $room->load("beds")]);
    }

    public function destroy(InpatientRoom $room): JsonResponse
    {
        if ($room->beds()->where("status", InpatientBed::STATUS_OCCUPIED)->exists()) {
            return response()->json([
                "success" => false,
                "message" => "Masih ada pasien di kamar ini. Pindahkan atau pulangkan dulu.",
            ], 422);
        }
        $room->delete();

        return response()->json(["success" => true, "message" => "Kamar dihapus"]);
    }

    public function addBed(Request $request, InpatientRoom $room): JsonResponse
    {
        $data = $request->validate([
            "code" => ["required", "string", "max:20", Rule::unique("inpatient_beds", "code")
                ->where("inpatient_room_id", $room->id)],
        ], ["code.unique" => "Kode bed sudah ada di kamar ini."]);

        $bed = $room->beds()->create(["code" => strtoupper(trim($data["code"]))]);

        return response()->json(["success" => true, "message" => "Bed ditambahkan", "data" => $bed], 201);
    }

    public function destroyBed(InpatientBed $bed): JsonResponse
    {
        if ($bed->status === InpatientBed::STATUS_OCCUPIED) {
            return response()->json(["success" => false, "message" => "Bed sedang terisi."], 422);
        }
        $bed->delete();

        return response()->json(["success" => true, "message" => "Bed dihapus"]);
    }

    /** Ubah status bed kosong: siap pakai, dibersihkan, atau perbaikan. */
    public function updateBedStatus(Request $request, InpatientBed $bed): JsonResponse
    {
        $data = $request->validate([
            "status" => ["required", Rule::in([
                InpatientBed::STATUS_AVAILABLE, InpatientBed::STATUS_CLEANING, InpatientBed::STATUS_MAINTENANCE,
            ])],
        ]);
        if ($bed->status === InpatientBed::STATUS_OCCUPIED) {
            return response()->json([
                "success" => false,
                "message" => "Bed sedang terisi; status berubah otomatis saat pasien pindah/pulang.",
            ], 422);
        }
        $bed->update($data);

        return response()->json(["success" => true, "message" => "Status bed diperbarui", "data" => $bed]);
    }

    private function validated(Request $request, ?InpatientRoom $room = null): array
    {
        return $request->validate([
            "code" => [$room ? "sometimes" : "required", "string", "max:20",
                Rule::unique("inpatient_rooms", "code")->where("clinic_id", $room?->clinic_id ?? \App\Support\CurrentClinic::id())
                    ->ignore($room?->id)],
            "name" => [$room ? "sometimes" : "required", "string", "max:255"],
            "room_class" => [$room ? "sometimes" : "required", Rule::in(array_keys(InpatientRoom::CLASSES))],
            "daily_rate" => [$room ? "sometimes" : "required", "numeric", "min:0"],
            "description" => ["nullable", "string"],
            "is_active" => ["sometimes", "boolean"],
            "bed_codes" => ["sometimes", "array", "max:50"],
            "bed_codes.*" => ["string", "max:20", "distinct"],
        ], ["code.unique" => "Kode kamar sudah dipakai."]);
    }
}
