<?php

namespace App\Services\SatuSehat;

use App\Jobs\SendEncounterToSatuSehat;
use App\Models\MedicalRecord;
use App\Models\SatuSehatSetting;
use App\Support\CurrentClinic;
use Throwable;

/**
 * Mengirim kunjungan yang sudah selesai ke SATUSEHAT (klinik aktif).
 *
 * Status di medical_records.satusehat_status:
 *   pending  -> menunggu dikirim (job / penjadwal)
 *   sending  -> sedang dikirim (mencegah terkirim dua kali)
 *   sent     -> tersimpan di SATUSEHAT, tidak dikirim ulang
 *   failed   -> gagal; dicoba ulang otomatis atau lewat tombol "Kirim ulang"
 */
class EncounterSender
{
    public const MAX_AUTO_ATTEMPTS = 5;

    /** Pasang rekam medis ke antrean kirim bila integrasi klinik aktif. */
    public static function queue(MedicalRecord $record, bool $resetAttempts = false): bool
    {
        if ($record->status !== "completed" || $record->satusehat_status === MedicalRecord::SS_SENT) {
            return false;
        }
        $setting = SatuSehatSetting::current();
        if (!$setting->is_enabled || !$setting->hasCredentials()) {
            return false;
        }

        $record->forceFill([
            "satusehat_status" => MedicalRecord::SS_PENDING,
            "satusehat_queued_at" => now(),
            "satusehat_error" => null,
            ...($resetAttempts ? ["satusehat_attempts" => 0] : []),
        ])->saveQuietly();

        SendEncounterToSatuSehat::dispatch($record->clinic_id, $record->id)->afterCommit();

        return true;
    }

    /**
     * Kirim satu rekam medis. Hanya berjalan bila statusnya pending/failed,
     * jadi aman dipanggil dari job dan penjadwal sekaligus.
     */
    public function send(int $recordId): ?MedicalRecord
    {
        $claimed = MedicalRecord::whereKey($recordId)
            ->whereIn("satusehat_status", [MedicalRecord::SS_PENDING, MedicalRecord::SS_FAILED])
            ->toBase()
            ->update([
                "satusehat_status" => MedicalRecord::SS_SENDING,
                "satusehat_queued_at" => now(),
            ]);
        if ($claimed === 0) {
            return null;
        }

        $record = MedicalRecord::with(["patient", "doctor", "department", "queue", "diagnoses", "prescriptions.items"])->findOrFail($recordId);

        try {
            $ids = $this->deliver($record);
            $record->forceFill([
                "satusehat_status" => MedicalRecord::SS_SENT,
                "satusehat_encounter_id" => $ids["encounter"] ?? null,
                "satusehat_resource_ids" => $ids,
                "satusehat_error" => null,
                "satusehat_sent_at" => now(),
                "satusehat_attempts" => $record->satusehat_attempts + 1,
            ])->saveQuietly();

            // Resep yang obatnya sudah diserahkan kini bisa dilaporkan
            DispenseSender::queueForRecord($record);
            // Hasil lab/radiologi yang sudah diisi kini bisa dilaporkan
            ResultSender::queueForRecord($record);
        } catch (Throwable $e) {
            $record->forceFill([
                "satusehat_status" => MedicalRecord::SS_FAILED,
                "satusehat_error" => $e instanceof SatuSehatException
                    ? $e->getMessage()
                    : "Kesalahan sistem saat mengirim: {$e->getMessage()}",
                "satusehat_attempts" => $record->satusehat_attempts + 1,
            ])->saveQuietly();
            if (!$e instanceof SatuSehatException) {
                report($e);
            }
        }

        return $record;
    }

    /** @return array<string,string> kunci isi => ID SATUSEHAT */
    private function deliver(MedicalRecord $record): array
    {
        $setting = SatuSehatSetting::current();
        if (!$setting->is_enabled) {
            throw new SatuSehatException("Integrasi SATUSEHAT klinik sedang nonaktif.");
        }

        $client = new SatuSehatClient($setting);
        $service = new SatuSehatService($client);

        // SATUSEHAT menolak Encounter selesai tanpa diagnosis; cek dulu agar tidak membuang panggilan
        if (!$record->diagnoses->contains(fn ($d) => filled($d->icd_code))) {
            throw new SatuSehatException("Kunjungan belum punya diagnosis ICD-10. Isi diagnosis lalu kirim ulang.");
        }

        $patient = $record->patient ?? throw new SatuSehatException("Data pasien tidak ditemukan.");
        $doctor = $record->doctor ?? throw new SatuSehatException("Dokter pemeriksa belum diisi.");
        $department = $record->department ?? throw new SatuSehatException("Poli kunjungan belum diisi.");

        if (!$patient->satusehat_id) {
            $result = $service->syncPatient($patient);
            if ($result["status"] !== SatuSehatService::FOUND) {
                throw new SatuSehatException($result["status"] === SatuSehatService::INVALID_NIK
                    ? "NIK pasien {$patient->name} belum diisi atau tidak 16 digit."
                    : "NIK pasien {$patient->name} tidak ditemukan di SATUSEHAT.");
            }
        }

        if (!$doctor->satusehat_practitioner_id) {
            $result = $service->syncPractitioner($doctor);
            if ($result["status"] !== SatuSehatService::FOUND) {
                throw new SatuSehatException($result["status"] === SatuSehatService::INVALID_NIK
                    ? "NIK dokter {$doctor->name} belum diisi atau tidak 16 digit."
                    : "NIK dokter {$doctor->name} tidak ditemukan di SATUSEHAT.");
            }
        }

        $locationId = $department->satusehat_location_id ?: $service->syncLocation($department);

        $builder = new EncounterBundleBuilder(
            $record,
            $client->organizationId(),
            $patient->satusehat_id,
            $doctor->satusehat_practitioner_id,
            $locationId,
        );
        $bundle = $builder->build();
        $response = $client->transaction($bundle, $record);

        $ids = $this->resourceIds($bundle, $response, $builder->entryKeys());
        if ($builder->warnings()) {
            $ids["_warnings"] = $builder->warnings();
        }
        return $ids;
    }

    /** Petakan ID hasil ke isi bundle (urutan entri respons = urutan permintaan). */
    private function resourceIds(array $bundle, array $response, array $keys): array
    {
        $ids = [];
        foreach ($bundle["entry"] as $i => $entry) {
            $result = $response["entry"][$i]["response"] ?? [];
            $id = $result["resourceID"] ?? null;
            // Cadangan: ".../Encounter/{id}/_history/{versi}"
            if (!$id && isset($result["location"]) && preg_match('#/?[A-Za-z]+/([^/]+)/_history/#', $result["location"], $m)) {
                $id = $m[1];
            }
            if ($id) {
                $ids[$keys[$entry["fullUrl"]] ?? $entry["fullUrl"]] = $id;
            }
        }

        if (!isset($ids["encounter"])) {
            throw new SatuSehatException("SATUSEHAT tidak mengembalikan ID Encounter.");
        }

        return $ids;
    }

    /** Jalankan pengiriman untuk klinik tertentu (dipakai job & penjadwal). */
    public static function sendFor(int $clinicId, int $recordId): void
    {
        $clinic = \App\Models\Clinic::find($clinicId);
        if (!$clinic) {
            return;
        }
        CurrentClinic::run($clinic, fn () => (new self())->send($recordId));
    }
}
