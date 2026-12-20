<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrescriptionItem extends Model
{
    use BelongsToClinic;

    use HasFactory;

    protected $fillable = [
        "prescription_id",
        "medicine_id",
        "medicine_name",
        "dosage",
        "frequency",
        "duration",
        "quantity",
        "instructions",
        "notes",
    ];

    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    public function medicine(): BelongsTo
    {
        return $this->belongsTo(Medicine::class);
    }

    /** Aturan validasi item resep (dipakai semua endpoint yang menyimpan resep). */
    public static function rules(string $prefix = "items.*."): array
    {
        return [
            "{$prefix}medicine_id" => ["nullable", "integer"],
            "{$prefix}medicine_name" => ["required", "string", "max:255"],
            "{$prefix}dosage" => ["nullable", "string", "max:100"],
            "{$prefix}frequency" => ["nullable", "string", "max:100"],
            "{$prefix}duration" => ["nullable", "string", "max:100"],
            "{$prefix}quantity" => ["nullable", "integer", "min:1"],
            "{$prefix}instructions" => ["nullable", "string"],
            "{$prefix}notes" => ["nullable", "string"],
        ];
    }

    /**
     * Simpan item resep. Obat ditautkan ke master lewat medicine_id (bila
     * milik klinik ini) atau nama yang sama persis; obat racikan/bebas tetap
     * boleh tanpa tautan.
     */
    public static function createFor(Prescription $prescription, array $item): self
    {
        $medicine = null;
        if (!empty($item["medicine_id"])) {
            $medicine = Medicine::find($item["medicine_id"]); // ClinicScope: hanya obat klinik ini
        }
        $medicine ??= Medicine::where("name", $item["medicine_name"])->first();

        return self::create([
            "prescription_id" => $prescription->id,
            "medicine_id" => $medicine?->id,
            "medicine_name" => $item["medicine_name"],
            "dosage" => $item["dosage"] ?? null,
            "frequency" => $item["frequency"] ?? null,
            "duration" => $item["duration"] ?? null,
            "quantity" => $item["quantity"] ?? 1,
            "instructions" => $item["instructions"] ?? null,
            "notes" => $item["notes"] ?? null,
        ]);
    }

    public function getFullInstructionsAttribute(): string
    {
        $parts = [];

        if ($this->dosage) {
            $parts[] = $this->dosage;
        }
        if ($this->frequency) {
            $parts[] = $this->frequency;
        }
        if ($this->duration) {
            $parts[] = "selama {$this->duration}";
        }

        return implode(", ", $parts);
    }
}
