<?php

namespace App\Services\SatuSehat;

use App\Models\IcdCode;
use App\Models\MedicalRecord;
use App\Models\Medicine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Menyusun Bundle transaksi FHIR untuk satu kunjungan rawat jalan:
 * Encounter + Condition (diagnosis ICD-10) + Observation (tanda vital)
 * + Procedure (ICD-9-CM) + Medication & MedicationRequest (resep, kode KFA).
 *
 * Referensi antar-resource memakai urn:uuid, jadi SATUSEHAT menyimpan
 * semuanya sekaligus atau menolak semuanya.
 */
class EncounterBundleBuilder
{
    private const LOINC = "http://loinc.org";
    private const UCUM = "http://unitsofmeasure.org";

    /**
     * Tanda vital: kolom rekam medis => [LOINC, nama, satuan, kode UCUM].
     */
    private const VITALS = [
        "blood_pressure_systolic" => ["8480-6", "Systolic blood pressure", "mm[Hg]", "mm[Hg]"],
        "blood_pressure_diastolic" => ["8462-4", "Diastolic blood pressure", "mm[Hg]", "mm[Hg]"],
        "heart_rate" => ["8867-4", "Heart rate", "beats/minute", "/min"],
        "respiratory_rate" => ["9279-1", "Respiratory rate", "breaths/minute", "/min"],
        "temperature" => ["8310-5", "Body temperature", "C", "Cel"],
        "oxygen_saturation" => ["59408-5", "Oxygen saturation in Arterial blood by Pulse oximetry", "%", "%"],
        "weight" => ["29463-7", "Body weight", "kg", "kg"],
        "height" => ["8302-2", "Body height", "cm", "cm"],
    ];

    /** @var array<string, string> fullUrl => jenis isi, untuk memetakan ID hasil */
    private array $map = [];

    public function __construct(
        private readonly MedicalRecord $record,
        private readonly string $organizationId,
        private readonly string $patientId,
        private readonly string $practitionerId,
        private readonly string $locationId,
    ) {
    }

    public function build(): array
    {
        $record = $this->record;
        [$arrived, $started, $finished] = $this->timeline();

        $encounterUrl = $this->uuid("encounter");
        $patientRef = ["reference" => "Patient/{$this->patientId}", "display" => $record->patient->name];
        $practitionerRef = ["reference" => "Practitioner/{$this->practitionerId}", "display" => $record->doctor->name];

        $entries = [];
        $diagnoses = [];
        $rank = 1;

        foreach ($this->icd10Diagnoses() as $diagnosis) {
            $url = $this->uuid("condition:{$diagnosis->id}");
            $display = $diagnosis->icd_name ?: $diagnosis->icd_code;
            $entries[] = $this->entry($url, "Condition", [
                "resourceType" => "Condition",
                "clinicalStatus" => $this->concept("http://terminology.hl7.org/CodeSystem/condition-clinical", "active", "Active"),
                "category" => [$this->concept("http://terminology.hl7.org/CodeSystem/condition-category", "encounter-diagnosis", "Encounter Diagnosis")],
                "code" => $this->concept("http://hl7.org/fhir/sid/icd-10", $diagnosis->icd_code, $display),
                "subject" => $patientRef,
                "encounter" => ["reference" => $encounterUrl],
                "recordedDate" => $finished,
            ]);
            $diagnoses[] = [
                "condition" => ["reference" => $url, "display" => $display],
                "use" => $this->concept("http://terminology.hl7.org/CodeSystem/diagnosis-role", "DD", "Discharge diagnosis"),
                "rank" => $rank++,
            ];
        }

        foreach (self::VITALS as $column => [$code, $name, $unit, $ucum]) {
            $value = $record->{$column};
            if ($value === null || $value === "" || (float) $value <= 0) {
                continue;
            }
            $entries[] = $this->entry($this->uuid("observation:{$column}"), "Observation", [
                "resourceType" => "Observation",
                "status" => "final",
                "category" => [$this->concept("http://terminology.hl7.org/CodeSystem/observation-category", "vital-signs", "Vital Signs")],
                "code" => $this->concept(self::LOINC, $code, $name),
                "subject" => $patientRef,
                "performer" => [["reference" => "Practitioner/{$this->practitionerId}"]],
                "encounter" => ["reference" => $encounterUrl, "display" => "Kunjungan {$record->record_number}"],
                "effectiveDateTime" => $started,
                "issued" => $finished,
                "valueQuantity" => [
                    "value" => (float) $value,
                    "unit" => $unit,
                    "system" => self::UCUM,
                    "code" => $ucum,
                ],
            ]);
        }

        // Tindakan (ICD-9-CM)
        foreach ($this->procedureDiagnoses() as $procedure) {
            $entries[] = $this->entry($this->uuid("procedure:{$procedure->id}"), "Procedure", [
                "resourceType" => "Procedure",
                "status" => "completed",
                "code" => $this->concept("http://hl7.org/fhir/sid/icd-9-cm", $procedure->icd_code, $procedure->icd_name ?: $procedure->icd_code),
                "subject" => $patientRef,
                "encounter" => ["reference" => $encounterUrl],
                "performedPeriod" => ["start" => $started, "end" => $finished],
                "performer" => [["actor" => $practitionerRef]],
            ]);
        }

        // Resep: Medication (kode KFA) + MedicationRequest per item
        foreach ($this->prescriptionItems() as [$prescription, $item, $medicine]) {
            $rxNumber = $prescription->prescription_number ?: "RX-{$prescription->id}";
            $medicationUrl = $this->uuid("medication:{$item->id}");
            $entries[] = $this->entry($medicationUrl, "Medication", [
                "resourceType" => "Medication",
                "meta" => ["profile" => ["https://fhir.kemkes.go.id/r4/StructureDefinition/Medication"]],
                "identifier" => [[
                    "system" => "http://sys-ids.kemkes.go.id/medication/{$this->organizationId}",
                    "use" => "official",
                    "value" => "{$rxNumber}-{$item->id}",
                ]],
                "code" => $this->concept(config("satusehat.kfa_system"), $medicine->kfa_code, $medicine->kfa_name ?: $medicine->name),
                "status" => "active",
                "extension" => [[
                    "url" => "https://fhir.kemkes.go.id/r4/StructureDefinition/MedicationType",
                    "valueCodeableConcept" => $this->concept("http://terminology.kemkes.go.id/CodeSystem/medication-type", "NC", "Non-compound"),
                ]],
            ]);

            $instruction = trim(implode(" ", array_filter([$item->dosage, $item->frequency, $item->duration, $item->instructions])));
            $entries[] = $this->entry($this->uuid("medication_request:{$item->id}"), "MedicationRequest", [
                "resourceType" => "MedicationRequest",
                "identifier" => [
                    ["system" => "http://sys-ids.kemkes.go.id/prescription/{$this->organizationId}", "use" => "official", "value" => $rxNumber],
                    ["system" => "http://sys-ids.kemkes.go.id/prescription-item/{$this->organizationId}", "use" => "official", "value" => "{$rxNumber}-{$item->id}"],
                ],
                "status" => "completed",
                "intent" => "order",
                "priority" => "routine",
                "category" => [$this->concept("http://terminology.hl7.org/CodeSystem/medicationrequest-category", "outpatient", "Outpatient")],
                "medicationReference" => ["reference" => $medicationUrl, "display" => $medicine->kfa_name ?: $medicine->name],
                "subject" => $patientRef,
                "encounter" => ["reference" => $encounterUrl],
                "authoredOn" => $finished,
                "requester" => $practitionerRef,
                "dosageInstruction" => [["sequence" => 1, "text" => $instruction ?: "Sesuai petunjuk dokter"]],
                ...$this->dispenseRequest((int) $item->quantity, $medicine->unit),
            ]);
        }

        $encounter = [
            "resourceType" => "Encounter",
            "identifier" => [[
                "system" => "http://sys-ids.kemkes.go.id/encounter/{$this->organizationId}",
                "value" => $record->record_number,
            ]],
            "status" => "finished",
            "class" => [
                "system" => "http://terminology.hl7.org/CodeSystem/v3-ActCode",
                "code" => "AMB",
                "display" => "ambulatory",
            ],
            "subject" => $patientRef,
            "participant" => [[
                "type" => [$this->concept("http://terminology.hl7.org/CodeSystem/v3-ParticipationType", "ATND", "attender")],
                "individual" => $practitionerRef,
            ]],
            "period" => ["start" => $arrived, "end" => $finished],
            "location" => [[
                "location" => ["reference" => "Location/{$this->locationId}", "display" => $record->department->name],
            ]],
            "statusHistory" => [
                ["status" => "arrived", "period" => ["start" => $arrived, "end" => $started]],
                ["status" => "in-progress", "period" => ["start" => $started, "end" => $finished]],
                ["status" => "finished", "period" => ["start" => $finished, "end" => $finished]],
            ],
            "serviceProvider" => ["reference" => "Organization/{$this->organizationId}"],
        ];
        if (!$diagnoses) {
            throw new SatuSehatException("Kunjungan belum punya diagnosis ICD-10. Isi diagnosis lalu kirim ulang.");
        }
        $encounter["diagnosis"] = $diagnoses;

        array_unshift($entries, $this->entry($encounterUrl, "Encounter", $encounter));

        return [
            "resourceType" => "Bundle",
            "type" => "transaction",
            "entry" => $entries,
        ];
    }

    /** fullUrl => kunci isi (encounter, condition:{id}, observation:{kolom}). */
    public function entryKeys(): array
    {
        return $this->map;
    }

    /**
     * Waktu datang, mulai diperiksa, dan selesai (ISO-8601, urut naik).
     *
     * @return array{0:string,1:string,2:string}
     */
    private function timeline(): array
    {
        $record = $this->record;
        $queue = $record->queue;

        $finished = $record->completed_at ?? $queue?->completed_at ?? $record->updated_at ?? now();
        $arrived = $queue?->created_at ?? $record->created_at ?? $finished;
        $started = $queue?->started_at ?? $queue?->called_at ?? $record->created_at ?? $arrived;

        $arrived = Carbon::parse($arrived);
        $started = Carbon::parse($started)->max($arrived);
        $finished = Carbon::parse($finished)->max($started);

        return [$arrived->toIso8601String(), $started->toIso8601String(), $finished->toIso8601String()];
    }

    /** @var string[] Catatan data yang tidak ikut terkirim (mis. obat tanpa kode KFA). */
    private array $warnings = [];

    public function warnings(): array
    {
        return $this->warnings;
    }

    /** Kode ICD-9-CM pada diagnosis = tindakan (Procedure). */
    private function procedureDiagnoses()
    {
        $diagnoses = $this->record->diagnoses->filter(fn ($d) => filled($d->icd_code));
        $codes = IcdCode::query()
            ->where("type", IcdCode::TYPE_ICD9CM)
            ->whereIn("code", $diagnoses->pluck("icd_code"))
            ->pluck("code")
            ->all();

        return $diagnoses->filter(fn ($d) => in_array($d->icd_code, $codes, true))->values();
    }

    /** Item resep (resep tidak dibatalkan) beserta obat masternya. */
    private function prescriptionItems(): array
    {
        $rows = [];
        foreach ($this->record->prescriptions->where("status", "!=", "cancelled") as $prescription) {
            foreach ($prescription->items as $item) {
                $medicine = $item->medicine ?? Medicine::where("name", $item->medicine_name)->first();
                if (!$medicine?->kfa_code) {
                    $this->warnings[] = "Obat \"{$item->medicine_name}\" belum punya kode KFA, tidak dikirim.";
                    continue;
                }
                $rows[] = [$prescription, $item, $medicine];
            }
        }
        return $rows;
    }

    /** Diagnosis ICD-10 saja; kode ICD-9-CM (tindakan) dikirim sebagai Procedure. */
    private function icd10Diagnoses()
    {
        $diagnoses = $this->record->diagnoses
            ->filter(fn ($d) => filled($d->icd_code))
            ->sortBy(fn ($d) => $d->diagnosis_type === "primary" ? 0 : 1)
            ->values();

        $procedureCodes = IcdCode::query()
            ->where("type", IcdCode::TYPE_ICD9CM)
            ->whereIn("code", $diagnoses->pluck("icd_code"))
            ->pluck("code")
            ->all();

        return $diagnoses->reject(fn ($d) => in_array($d->icd_code, $procedureCodes, true))->values();
    }

    private function uuid(string $key): string
    {
        $url = "urn:uuid:" . Str::uuid();
        $this->map[$url] = $key;
        return $url;
    }

    private function entry(string $fullUrl, string $type, array $resource): array
    {
        return [
            "fullUrl" => $fullUrl,
            "resource" => $resource,
            "request" => ["method" => "POST", "url" => $type],
        ];
    }

    /** Bentuk sediaan (HL7 v3 orderableDrugForm) dari satuan obat master. */
    private const DRUG_FORMS = [
        "tablet" => ["TAB", "Tablet"],
        "tab" => ["TAB", "Tablet"],
        "kaplet" => ["TAB", "Tablet"],
        "kapsul" => ["CAP", "Capsule"],
        "capsule" => ["CAP", "Capsule"],
        "sirup" => ["SYRUP", "Syrup"],
        "syrup" => ["SYRUP", "Syrup"],
        "salep" => ["OINT", "Ointment"],
        "krim" => ["CRM", "Cream"],
        "cream" => ["CRM", "Cream"],
        "suppositoria" => ["SUPP", "Suppository"],
        "suspensi" => ["SUSP", "Suspension"],
        "injeksi" => ["INJ", "Injection"],
        "ampul" => ["INJ", "Injection"],
        "vial" => ["INJ", "Injection"],
    ];

    /** Jumlah obat diminta; hanya dikirim bila satuannya bisa dipetakan ke kode resmi. */
    public static function quantity(int $quantity, ?string $unit): ?array
    {
        $form = self::DRUG_FORMS[strtolower(trim((string) $unit))] ?? null;
        if (!$form || $quantity <= 0) {
            return null;
        }
        return [
            "value" => $quantity,
            "unit" => $form[0],
            "system" => "http://terminology.hl7.org/CodeSystem/v3-orderableDrugForm",
            "code" => $form[0],
        ];
    }

    private function dispenseRequest(int $quantity, ?string $unit): array
    {
        $q = self::quantity($quantity, $unit);
        return $q ? ["dispenseRequest" => ["quantity" => $q]] : [];
    }

    private function concept(string $system, string $code, string $display): array
    {
        return ["coding" => [["system" => $system, "code" => $code, "display" => $display]]];
    }
}
