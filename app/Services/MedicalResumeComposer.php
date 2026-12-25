<?php

namespace App\Services;

use App\Models\Admission;
use App\Models\ClinicSetting;
use App\Models\MedicalRecord;
use App\Models\Patient;
use App\Models\Prescription;
use App\Support\CurrentClinic;

/**
 * Menyusun isi resume medis dari rekam medis atau rawat inap.
 * Bagian "editable" boleh dirapikan dokter sebelum tanda tangan; sisanya
 * selalu diambil dari data klinik.
 */
class MedicalResumeComposer
{
    /** Kolom yang boleh diubah dokter sebelum tanda tangan. */
    public const EDITABLE = ["anamnesis", "findings", "treatment", "condition", "advice", "follow_up_date"];

    public function forRecord(MedicalRecord $record): array
    {
        $record->loadMissing(["patient", "department", "doctor", "diagnoses", "services", "results", "prescriptions.items"]);

        $diagnoses = $record->diagnoses
            ->sortBy(fn ($d) => $d->diagnosis_type === "primary" ? 0 : 1)
            ->map(fn ($d) => [
                "code" => $d->icd_code,
                "name" => $d->icd_name ?: $d->notes,
                "primary" => $d->diagnosis_type === "primary",
            ])->values()->all();
        if (!$diagnoses && ($text = $this->text($record->diagnosis, $record->soap_assessment))) {
            $diagnoses = [["code" => null, "name" => $text, "primary" => true]];
        }

        $medicines = $record->prescriptions
            ->reject(fn (Prescription $p) => $p->status === "cancelled")
            ->flatMap->items
            ->map(fn ($i) => [
                "name" => $i->medicine_name,
                "quantity" => $i->quantity,
                "usage" => implode(", ", array_filter([
                    $i->dosage, $i->frequency, $i->duration ? "selama {$i->duration}" : null, $i->instructions,
                ])),
            ])->values()->all();

        return [
            "clinic" => $this->clinic(),
            "patient" => $this->patient($record->patient),
            "visit" => [
                "number" => $record->record_number,
                "date" => $record->visit_date?->toDateString(),
                "unit" => $record->department?->name,
                "doctor" => $record->doctor?->name,
                "online" => $record->visit_channel === "telemedicine",
            ],
            "allergies" => $this->text($record->allergy_notes, $record->patient?->allergies),
            "vitals" => $this->vitals($record, $record->weight, $record->height),
            "diagnoses" => $diagnoses,
            "procedures" => $record->services
                ->reject(fn ($s) => $s->notes === "Layanan konsultasi otomatis")
                ->map(fn ($s) => ["name" => $s->service_name, "quantity" => $s->quantity])->values()->all(),
            "results" => $record->results->map(fn ($r) => [
                "name" => $r->loinc_display ?: $r->category,
                "value" => trim("{$r->value} {$r->unit}") ?: $r->conclusion,
                "reference" => $r->reference_range,
            ])->values()->all(),
            "medicines" => $medicines,
            "anamnesis" => $this->text($record->soap_subjective)
                ?? $this->join($record->chief_complaint, $record->present_illness),
            "findings" => $this->text($record->physical_examination, $record->soap_objective),
            "treatment" => $this->join($record->treatment, $record->treatment_notes),
            "condition" => null,
            "advice" => $this->text($record->recommendations, $record->soap_plan),
            "follow_up_date" => $record->follow_up_date?->toDateString(),
        ];
    }

    public function forAdmission(Admission $admission): array
    {
        $admission->loadMissing(["patient", "doctor", "stays", "notes", "charges"]);
        $lastNote = $admission->notes->first();
        $lastStay = $admission->stays->last();
        $lastVitals = $admission->notes->first(fn ($n) => $n->heart_rate || $n->blood_pressure_systolic || $n->temperature);

        $diagnoses = [];
        if ($text = $this->text($admission->discharge_diagnosis, $admission->admission_diagnosis)) {
            $diagnoses[] = ["code" => null, "name" => $text, "primary" => true];
        }

        $sum = fn (string $type) => $admission->charges->where("item_type", $type)
            ->groupBy("item_name")
            ->map(fn ($rows, $name) => ["name" => (string) $name, "quantity" => 0 + $rows->sum("quantity"), "usage" => ""])
            ->values()->all();

        return [
            "clinic" => $this->clinic(),
            "patient" => $this->patient($admission->patient),
            "visit" => [
                "number" => $admission->admission_number,
                "date" => $admission->admitted_at?->toDateString(),
                "end_date" => $admission->discharged_at?->toDateString(),
                "unit" => $lastStay ? "{$lastStay->room_name} – bed {$lastStay->bed_code}" : null,
                "doctor" => $admission->doctor?->name,
                "online" => false,
                "admission_diagnosis" => $admission->admission_diagnosis,
            ],
            "allergies" => $this->text($admission->patient?->allergies),
            "vitals" => $lastVitals ? $this->vitals($lastVitals) : [],
            "diagnoses" => $diagnoses,
            "procedures" => $sum("service"),
            "results" => [],
            "medicines" => $sum("medicine"),
            "anamnesis" => $this->join($admission->admission_diagnosis, $admission->admission_notes),
            "findings" => $this->text($lastNote?->objective),
            "treatment" => $this->text($lastNote?->assessment),
            "condition" => Admission::DISCHARGE_TYPES[$admission->discharge_type] ?? null,
            "advice" => $this->text($admission->discharge_notes, $lastNote?->plan),
            "follow_up_date" => null,
        ];
    }

    private function clinic(): array
    {
        $s = ClinicSetting::getInstance();

        return [
            "name" => $s->name !== "Klinik Anda" ? $s->name : (CurrentClinic::get()?->name ?? $s->name),
            "address" => $s->full_address ?: null,
            "phone" => $s->phone,
            "email" => $s->email,
            "license_number" => $s->license_number,
        ];
    }

    private function patient(?Patient $p): array
    {
        return [
            "name" => $p?->name,
            "medical_record_number" => $p?->medical_record_number,
            "birth_date" => $p?->birth_date?->toDateString(),
            "gender" => $p?->gender_label,
            "address" => $p?->full_address ?: null,
        ];
    }

    /** @return array<int, array{label: string, value: string}> */
    private function vitals(object $v, mixed $weight = null, mixed $height = null): array
    {
        $bp = $v->blood_pressure_systolic && $v->blood_pressure_diastolic
            ? "{$v->blood_pressure_systolic}/{$v->blood_pressure_diastolic} mmHg" : null;
        $rows = [
            "Tekanan darah" => $bp,
            "Nadi" => $v->heart_rate ? "{$v->heart_rate} x/menit" : null,
            "Napas" => $v->respiratory_rate ? "{$v->respiratory_rate} x/menit" : null,
            "Suhu" => $v->temperature ? "{$v->temperature} °C" : null,
            "SpO2" => $v->oxygen_saturation ? "{$v->oxygen_saturation}%" : null,
            "Berat" => $weight ? (float) $weight . " kg" : null,
            "Tinggi" => $height ? (float) $height . " cm" : null,
        ];

        return collect($rows)->filter()->map(fn ($value, $label) => compact("label", "value"))->values()->all();
    }

    /** Teks pertama yang tidak kosong. */
    private function text(?string ...$values): ?string
    {
        foreach ($values as $value) {
            if (trim((string) $value) !== "") {
                return trim((string) $value);
            }
        }
        return null;
    }

    private function join(?string ...$values): ?string
    {
        return implode("\n", array_filter(array_map(fn ($v) => trim((string) $v), $values))) ?: null;
    }
}
