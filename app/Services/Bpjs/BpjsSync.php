<?php

namespace App\Services\Bpjs;

use App\Jobs\SyncBpjs;
use App\Models\BpjsSetting;
use App\Models\MedicalRecord;
use App\Models\Queue;
use App\Support\CurrentClinic;
use Throwable;

/**
 * Antrean kirim ke BPJS PCare (pendaftaran & kunjungan) untuk klinik aktif.
 *
 * Status (queues.bpjs_status / medical_records.bpjs_status):
 *   pending -> menunggu dikirim (job / penjadwal)
 *   sending -> sedang dikirim (mencegah terkirim dua kali)
 *   registered / sent -> berhasil
 *   failed  -> gagal; dicoba ulang otomatis (maks. MAX_AUTO_ATTEMPTS) atau lewat tombol
 *   cancelled -> pendaftaran dihapus karena antrian dibatalkan
 */
class BpjsSync
{
    public const MAX_AUTO_ATTEMPTS = 5;

    public const REGISTERED = "registered";
    public const SENT = "sent";
    public const PENDING = "pending";
    public const SENDING = "sending";
    public const FAILED = "failed";
    public const CANCELLED = "cancelled";

    /** Antrian pasien BPJS → daftarkan ke PCare bila integrasi aktif. */
    public static function queueRegistration(Queue $queue, bool $manual = false): bool
    {
        $setting = BpjsSetting::current();
        if (!$setting->isActive() || (!$manual && !$setting->auto_register)) {
            return false;
        }
        $queue->loadMissing("patient");
        if ($queue->patient?->patient_type !== "bpjs" || in_array($queue->status, ["cancelled", "skipped"], true)) {
            return false;
        }
        if (in_array($queue->bpjs_status, [self::REGISTERED, self::SENDING], true)) {
            return false;
        }

        $queue->forceFill([
            "bpjs_status" => self::PENDING,
            "bpjs_error" => null,
            "bpjs_queued_at" => now(),
            ...($manual ? ["bpjs_attempts" => 0] : []),
        ])->saveQuietly();
        SyncBpjs::dispatch($queue->clinic_id, "register", $queue->id)->afterCommit();

        return true;
    }

    /** Pemeriksaan pasien BPJS selesai → kirim kunjungan bila integrasi aktif. */
    public static function queueVisit(MedicalRecord $record, bool $manual = false): bool
    {
        $setting = BpjsSetting::current();
        if (!$setting->isActive() || (!$manual && !$setting->auto_send_visit)) {
            return false;
        }
        $record->loadMissing("patient");
        if ($record->status !== "completed" || $record->patient?->patient_type !== "bpjs") {
            return false;
        }
        if ($record->bpjs_status === self::SENDING || (!$manual && $record->bpjs_status === self::SENT)) {
            return false;
        }

        $record->forceFill([
            "bpjs_status" => self::PENDING,
            "bpjs_error" => null,
            "bpjs_queued_at" => now(),
            ...($manual ? ["bpjs_attempts" => 0] : []),
        ])->saveQuietly();
        SyncBpjs::dispatch($record->clinic_id, "visit", $record->id)->afterCommit();

        return true;
    }

    /** Antrian dibatalkan → hapus pendaftaran PCare (terbaik-upaya). */
    public static function queueCancellation(Queue $queue): bool
    {
        if ($queue->bpjs_status !== self::REGISTERED || !BpjsSetting::current()->isActive()) {
            return false;
        }
        SyncBpjs::dispatch($queue->clinic_id, "cancel", $queue->id)->afterCommit();
        return true;
    }

    public static function run(int $clinicId, string $type, int $id): void
    {
        $clinic = \App\Models\Clinic::find($clinicId);
        if (!$clinic) {
            return;
        }
        CurrentClinic::run($clinic, function () use ($type, $id) {
            $sync = new self();
            match ($type) {
                "register" => $sync->register($id),
                "visit" => $sync->sendVisit($id),
                "cancel" => $sync->cancel($id),
            };
        });
    }

    public function register(int $queueId, ?PcareService $service = null): ?Queue
    {
        if (!$this->claim(Queue::class, $queueId)) {
            return null;
        }
        $queue = Queue::with(["patient", "department"])->findOrFail($queueId);

        try {
            $result = ($service ?? PcareService::forCurrentClinic())->register($queue);
            $queue->forceFill([
                "bpjs_status" => self::REGISTERED,
                "bpjs_queue_no" => $result["queue_no"],
                "bpjs_card_no" => $result["card_no"],
                "bpjs_poli_code" => $result["poli_code"],
                "bpjs_error" => null,
                "bpjs_attempts" => $queue->bpjs_attempts + 1,
            ])->saveQuietly();
        } catch (Throwable $e) {
            $this->fail($queue, $e);
        }

        return $queue;
    }

    public function sendVisit(int $recordId, ?PcareService $service = null): ?MedicalRecord
    {
        if (!$this->claim(MedicalRecord::class, $recordId)) {
            return null;
        }
        $record = MedicalRecord::with(["patient", "doctor", "queue.department", "queue.patient", "diagnoses", "prescriptions.items"])->findOrFail($recordId);
        $service ??= PcareService::forCurrentClinic();

        try {
            // Kunjungan butuh pendaftaran di hari yang sama: daftarkan dulu bila belum
            $queue = $record->queue;
            if ($queue && $queue->bpjs_status !== self::REGISTERED) {
                $queue->forceFill(["bpjs_status" => self::PENDING])->saveQuietly();
                $this->register($queue->id, $service);
                $queue->refresh();
                if ($queue->bpjs_status !== self::REGISTERED) {
                    throw new BpjsException("Pendaftaran PCare gagal: {$queue->bpjs_error}");
                }
                $record->setRelation("queue", $queue);
            }

            $visitNo = $service->sendVisit($record);
            $record->forceFill([
                "bpjs_status" => self::SENT,
                "bpjs_visit_no" => $visitNo,
                "bpjs_error" => null,
                "bpjs_sent_at" => now(),
                "bpjs_attempts" => $record->bpjs_attempts + 1,
            ])->saveQuietly();
        } catch (Throwable $e) {
            $this->fail($record, $e);
        }

        return $record;
    }

    public function cancel(int $queueId): void
    {
        $queue = Queue::find($queueId);
        if (!$queue || $queue->bpjs_status !== self::REGISTERED) {
            return;
        }
        try {
            PcareService::forCurrentClinic()->cancelRegistration($queue);
            $queue->forceFill(["bpjs_status" => self::CANCELLED, "bpjs_error" => null])->saveQuietly();
        } catch (Throwable $e) {
            $queue->forceFill(["bpjs_error" => "Gagal menghapus pendaftaran PCare: " . $this->message($e)])->saveQuietly();
        }
    }

    /** Tandai sedang dikirim; false bila sudah diproses proses lain. */
    private function claim(string $model, int $id): bool
    {
        return $model::whereKey($id)
            ->whereIn("bpjs_status", [self::PENDING, self::FAILED])
            ->toBase()
            ->update(["bpjs_status" => self::SENDING, "bpjs_queued_at" => now()]) > 0;
    }

    private function fail(Queue|MedicalRecord $model, Throwable $e): void
    {
        if (!$e instanceof BpjsException) {
            report($e);
        }
        $model->forceFill([
            "bpjs_status" => self::FAILED,
            "bpjs_error" => $this->message($e),
            "bpjs_attempts" => $model->bpjs_attempts + 1,
        ])->saveQuietly();
    }

    private function message(Throwable $e): string
    {
        return $e instanceof BpjsException ? $e->getMessage() : "Terjadi kesalahan sistem saat mengirim ke BPJS.";
    }
}
