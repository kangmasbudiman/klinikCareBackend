<?php

namespace App\Console\Commands;

use App\Models\BpjsSetting;
use App\Models\Clinic;
use App\Models\MedicalRecord;
use App\Models\Queue;
use App\Services\Bpjs\BpjsSync;
use App\Support\CurrentClinic;
use Illuminate\Console\Command;

/**
 * Jaring pengaman BPJS PCare: kirim yang tertunda, coba ulang yang gagal
 * dengan jeda makin lama (maks. 5 kali), dan lepaskan yang macet di "sending".
 * Pendaftaran hanya dicoba ulang di hari yang sama (PCare menolak tanggal lampau).
 */
class BpjsSendPending extends Command
{
    protected $signature = "bpjs:send-pending {--clinic= : Kode klinik (default semua)} {--limit=50}";

    protected $description = "Kirim / coba ulang pendaftaran & kunjungan BPJS PCare yang tertunda";

    public function handle(): int
    {
        $ids = BpjsSetting::withoutGlobalScopes()->where("is_enabled", true)->pluck("clinic_id");
        $clinics = Clinic::whereIn("id", $ids)
            ->when($this->option("clinic"), fn ($q, $code) => $q->where("code", strtoupper($code)))
            ->get();

        foreach ($clinics as $clinic) {
            CurrentClinic::run($clinic, fn () => $this->processClinic($clinic));
        }

        return self::SUCCESS;
    }

    private function processClinic(Clinic $clinic): void
    {
        if (!BpjsSetting::current()->isActive()) {
            return;
        }
        $limit = (int) $this->option("limit");

        foreach ([Queue::class, MedicalRecord::class] as $model) {
            $model::where("bpjs_status", BpjsSync::SENDING)
                ->where("bpjs_queued_at", "<", now()->subMinutes(15))
                ->toBase()
                ->update(["bpjs_status" => BpjsSync::FAILED, "bpjs_error" => "Pengiriman terhenti di tengah jalan; akan dicoba ulang."]);
        }

        $sync = new BpjsSync();
        $due = fn ($q) => $q->where("bpjs_status", BpjsSync::PENDING)
            ->orWhere(fn ($f) => $f->where("bpjs_status", BpjsSync::FAILED)
                ->where("bpjs_attempts", "<", BpjsSync::MAX_AUTO_ATTEMPTS));

        $queues = Queue::where($due)->where("queue_date", now()->toDateString())->orderBy("id")->limit($limit)->get();
        foreach ($queues as $queue) {
            if ($this->backoffPassed($queue->bpjs_status, $queue->bpjs_attempts, $queue->bpjs_queued_at)) {
                $sync->register($queue->id);
            }
        }

        $records = MedicalRecord::where($due)->orderBy("id")->limit($limit)->get();
        $done = 0;
        foreach ($records as $record) {
            if ($this->backoffPassed($record->bpjs_status, $record->bpjs_attempts, $record->bpjs_queued_at)) {
                $sync->sendVisit($record->id);
                $done++;
            }
        }

        if ($queues->isNotEmpty() || $done > 0) {
            $this->info("{$clinic->code}: {$queues->count()} pendaftaran, {$done} kunjungan diproses");
        }
    }

    /** Jeda coba ulang: 10, 20, 40, 80 menit. */
    private function backoffPassed(string $status, int $attempts, $queuedAt): bool
    {
        if ($status === BpjsSync::PENDING || !$queuedAt) {
            return true;
        }
        return now()->diffInMinutes($queuedAt, true) >= 10 * (2 ** max(0, $attempts - 1));
    }
}
