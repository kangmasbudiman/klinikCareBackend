<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/** Satu catatan odontogram: kondisi/tindakan pada satu gigi (atau permukaannya). */
class OdontogramEntry extends Model
{
    use BelongsToClinic;

    /** Permukaan gigi: Oklusal/Insisal, Mesial, Distal, Bukal/Labial, Lingual/Palatal. */
    public const SURFACES = ["O", "M", "D", "B", "L"];

    /**
     * Kondisi yang bisa dicatat. scope "surface" = per permukaan,
     * "tooth" = seluruh gigi. "sehat" menghapus tanda sebelumnya.
     */
    public const CONDITIONS = [
        "sehat" => ["label" => "Sehat / normal", "scope" => "any"],
        "karies" => ["label" => "Karies", "scope" => "surface"],
        "tambalan_amalgam" => ["label" => "Tambalan amalgam", "scope" => "surface"],
        "tambalan_komposit" => ["label" => "Tambalan komposit/GIC", "scope" => "surface"],
        "sealant" => ["label" => "Sealant", "scope" => "surface"],
        "fraktur" => ["label" => "Fraktur", "scope" => "surface"],
        "mahkota" => ["label" => "Mahkota (crown)", "scope" => "tooth"],
        "non_vital" => ["label" => "Gigi non-vital", "scope" => "tooth"],
        "perawatan_saluran_akar" => ["label" => "Perawatan saluran akar", "scope" => "tooth"],
        "sisa_akar" => ["label" => "Sisa akar", "scope" => "tooth"],
        "perlu_cabut" => ["label" => "Indikasi cabut", "scope" => "tooth"],
        "hilang" => ["label" => "Hilang / sudah dicabut", "scope" => "tooth"],
        "belum_erupsi" => ["label" => "Belum erupsi", "scope" => "tooth"],
        "impaksi" => ["label" => "Impaksi", "scope" => "tooth"],
        "implan" => ["label" => "Implan", "scope" => "tooth"],
        "gigi_tiruan" => ["label" => "Gigi tiruan", "scope" => "tooth"],
    ];

    protected $fillable = [
        "patient_id",
        "medical_record_id",
        "tooth",
        "surfaces",
        "condition",
        "treatment",
        "notes",
        "created_by",
    ];

    protected $casts = [
        "tooth" => "integer",
        "surfaces" => "array",
    ];

    /** Nomor gigi FDI yang sah (permanen 11-48, susu 51-85). */
    public static function validTeeth(): array
    {
        $teeth = [];
        foreach ([1, 2, 3, 4] as $q) {
            foreach (range(1, 8) as $n) {
                $teeth[] = $q * 10 + $n;
            }
        }
        foreach ([5, 6, 7, 8] as $q) {
            foreach (range(1, 5) as $n) {
                $teeth[] = $q * 10 + $n;
            }
        }
        return $teeth;
    }

    /**
     * Kondisi terkini per gigi dari riwayat (urut kronologis):
     * [tooth => ["condition" => ?string, "surfaces" => [S => condition]]].
     */
    public static function currentState(Collection $entries): array
    {
        $state = [];
        foreach ($entries->sortBy(fn ($e) => [$e->created_at?->getTimestamp() ?? 0, $e->id]) as $e) {
            $t = $e->tooth;
            $state[$t] ??= ["condition" => null, "surfaces" => []];
            $surfaces = $e->surfaces ?: [];

            if ($e->condition === "sehat") {
                if ($surfaces) {
                    foreach ($surfaces as $s) {
                        unset($state[$t]["surfaces"][$s]);
                    }
                } else {
                    $state[$t] = ["condition" => null, "surfaces" => []];
                }
                continue;
            }

            if ($surfaces && (self::CONDITIONS[$e->condition]["scope"] ?? "") === "surface") {
                foreach ($surfaces as $s) {
                    $state[$t]["surfaces"][$s] = $e->condition;
                }
            } else {
                $state[$t]["condition"] = $e->condition;
                // Gigi hilang/belum tumbuh: tanda permukaan lama tidak relevan lagi
                if (in_array($e->condition, ["hilang", "belum_erupsi", "sisa_akar"], true)) {
                    $state[$t]["surfaces"] = [];
                }
            }
        }

        return array_filter($state, fn ($s) => $s["condition"] !== null || $s["surfaces"]);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function medicalRecord(): BelongsTo
    {
        return $this->belongsTo(MedicalRecord::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, "created_by");
    }
}
