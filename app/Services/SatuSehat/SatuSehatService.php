<?php

namespace App\Services\SatuSehat;

use App\Models\Department;
use App\Models\Patient;
use App\Models\SatuSehatSetting;
use App\Models\User;

/**
 * Operasi SATUSEHAT tahap 1 untuk klinik aktif:
 * tes koneksi, cari ID IHS pasien & dokter lewat NIK, daftarkan poli (Location).
 */
class SatuSehatService
{
    public const FOUND = "found";
    public const NOT_FOUND = "not_found";
    public const INVALID_NIK = "invalid_nik";

    public function __construct(private readonly SatuSehatClient $client)
    {
    }

    public static function forCurrentClinic(): self
    {
        return new self(new SatuSehatClient(SatuSehatSetting::current()));
    }

    /** Ambil data Organization klinik; berhasil = kredensial & organization ID benar. */
    public function testConnection(): string
    {
        $org = $this->client->get("Organization/{$this->client->organizationId()}", [], "test");
        return $org["name"] ?? $this->client->organizationId();
    }

    /** @return array{status:string, ihs_id:?string} */
    public function syncPatient(Patient $patient): array
    {
        $result = $this->lookupByNik("Patient", $patient->nik, $patient);
        if ($result["status"] === self::FOUND) {
            $patient->forceFill(["satusehat_id" => $result["ihs_id"]])->saveQuietly();
        }
        return $result;
    }

    /** @return array{status:string, ihs_id:?string} */
    public function syncPractitioner(User $doctor): array
    {
        $result = $this->lookupByNik("Practitioner", $doctor->nik, $doctor);
        if ($result["status"] === self::FOUND) {
            $doctor->forceFill(["satusehat_practitioner_id" => $result["ihs_id"]])->saveQuietly();
        }
        return $result;
    }

    /** Daftarkan poli sebagai Location (baru), atau perbarui yang sudah terdaftar. */
    public function syncLocation(Department $department): string
    {
        $orgId = $this->client->organizationId();
        $body = [
            "resourceType" => "Location",
            "identifier" => [[
                "system" => "http://sys-ids.kemkes.go.id/location/{$orgId}",
                "value" => $department->code,
            ]],
            "status" => $department->is_active ? "active" : "inactive",
            "name" => $department->name,
            "description" => $department->description ?: $department->name,
            "mode" => "instance",
            "physicalType" => [
                "coding" => [[
                    "system" => "http://terminology.hl7.org/CodeSystem/location-physical-type",
                    "code" => "ro",
                    "display" => "Room",
                ]],
            ],
            "managingOrganization" => ["reference" => "Organization/{$orgId}"],
        ];

        if ($department->satusehat_location_id) {
            $this->client->put(
                "Location/{$department->satusehat_location_id}",
                ["id" => $department->satusehat_location_id, ...$body],
                "update",
                $department,
            );
            return $department->satusehat_location_id;
        }

        // Sudah pernah terdaftar (mis. ID-nya hilang saat proses terputus)? Pakai yang ada.
        $existing = $this->client->get("Location", [
            "identifier" => "http://sys-ids.kemkes.go.id/location/{$orgId}|{$department->code}",
        ], "lookup", $department);
        $id = $existing["entry"][0]["resource"]["id"] ?? null;

        if ($id) {
            $department->forceFill(["satusehat_location_id" => $id])->saveQuietly();
            return $id;
        }

        $created = $this->client->post("Location", $body, "create", $department);
        $id = $created["id"] ?? throw new SatuSehatException("SATUSEHAT tidak mengembalikan ID Location.");
        $department->forceFill(["satusehat_location_id" => $id])->saveQuietly();

        return $id;
    }

    /**
     * Ambil kembali kunjungan dari SATUSEHAT (bukti data tersimpan di sana):
     * Encounter beserta Condition & Observation yang merujuk ke sana.
     */
    public function fetchEncounter(string $encounterId, $subject = null): array
    {
        $encounter = $this->client->get("Encounter/{$encounterId}", [], "read", $subject);
        $conditions = $this->client->get("Condition", ["encounter" => $encounterId], "read", $subject);
        $observations = $this->client->get("Observation", ["encounter" => $encounterId], "read", $subject);

        $coding = fn (?array $concept) => $concept["coding"][0] ?? [];
        $ref = fn (?array $r) => $r ? ["reference" => $r["reference"] ?? null, "display" => $r["display"] ?? null] : null;
        $resources = fn (array $bundle) => collect($bundle["entry"] ?? [])->pluck("resource")->filter();

        return [
            "encounter" => [
                "id" => $encounter["id"] ?? $encounterId,
                "identifier" => $encounter["identifier"][0]["value"] ?? null,
                "status" => $encounter["status"] ?? null,
                "class" => $encounter["class"]["display"] ?? ($encounter["class"]["code"] ?? null),
                "period_start" => $encounter["period"]["start"] ?? null,
                "period_end" => $encounter["period"]["end"] ?? null,
                "patient" => $ref($encounter["subject"] ?? null),
                "practitioner" => $ref($encounter["participant"][0]["individual"] ?? null),
                "location" => $ref($encounter["location"][0]["location"] ?? null),
                "organization" => $encounter["serviceProvider"]["reference"] ?? null,
                "last_updated" => $encounter["meta"]["lastUpdated"] ?? null,
            ],
            "conditions" => $resources($conditions)->map(fn ($c) => [
                "id" => $c["id"] ?? null,
                "code" => $coding($c["code"] ?? null)["code"] ?? null,
                "display" => $coding($c["code"] ?? null)["display"] ?? null,
                "clinical_status" => $coding($c["clinicalStatus"] ?? null)["code"] ?? null,
                "recorded_date" => $c["recordedDate"] ?? null,
            ])->values()->all(),
            "observations" => $resources($observations)->map(fn ($o) => [
                "id" => $o["id"] ?? null,
                "code" => $coding($o["code"] ?? null)["code"] ?? null,
                "display" => $coding($o["code"] ?? null)["display"] ?? null,
                "value" => $o["valueQuantity"]["value"] ?? null,
                "unit" => $o["valueQuantity"]["unit"] ?? null,
                "effective" => $o["effectiveDateTime"] ?? null,
            ])->values()->all(),
            "environment" => SatuSehatSetting::current()->environment,
        ];
    }

    public static function isValidNik(?string $nik): bool
    {
        return $nik !== null && preg_match('/^\d{16}$/', $nik) === 1;
    }

    /** @return array{status:string, ihs_id:?string} */
    private function lookupByNik(string $resource, ?string $nik, $subject): array
    {
        if (!self::isValidNik($nik)) {
            return ["status" => self::INVALID_NIK, "ihs_id" => null];
        }

        $bundle = $this->client->get($resource, [
            "identifier" => config("satusehat.nik_system") . "|{$nik}",
        ], "lookup", $subject);

        $id = $bundle["entry"][0]["resource"]["id"] ?? null;

        return $id
            ? ["status" => self::FOUND, "ihs_id" => $id]
            : ["status" => self::NOT_FOUND, "ihs_id" => null];
    }
}
