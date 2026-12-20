<?php

namespace App\Services;

use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\StockMovement;
use Illuminate\Validation\ValidationException;

/**
 * Pengeluaran & pengembalian stok obat per batch (FEFO: kedaluwarsa paling
 * dekat keluar lebih dulu). Setiap perubahan dicatat di stock_movements
 * dengan referensi ke dokumen sumbernya, sehingga bisa dikembalikan persis
 * ke batch yang sama.
 *
 * Harus dipanggil di dalam DB::transaction() — batch dikunci (lockForUpdate).
 */
class StockService
{
    /**
     * Keluarkan $qty obat. Gagal (422) bila stok yang bisa dipakai kurang.
     *
     * @return StockMovement[]
     */
    public static function dispense(
        Medicine $medicine,
        int $qty,
        string $referenceType,
        int $referenceId,
        int $userId,
        ?string $notes = null,
        string $field = "quantity",
    ): array {
        $batches = MedicineBatch::where("medicine_id", $medicine->id)
            ->where("status", "!=", MedicineBatch::STATUS_EXPIRED)
            ->where("current_qty", ">", 0)
            ->whereDate("expiry_date", ">", now())
            ->orderBy("expiry_date")
            ->orderBy("id")
            ->lockForUpdate()
            ->get();

        $available = (int) $batches->sum("current_qty");
        if ($available < $qty) {
            throw ValidationException::withMessages([
                $field => "Stok {$medicine->name} tidak cukup (tersedia {$available} {$medicine->unit}).",
            ]);
        }

        $movements = [];
        $remaining = $qty;
        foreach ($batches as $batch) {
            if ($remaining === 0) {
                break;
            }
            $take = min($remaining, (int) $batch->current_qty);
            $movements[] = StockMovement::createStockOut(
                $medicine->id,
                $batch->id,
                StockMovement::REASON_SALES,
                $take,
                (string) $medicine->unit,
                $userId,
                $referenceType,
                $referenceId,
                $notes,
            );
            $batch->reduceStock($take);
            $remaining -= $take;
        }

        return $movements;
    }

    /**
     * Kembalikan semua stok yang pernah dikeluarkan untuk referensi ini
     * (dikurangi yang sudah dikembalikan), ke batch asalnya.
     */
    public static function restore(
        string $referenceType,
        int $referenceId,
        int $userId,
        ?string $notes = null,
    ): int {
        $movements = StockMovement::where("reference_type", $referenceType)
            ->where("reference_id", $referenceId)
            ->get();

        $net = []; // batch_id => qty yang masih keluar
        foreach ($movements as $m) {
            $key = $m->medicine_batch_id;
            $sign = $m->movement_type === StockMovement::TYPE_OUT ? 1 : -1;
            $net[$key] = ($net[$key] ?? 0) + $sign * $m->quantity;
        }

        $restored = 0;
        foreach ($net as $batchId => $qty) {
            if ($qty <= 0) {
                continue;
            }
            $batch = MedicineBatch::lockForUpdate()->find($batchId);
            if (!$batch) {
                continue;
            }
            StockMovement::createStockIn(
                $batch->medicine_id,
                $batch->id,
                StockMovement::REASON_RETURN_PATIENT,
                $qty,
                (string) $batch->medicine->unit,
                $userId,
                $referenceType,
                $referenceId,
                $notes,
            );
            $batch->addStock($qty);
            $restored += $qty;
        }

        return $restored;
    }
}
