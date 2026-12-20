<?php

namespace App\Jobs;

use App\Services\Bpjs\BpjsSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Kirim pendaftaran / kunjungan / pembatalan ke BPJS PCare di latar belakang.
 * Percobaan ulang diatur penjadwal bpjs:send-pending, bukan oleh antrean.
 */
class SyncBpjs implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 120;

    public function __construct(public int $clinicId, public string $type, public int $id)
    {
    }

    public function handle(): void
    {
        BpjsSync::run($this->clinicId, $this->type, $this->id);
    }
}
