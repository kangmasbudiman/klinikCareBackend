<?php

namespace App\Services\SatuSehat;

use App\Jobs\SendResultToSatuSehat;
use App\Models\Clinic;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordResult;
use App\Models\SatuSehatSetting;
use App\Support\CurrentClinic;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Mengirim hasil pemeriksaan penunjang ke SATUSEHAT sebagai satu Bundle:
 * ServiceRequest (permintaan) -> Specimen (khusus lab) -> Observation (hasil)
 * -> DiagnosticReport (laporan + kesimpulan), semuanya merujuk Encounter
 * kunjungan yang sudah terkirim.
 *
 * Status di medical_record_results.satusehat_status: pending -> sending -> sent | failed.
 */
class ResultSender
{
    public const MAX_AUTO_ATTEMPTS = EncounterSender::MAX_AUTO_ATTEMPTS;

    private const LOINC = "http://loinc.org";
    private const SNOMED = "http://snomed.info/sct";
    private const UCUM = "http://unitsofmeasure.org";

    /** Satuan yang diketik petugas => kode UCUM. Selain ini hasil dikirim sebagai teks. */
    private const UCUM_UNITS = [
        "mg/dl" => "mg/dL", "g/dl" => "g/dL", "%" => "%", "mmol/l" => "mmol/L", "u/l" => "U/L",
        "10^3/ul" => "10*3/uL", "10*3/ul" => "10*3/uL", "10³/ul" => "10*3/uL", "ribu/ul" => "10*3/uL", "/ul" => "/uL",
        "10^6/ul" => "10*6/uL", "10*6/ul" => "10*6/uL", "juta/ul" => "10*6/uL",
        "mm/jam" => "mm/h", "mm/h" => "mm/h", "miu/ml" => "m[IU]/mL", "ng/ml" => "ng/mL", "fl" => "fL", "pg" => "pg",
    ];

    /** Jenis spesimen (SNOMED CT) ditebak dari nama LOINC. */
    private const SPECIMENS = [
        "urine" => ["122575003", "Urine specimen"],
        "serum or plasma" => ["119364003", "Serum specimen"],
        "serum" => ["119364003", "Serum specimen"],
        "plasma" => ["119361006", "Plasma specimen"],
        "capillary blood" => ["122554006", "Capillary blood specimen"],
        "blood" => ["119297000", "Blood specimen"],
    ];

    /** Tandai hasil untuk dikirim; job berjalan bila kunjungannya sudah terkirim. */
    public static function queue(MedicalRecordResult $result, bool $resetAttempts = false): bool
    {
        if ($result->satusehat_status === MedicalRecord::SS_SENT || !$result->loinc_code) {
            return false;
        }
        $setting = SatuSehatSetting::current();
        if (!$setting->is_enabled || !$setting->hasCredentials()) {
            return false;
        }

        $result->forceFill([
            "satusehat_status" => MedicalRecord::SS_PENDING,
            "satusehat_queued_at" => now(),
            "satusehat_error" => null,
            ...($resetAttempts ? ["satusehat_attempts" => 0] : []),
        ])->saveQuietly();

        if ($result->medicalRecord?->satusehat_status === MedicalRecord::SS_SENT) {
            SendResultToSatuSehat::dispatch($result->clinic_id, $result->id)->afterCommit();
        }

        return true;
    }

    /** Setelah kunjungan terkirim: kirim semua hasil penunjangnya yang belum terkirim. */
    public static function queueForRecord(MedicalRecord $record): void
    {
        $record->results()
            ->where(fn ($q) => $q->whereNull("satusehat_status")->orWhere("satusehat_status", "!=", MedicalRecord::SS_SENT))
            ->get()
            ->each(fn (MedicalRecordResult $r) => self::queue($r));
    }

    public static function sendFor(int $clinicId, int $resultId): void
    {
        $clinic = Clinic::find($clinicId);
        if ($clinic) {
            CurrentClinic::run($clinic, fn () => (new self())->send($resultId));
        }
    }

    public function send(int $resultId): ?MedicalRecordResult
    {
        $claimed = MedicalRecordResult::whereKey($resultId)
            ->whereIn("satusehat_status", [MedicalRecord::SS_PENDING, MedicalRecord::SS_FAILED])
            ->whereHas("medicalRecord", fn ($q) => $q->where("satusehat_status", MedicalRecord::SS_SENT))
            ->toBase()
            ->update(["satusehat_status" => MedicalRecord::SS_SENDING, "satusehat_queued_at" => now()]);
        if ($claimed === 0) {
            return null;
        }

        $result = MedicalRecordResult::with(["service", "performer", "medicalRecord.patient", "medicalRecord.doctor", "medicalRecord.department"])
            ->findOrFail($resultId);

        try {
            $ids = $this->deliver($result);
            $result->forceFill([
                "satusehat_status" => MedicalRecord::SS_SENT,
                "satusehat_resource_ids" => $ids,
                "satusehat_error" => null,
                "satusehat_sent_at" => now(),
                "satusehat_attempts" => $result->satusehat_attempts + 1,
            ])->saveQuietly();
        } catch (Throwable $e) {
            $result->forceFill([
                "satusehat_status" => MedicalRecord::SS_FAILED,
                "satusehat_error" => $e instanceof SatuSehatException ? $e->getMessage() : "Kesalahan sistem saat mengirim: {$e->getMessage()}",
                "satusehat_attempts" => $result->satusehat_attempts + 1,
            ])->saveQuietly();
            if (!$e instanceof SatuSehatException) {
                report($e);
            }
        }

        return $result;
    }

    /** @return array<string,string> service_request|specimen|observation|diagnostic_report => ID SATUSEHAT */
    private function deliver(MedicalRecordResult $result): array
    {
        $setting = SatuSehatSetting::current();
        if (!$setting->is_enabled) {
            throw new SatuSehatException("Integrasi SATUSEHAT klinik sedang nonaktif.");
        }
        $client = new SatuSehatClient($setting);
        $bundle = $this->bundle($result, $client->organizationId());

        $response = $client->transaction($bundle["bundle"], $result);

        $ids = [];
        foreach ($bundle["bundle"]["entry"] as $i => $entry) {
            $id = $response["entry"][$i]["response"]["resourceID"] ?? null;
            if ($id) {
                $ids[$bundle["keys"][$entry["fullUrl"]]] = $id;
            }
        }
        if (!isset($ids["observation"])) {
            throw new SatuSehatException("SATUSEHAT tidak mengembalikan ID Observation hasil pemeriksaan.");
        }
        return $ids;
    }

    /** @return array{bundle: array, keys: array<string,string>} */
    public function bundle(MedicalRecordResult $result, string $org): array
    {
        $record = $result->medicalRecord;
        if (!$record->satusehat_encounter_id) {
            throw new SatuSehatException("Kunjungan belum terkirim ke SATUSEHAT.");
        }
        $practitionerId = $record->doctor?->satusehat_practitioner_id;
        if (!$practitionerId) {
            throw new SatuSehatException("Dokter kunjungan belum punya ID IHS.");
        }

        $isLab = $result->category === "laboratorium";
        $identifier = "{$record->record_number}-{$result->service_id}";
        $code = $this->concept(self::LOINC, $result->loinc_code, $result->loinc_display ?: $result->service?->name ?: $result->loinc_code);
        $code["text"] = $result->service?->name ?? $result->loinc_display;
        $patient = ["reference" => "Patient/{$record->patient->satusehat_id}", "display" => $record->patient->name];
        $encounter = ["reference" => "Encounter/{$record->satusehat_encounter_id}", "display" => "Kunjungan {$record->record_number}"];
        $doctor = ["reference" => "Practitioner/{$practitionerId}", "display" => $record->doctor->name];
        $observed = Carbon::parse($result->observed_at ?? $result->updated_at ?? now())->toIso8601String();
        $ordered = Carbon::parse($record->created_at ?? $result->created_at ?? now())->min(Carbon::parse($observed))->toIso8601String();

        $keys = [];
        $url = function (string $key) use (&$keys) {
            $u = "urn:uuid:" . Str::uuid();
            $keys[$u] = $key;
            return $u;
        };
        $entries = [];

        $requestUrl = $url("service_request");
        $entries[] = $this->entry($requestUrl, "ServiceRequest", [
            "resourceType" => "ServiceRequest",
            "identifier" => [["system" => "http://sys-ids.kemkes.go.id/servicerequest/{$org}", "value" => $identifier]],
            "status" => "active",
            "intent" => "original-order",
            "priority" => "routine",
            "category" => [$isLab
                ? $this->concept(self::SNOMED, "108252007", "Laboratory procedure")
                : $this->concept(self::SNOMED, "363679005", "Imaging")],
            "code" => $code,
            "subject" => $patient,
            "encounter" => $encounter,
            "occurrenceDateTime" => $ordered,
            "authoredOn" => $ordered,
            "requester" => $doctor,
            "performer" => [$doctor],
        ]);

        $specimenUrl = null;
        if ($isLab) {
            [$specimenCode, $specimenName] = $this->specimen($result->loinc_display);
            $specimenUrl = $url("specimen");
            $entries[] = $this->entry($specimenUrl, "Specimen", [
                "resourceType" => "Specimen",
                "identifier" => [["system" => "http://sys-ids.kemkes.go.id/specimen/{$org}", "value" => $identifier, "assigner" => ["reference" => "Organization/{$org}"]]],
                "status" => "available",
                "type" => $this->concept(self::SNOMED, $specimenCode, $specimenName),
                "collection" => ["collectedDateTime" => $ordered],
                "subject" => $patient,
                "request" => [["reference" => $requestUrl]],
                "receivedTime" => $ordered,
            ]);
        }

        $observationUrl = $url("observation");
        $observation = [
            "resourceType" => "Observation",
            "identifier" => [["system" => "http://sys-ids.kemkes.go.id/observation/{$org}", "value" => $identifier]],
            "status" => "final",
            "category" => [$isLab
                ? $this->concept("http://terminology.hl7.org/CodeSystem/observation-category", "laboratory", "Laboratory")
                : $this->concept("http://terminology.hl7.org/CodeSystem/observation-category", "imaging", "Imaging")],
            "code" => $code,
            "subject" => $patient,
            "encounter" => $encounter,
            "effectiveDateTime" => $observed,
            "issued" => $observed,
            "performer" => [$doctor, ["reference" => "Organization/{$org}"]],
            "basedOn" => [["reference" => $requestUrl]],
            ...$this->value($result),
        ];
        if ($specimenUrl) {
            $observation["specimen"] = ["reference" => $specimenUrl];
        }
        if ($result->interpretation && isset(\App\Models\MedicalRecordResult::INTERPRETATIONS[$result->interpretation])) {
            $observation["interpretation"] = [$this->concept(
                "http://terminology.hl7.org/CodeSystem/v3-ObservationInterpretation",
                $result->interpretation,
                ["N" => "Normal", "H" => "High", "L" => "Low", "A" => "Abnormal"][$result->interpretation],
            )];
        }
        if ($result->reference_range) {
            $observation["referenceRange"] = [["text" => $result->reference_range]];
        }
        $entries[] = $this->entry($observationUrl, "Observation", $observation);

        $report = [
            "resourceType" => "DiagnosticReport",
            "identifier" => [["system" => "http://sys-ids.kemkes.go.id/diagnostic/{$org}/" . ($isLab ? "lab" : "rad"), "use" => "official", "value" => $identifier]],
            "status" => "final",
            "category" => [$isLab
                ? $this->concept("http://terminology.hl7.org/CodeSystem/v2-0074", "LAB", "Laboratory")
                : $this->concept("http://terminology.hl7.org/CodeSystem/v2-0074", "RAD", "Radiology")],
            "code" => $code,
            "subject" => $patient,
            "encounter" => $encounter,
            "effectiveDateTime" => $observed,
            "issued" => $observed,
            "performer" => [$doctor, ["reference" => "Organization/{$org}"]],
            "result" => [["reference" => $observationUrl]],
            "basedOn" => [["reference" => $requestUrl]],
        ];
        if ($specimenUrl) {
            $report["specimen"] = [["reference" => $specimenUrl]];
        }
        if ($result->conclusion) {
            $report["conclusion"] = $result->conclusion;
        }
        $entries[] = $this->entry($url("diagnostic_report"), "DiagnosticReport", $report);

        return ["bundle" => ["resourceType" => "Bundle", "type" => "transaction", "entry" => $entries], "keys" => $keys];
    }

    /** valueQuantity bila angka dengan satuan UCUM yang dikenal, selain itu valueString. */
    private function value(MedicalRecordResult $result): array
    {
        $raw = trim((string) $result->value);
        $number = str_replace(",", ".", $raw);
        $ucum = self::UCUM_UNITS[strtolower(trim((string) $result->unit))] ?? null;

        if ($raw !== "" && is_numeric($number) && $ucum) {
            return ["valueQuantity" => ["value" => (float) $number, "unit" => $result->unit, "system" => self::UCUM, "code" => $ucum]];
        }
        $text = trim($raw . ($result->unit && $raw !== "" ? " {$result->unit}" : ""));
        return ["valueString" => $text !== "" ? $text : ($result->conclusion ?: "-")];
    }

    /** @return array{0:string,1:string} */
    private function specimen(?string $loincDisplay): array
    {
        $display = strtolower((string) $loincDisplay);
        foreach (self::SPECIMENS as $needle => $specimen) {
            if (str_contains($display, $needle)) {
                return $specimen;
            }
        }
        return self::SPECIMENS["blood"];
    }

    private function entry(string $fullUrl, string $type, array $resource): array
    {
        return ["fullUrl" => $fullUrl, "resource" => $resource, "request" => ["method" => "POST", "url" => $type]];
    }

    private function concept(string $system, string $code, string $display): array
    {
        return ["coding" => [["system" => $system, "code" => $code, "display" => $display]]];
    }
}
