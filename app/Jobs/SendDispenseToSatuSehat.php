<?php

namespace App\Jobs;

use App\Services\SatuSehat\DispenseSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Kirim penyerahan obat satu resep ke SATUSEHAT di latar belakang.
 * Percobaan ulang diatur penjadwal satusehat:send-pending, bukan oleh antrean.
 */
class SendDispenseToSatuSehat implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 120;

    public function __construct(public int $clinicId, public int $prescriptionId)
    {
    }

    public function handle(): void
    {
        DispenseSender::sendFor($this->clinicId, $this->prescriptionId);
    }
}
