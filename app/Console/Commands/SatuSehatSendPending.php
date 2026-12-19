<?php

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordResult;
use App\Models\Prescription;
use App\Models\SatuSehatSetting;
use App\Services\SatuSehat\DispenseSender;
use App\Services\SatuSehat\EncounterSender;
use App\Services\SatuSehat\ResultSender;
use App\Support\CurrentClinic;
use Illuminate\Console\Command;

/**
 * Jaring pengaman pengiriman kunjungan SATUSEHAT:
 * - kirim yang masih "pending" (mis. worker antrean tidak jalan),
 * - coba ulang yang "failed" dengan jeda makin lama (maks. 5 kali),
 * - lepaskan yang macet di "sending" (proses terhenti di tengah jalan),
 * - sama untuk penyerahan obat (MedicationDispense) per resep
 *   dan hasil pemeriksaan penunjang (lab/radiologi).
 */
class SatuSehatSendPending extends Command
{
    protected $signature = "satusehat:send-pending {--clinic= : Kode klinik (default semua)} {--limit=50 : Maks. kunjungan per klinik}";

    protected $description = "Kirim / coba ulang kunjungan SATUSEHAT yang tertunda";

    public function handle(): int
    {
        $settings = SatuSehatSetting::withoutGlobalScopes()->where("is_enabled", true)->pluck("clinic_id");
        $clinics = Clinic::whereIn("id", $settings)
            ->when($this->option("clinic"), fn ($q, $code) => $q->where("code", strtoupper($code)))
            ->get();

        foreach ($clinics as $clinic) {
            CurrentClinic::run($clinic, function () use ($clinic) {
                $this->processClinic($clinic);
            });
        }

        return self::SUCCESS;
    }

    private function processClinic(Clinic $clinic): void
    {
        // Proses yang terhenti saat "sending" lebih dari 15 menit dianggap gagal
        MedicalRecord::where("satusehat_status", MedicalRecord::SS_SENDING)
            ->where("satusehat_queued_at", "<", now()->subMinutes(15))
            ->toBase()
            ->update([
                "satusehat_status" => MedicalRecord::SS_FAILED,
                "satusehat_error" => "Pengiriman terhenti di tengah jalan; akan dicoba ulang.",
            ]);

        $sender = new EncounterSender();
        $sent = 0;
        $failed = 0;

        $candidates = MedicalRecord::query()
            ->where(function ($q) {
                $q->where(function ($q) {
                    $q->where("satusehat_status", MedicalRecord::SS_PENDING)
                        ->where("satusehat_queued_at", "<", now()->subMinutes(5));
                })->orWhere(function ($q) {
                    $q->where("satusehat_status", MedicalRecord::SS_FAILED)
                        ->where("satusehat_attempts", "<", EncounterSender::MAX_AUTO_ATTEMPTS);
                });
            })
            ->orderBy("id")
            ->limit((int) $this->option("limit"))
            ->get(["id", "satusehat_status", "satusehat_attempts", "satusehat_queued_at"]);

        foreach ($candidates as $candidate) {
            // Jeda percobaan ulang: 15, 30, 60, 120 menit
            if ($candidate->satusehat_status === MedicalRecord::SS_FAILED) {
                $wait = 15 * (2 ** max(0, $candidate->satusehat_attempts - 1));
                if ($candidate->satusehat_queued_at && $candidate->satusehat_queued_at->gt(now()->subMinutes($wait))) {
                    continue;
                }
            }
            $record = $sender->send($candidate->id);
            if ($record?->satusehat_status === MedicalRecord::SS_SENT) {
                $sent++;
            } elseif ($record) {
                $failed++;
            }
        }

        // Penyerahan obat (MedicationDispense) yang tertunda / gagal
        Prescription::where("satusehat_status", MedicalRecord::SS_SENDING)
            ->where("satusehat_queued_at", "<", now()->subMinutes(15))
            ->toBase()
            ->update(["satusehat_status" => MedicalRecord::SS_FAILED, "satusehat_error" => "Pengiriman terhenti di tengah jalan; akan dicoba ulang."]);

        $dispenser = new DispenseSender();
        $rxCandidates = Prescription::query()
            ->whereHas("medicalRecord", fn ($q) => $q->where("satusehat_status", MedicalRecord::SS_SENT))
            ->where(function ($q) {
                $q->where("satusehat_status", MedicalRecord::SS_PENDING)
                    ->orWhere(fn ($q) => $q->where("satusehat_status", MedicalRecord::SS_FAILED)
                        ->where("satusehat_attempts", "<", DispenseSender::MAX_AUTO_ATTEMPTS));
            })
            ->orderBy("id")
            ->limit((int) $this->option("limit"))
            ->get(["id", "satusehat_status", "satusehat_attempts", "satusehat_queued_at"]);

        foreach ($rxCandidates as $candidate) {
            if ($candidate->satusehat_status === MedicalRecord::SS_FAILED) {
                $wait = 15 * (2 ** max(0, $candidate->satusehat_attempts - 1));
                if ($candidate->satusehat_queued_at && $candidate->satusehat_queued_at->gt(now()->subMinutes($wait))) {
                    continue;
                }
            }
            $rx = $dispenser->send($candidate->id);
            if ($rx?->satusehat_status === MedicalRecord::SS_SENT) {
                $sent++;
            } elseif ($rx) {
                $failed++;
            }
        }

        // Hasil pemeriksaan penunjang (lab/radiologi) yang tertunda / gagal
        MedicalRecordResult::where("satusehat_status", MedicalRecord::SS_SENDING)
            ->where("satusehat_queued_at", "<", now()->subMinutes(15))
            ->toBase()
            ->update(["satusehat_status" => MedicalRecord::SS_FAILED, "satusehat_error" => "Pengiriman terhenti di tengah jalan; akan dicoba ulang."]);

        $resultSender = new ResultSender();
        $resultCandidates = MedicalRecordResult::query()
            ->whereHas("medicalRecord", fn ($q) => $q->where("satusehat_status", MedicalRecord::SS_SENT))
            ->where(function ($q) {
                $q->where("satusehat_status", MedicalRecord::SS_PENDING)
                    ->orWhere(fn ($q) => $q->where("satusehat_status", MedicalRecord::SS_FAILED)
                        ->where("satusehat_attempts", "<", ResultSender::MAX_AUTO_ATTEMPTS));
            })
            ->orderBy("id")
            ->limit((int) $this->option("limit"))
            ->get(["id", "satusehat_status", "satusehat_attempts", "satusehat_queued_at"]);

        foreach ($resultCandidates as $candidate) {
            if ($candidate->satusehat_status === MedicalRecord::SS_FAILED) {
                $wait = 15 * (2 ** max(0, $candidate->satusehat_attempts - 1));
                if ($candidate->satusehat_queued_at && $candidate->satusehat_queued_at->gt(now()->subMinutes($wait))) {
                    continue;
                }
            }
            $res = $resultSender->send($candidate->id);
            if ($res?->satusehat_status === MedicalRecord::SS_SENT) {
                $sent++;
            } elseif ($res) {
                $failed++;
            }
        }

        if ($sent || $failed) {
            $this->info("{$clinic->code}: {$sent} terkirim, {$failed} gagal.");
        }
    }
}
