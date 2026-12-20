<?php

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Models\Queue;
use App\Support\CurrentClinic;
use Illuminate\Console\Command;

/**
 * Tutup antrean hari sebelumnya yang masih menggantung, per klinik
 * (memakai "hari ini" menurut zona waktu masing-masing klinik):
 *
 * - Menunggu/Dipanggil → Dilewati (pasien tidak jadi dilayani).
 * - Dilayani yang pemeriksaannya sudah selesai → Selesai.
 * - Dilayani yang pemeriksaannya belum selesai dibiarkan: tetap muncul
 *   di daftar Pemeriksaan agar dokter bisa menuntaskannya.
 *
 * Update langsung via query (tanpa observer) agar pasien tidak menerima
 * notifikasi antrean untuk hari yang sudah lewat.
 */
class CloseStaleQueues extends Command
{
    protected $signature = "queues:close-stale {--clinic= : Kode klinik (default semua)}";

    protected $description = "Tutup antrean hari sebelumnya yang masih menunggu/dipanggil/dilayani";

    public function handle(): int
    {
        $clinics = Clinic::query()
            ->when($this->option("clinic"), fn($q, $code) => $q->where("code", $code))
            ->get();

        $totalSkipped = 0;
        $totalCompleted = 0;

        foreach ($clinics as $clinic) {
            [$skipped, $completed] = CurrentClinic::run($clinic, function () {
                $today = today()->toDateString();
                $note = "Ditutup otomatis: antrean hari sebelumnya";

                $skipped = Queue::where("queue_date", "<", $today)
                    ->whereIn("status", ["waiting", "called"])
                    ->update([
                        "status" => "skipped",
                        "notes" => $note,
                        "updated_at" => now(),
                    ]);

                $completed = Queue::where("queue_date", "<", $today)
                    ->where("status", "in_service")
                    ->whereHas("medicalRecord", fn($q) => $q->where("status", "completed"))
                    ->update([
                        "status" => "completed",
                        "completed_at" => now(),
                        "updated_at" => now(),
                    ]);

                return [$skipped, $completed];
            });

            $totalSkipped += $skipped;
            $totalCompleted += $completed;
            if ($skipped || $completed) {
                $this->line("{$clinic->code}: {$skipped} dilewati, {$completed} diselesaikan");
            }
        }

        $this->info("Selesai: {$totalSkipped} dilewati, {$totalCompleted} diselesaikan.");
        return self::SUCCESS;
    }
}
