<?php

namespace App\Jobs;

use App\Services\SatuSehat\ResultSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Kirim satu hasil pemeriksaan penunjang ke SATUSEHAT di latar belakang.
 * Percobaan ulang diatur penjadwal satusehat:send-pending.
 */
class SendResultToSatuSehat implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 120;

    public function __construct(public int $clinicId, public int $resultId)
    {
    }

    public function handle(): void
    {
        ResultSender::sendFor($this->clinicId, $this->resultId);
    }
}
