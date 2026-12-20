<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Services\StockService;
use App\Support\CurrentClinic;

class Prescription extends Model
{
    use BelongsToClinic;

    use HasFactory;

    protected $fillable = [
        "medical_record_id",
        "prescription_number",
        "notes",
        "status",
    ];

    public const STATUS_LABELS = [
        "pending" => "Menunggu",
        "processed" => "Diproses",
        "completed" => "Selesai",
        "cancelled" => "Dibatalkan",
    ];

    protected $appends = ["status_label"];

    protected $casts = [
        "satusehat_resource_ids" => "array",
        "satusehat_sent_at" => "datetime",
        "satusehat_queued_at" => "datetime",
    ];

    public function medicalRecord(): BelongsTo
    {
        return $this->belongsTo(MedicalRecord::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PrescriptionItem::class);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public static function generatePrescriptionNumber(): string
    {
        $date = date("Ymd");
        $lastPrescription = self::whereDate("created_at", today())
            ->orderBy("id", "desc")
            ->first();

        if ($lastPrescription) {
            $lastNumber = (int) substr(
                $lastPrescription->prescription_number,
                -4,
            );
            $newNumber = $lastNumber + 1;
        } else {
            $newNumber = 1;
        }

        return sprintf("RX-%s-%04d", $date, $newNumber);
    }

    public const STOCK_REF = "prescription";

    /** Stok hanya dilacak bila klinik memakai modul farmasi. */
    public static function tracksStock(): bool
    {
        return (bool) CurrentClinic::get()?->hasModule("farmasi");
    }

    /**
     * Keluarkan stok semua obat resep (FEFO). Item tanpa tautan ke master
     * obat (racikan/obat bebas) dilewati dan namanya dikembalikan.
     * Panggil di dalam transaksi; gagal 422 bila ada stok yang kurang.
     *
     * @return string[] nama obat yang tidak memotong stok
     */
    public function dispenseStock(int $userId): array
    {
        if (!self::tracksStock()) {
            return [];
        }

        $items = $this->items()->get();
        $unlinked = $items->whereNull("medicine_id")->pluck("medicine_name")->values()->all();

        foreach ($items->whereNotNull("medicine_id")->groupBy("medicine_id") as $medicineId => $group) {
            $medicine = Medicine::find($medicineId);
            if (!$medicine) {
                $unlinked = [...$unlinked, ...$group->pluck("medicine_name")->all()];
                continue;
            }
            StockService::dispense(
                $medicine,
                (int) $group->sum("quantity"),
                self::STOCK_REF,
                $this->id,
                $userId,
                "Resep {$this->prescription_number}",
                "items",
            );
        }

        return $unlinked;
    }

    /** Kembalikan stok yang pernah dikeluarkan untuk resep ini. */
    public function restoreStock(int $userId, string $notes): void
    {
        StockService::restore(self::STOCK_REF, $this->id, $userId, $notes);
    }
}
