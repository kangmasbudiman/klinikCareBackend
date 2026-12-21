<?php

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Models\Teleconsultation;
use App\Support\CurrentClinic;
use Illuminate\Console\Command;

/**
 * Konsultasi telemedisin yang tidak dibayar sampai batas waktu → kedaluwarsa,
 * agar slot dokter terbuka lagi. Dijalankan per klinik (zona waktu klinik).
 */
class ExpireTeleconsultations extends Command
{
    protected $signature = "telemedicine:expire-unpaid {--clinic= : Kode klinik (default semua)}";

    protected $description = "Tandai kedaluwarsa konsultasi telemedisin yang tidak dibayar sampai batas waktu";

    public function handle(): int
    {
        $total = 0;
        $clinics = Clinic::query()
            ->when($this->option("clinic"), fn ($q, $code) => $q->where("code", strtoupper($code)))
            ->get();

        foreach ($clinics as $clinic) {
            $total += CurrentClinic::run($clinic, fn () => Teleconsultation::overdue()
                ->update(["status" => Teleconsultation::EXPIRED]));
        }

        $this->info("{$total} konsultasi kedaluwarsa.");

        return self::SUCCESS;
    }
}
