<?php

namespace App\Services\SatuSehat;

use App\Jobs\SendDispenseToSatuSehat;
use App\Models\Clinic;
use App\Models\MedicalRecord;
use App\Models\Medicine;
use App\Models\Prescription;
use App\Models\SatuSehatSetting;
use App\Support\CurrentClinic;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Mengirim penyerahan obat (MedicationDispense) untuk resep yang sudah
 * "Selesai" di farmasi. Butuh kunjungannya sudah terkirim, karena tiap
 * MedicationDispense merujuk Medication & MedicationRequest dari kunjungan itu.
 *
 * Status di prescriptions.satusehat_status sama seperti kunjungan:
 * pending -> sending -> sent | failed.
 */
class DispenseSender
{
    public const MAX_AUTO_ATTEMPTS = EncounterSender::MAX_AUTO_ATTEMPTS;

    /** Tandai resep untuk dikirim; job berjalan bila kunjungannya sudah terkirim. */
    public static function queue(Prescription $prescription, bool $resetAttempts = false): bool
    {
        if ($prescription->status !== "completed" || $prescription->satusehat_status === MedicalRecord::SS_SENT) {
            return false;
        }
        $setting = SatuSehatSetting::current();
        if (!$setting->is_enabled || !$setting->hasCredentials()) {
            return false;
        }

        $prescription->forceFill([
            "satusehat_status" => MedicalRecord::SS_PENDING,
            "satusehat_queued_at" => now(),
            "satusehat_error" => null,
            ...($resetAttempts ? ["satusehat_attempts" => 0] : []),
        ])->saveQuietly();

        if ($prescription->medicalRecord?->satusehat_status === MedicalRecord::SS_SENT) {
            SendDispenseToSatuSehat::dispatch($prescription->clinic_id, $prescription->id)->afterCommit();
        }

        return true;
    }

    /** Setelah kunjungan terkirim: kirim resep-resepnya yang sudah diserahkan. */
    public static function queueForRecord(MedicalRecord $record): void
    {
        $record->prescriptions()
            ->where("status", "completed")
            ->where(fn ($q) => $q->whereNull("satusehat_status")->orWhere("satusehat_status", "!=", MedicalRecord::SS_SENT))
            ->get()
            ->each(fn (Prescription $p) => self::queue($p));
    }

    public static function sendFor(int $clinicId, int $prescriptionId): void
    {
        $clinic = Clinic::find($clinicId);
        if ($clinic) {
            CurrentClinic::run($clinic, fn () => (new self())->send($prescriptionId));
        }
    }

    public function send(int $prescriptionId): ?Prescription
    {
        $claimed = Prescription::whereKey($prescriptionId)
            ->whereIn("satusehat_status", [MedicalRecord::SS_PENDING, MedicalRecord::SS_FAILED])
            ->whereHas("medicalRecord", fn ($q) => $q->where("satusehat_status", MedicalRecord::SS_SENT))
            ->toBase()
            ->update(["satusehat_status" => MedicalRecord::SS_SENDING, "satusehat_queued_at" => now()]);
        if ($claimed === 0) {
            return null;
        }

        $prescription = Prescription::with(["items", "medicalRecord.patient", "medicalRecord.department"])->findOrFail($prescriptionId);

        try {
            $ids = $this->deliver($prescription);
            $prescription->forceFill([
                "satusehat_status" => MedicalRecord::SS_SENT,
                "satusehat_resource_ids" => $ids,
                "satusehat_error" => null,
                "satusehat_sent_at" => now(),
                "satusehat_attempts" => $prescription->satusehat_attempts + 1,
            ])->saveQuietly();
        } catch (Throwable $e) {
            $prescription->forceFill([
                "satusehat_status" => MedicalRecord::SS_FAILED,
                "satusehat_error" => $e instanceof SatuSehatException ? $e->getMessage() : "Kesalahan sistem saat mengirim: {$e->getMessage()}",
                "satusehat_attempts" => $prescription->satusehat_attempts + 1,
            ])->saveQuietly();
            if (!$e instanceof SatuSehatException) {
                report($e);
            }
        }

        return $prescription;
    }

    /** @return array<string,string> "medication_dispense:{itemId}" => ID SATUSEHAT */
    private function deliver(Prescription $prescription): array
    {
        $setting = SatuSehatSetting::current();
        if (!$setting->is_enabled) {
            throw new SatuSehatException("Integrasi SATUSEHAT klinik sedang nonaktif.");
        }
        $client = new SatuSehatClient($setting);
        $org = $client->organizationId();

        $record = $prescription->medicalRecord;
        $sent = $record->satusehat_resource_ids ?? [];
        $rxNumber = $prescription->prescription_number ?: "RX-{$prescription->id}";
        $handedOver = Carbon::parse($prescription->updated_at ?? now())->toIso8601String();

        $entries = [];
        $keys = [];
        foreach ($prescription->items as $item) {
            $medicationId = $sent["medication:{$item->id}"] ?? null;
            $requestId = $sent["medication_request:{$item->id}"] ?? null;
            if (!$medicationId || !$requestId) {
                continue; // obat tanpa KFA tidak ikut di kunjungan, jadi tidak bisa diserahkan
            }
            $medicine = $item->medicine ?? Medicine::where("name", $item->medicine_name)->first();
            $quantity = EncounterBundleBuilder::quantity((int) $item->quantity, $medicine?->unit);
            $instruction = trim(implode(" ", array_filter([$item->dosage, $item->frequency, $item->duration, $item->instructions])));

            $resource = [
                "resourceType" => "MedicationDispense",
                "identifier" => [
                    ["system" => "http://sys-ids.kemkes.go.id/prescription/{$org}", "use" => "official", "value" => $rxNumber],
                    ["system" => "http://sys-ids.kemkes.go.id/prescription-item/{$org}", "use" => "official", "value" => "{$rxNumber}-{$item->id}"],
                ],
                "status" => "completed",
                "category" => ["coding" => [[
                    "system" => "http://terminology.hl7.org/fhir/CodeSystem/medicationdispense-category",
                    "code" => "outpatient",
                    "display" => "Outpatient",
                ]]],
                "medicationReference" => ["reference" => "Medication/{$medicationId}"],
                "subject" => ["reference" => "Patient/{$record->patient->satusehat_id}", "display" => $record->patient->name],
                "context" => ["reference" => "Encounter/{$record->satusehat_encounter_id}"],
                "authorizingPrescription" => [["reference" => "MedicationRequest/{$requestId}"]],
                "whenPrepared" => $handedOver,
                "whenHandedOver" => $handedOver,
                "dosageInstruction" => [["sequence" => 1, "text" => $instruction ?: "Sesuai petunjuk dokter"]],
            ];
            if ($record->department?->satusehat_location_id) {
                $resource["location"] = ["reference" => "Location/{$record->department->satusehat_location_id}"];
            }
            if ($quantity) {
                $resource["quantity"] = $quantity;
            }

            $url = "urn:uuid:" . Str::uuid();
            $keys[$url] = "medication_dispense:{$item->id}";
            $entries[] = ["fullUrl" => $url, "resource" => $resource, "request" => ["method" => "POST", "url" => "MedicationDispense"]];
        }

        if (!$entries) {
            throw new SatuSehatException("Tidak ada obat ber-kode KFA di resep ini yang bisa dilaporkan.");
        }

        $response = $client->transaction(["resourceType" => "Bundle", "type" => "transaction", "entry" => $entries], $prescription);

        $ids = [];
        foreach ($entries as $i => $entry) {
            $id = $response["entry"][$i]["response"]["resourceID"] ?? null;
            if ($id) {
                $ids[$keys[$entry["fullUrl"]]] = $id;
            }
        }
        if (!$ids) {
            throw new SatuSehatException("SATUSEHAT tidak mengembalikan ID MedicationDispense.");
        }

        return $ids;
    }
}
