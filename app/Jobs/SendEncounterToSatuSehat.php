<?php

namespace App\Jobs;

use App\Services\SatuSehat\EncounterSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Kirim satu kunjungan ke SATUSEHAT di latar belakang.
 * Percobaan ulang diatur penjadwal satusehat:send-pending, bukan oleh antrean.
 */
class SendEncounterToSatuSehat implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 120;

    public function __construct(public int $clinicId, public int $recordId)
    {
    }

    public function handle(): void
    {
        EncounterSender::sendFor($this->clinicId, $this->recordId);
    }
}
