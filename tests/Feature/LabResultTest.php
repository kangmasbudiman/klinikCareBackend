<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordResult;
use App\Models\MedicalRecordService;
use App\Models\Patient;
use App\Models\Queue;
use App\Models\SatuSehatSetting;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Hasil pemeriksaan penunjang & pengirimannya ke SATUSEHAT. */
class LabResultTest extends TestCase
{
    use RefreshDatabase;

    private const STG = "https://api-satusehat-stg.dto.kemkes.go.id";
    private const FHIR = self::STG . "/fhir-r4/v1";

    private User $doctor;
    private Department $department;
    private Patient $patient;
    private Service $glucose;
    private Service $xray;
    /** @var array<int, array> bundle yang dikirim, berurutan */
    private array $bundles = [];
    private bool $failing = false;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->doctor = User::factory()->create([
            "role" => User::ROLE_DOKTER, "is_active" => true, "nik" => "7209061211900001", "satusehat_practitioner_id" => "PRAC-1",
        ]);
        $this->department = Department::forceCreate(["code" => "UMUM", "name" => "Poli Umum", "satusehat_location_id" => "LOC-1"]);
        $this->patient = Patient::create([
            "medical_record_number" => "RM-1", "name" => "Budi", "birth_date" => "1990-01-01",
            "gender" => "male", "nik" => "9271060312000001", "satusehat_id" => "P-1",
        ]);
        $this->glucose = Service::forceCreate([
            "code" => "LAB-1", "name" => "Cek Gula Darah", "category" => "laboratorium", "base_price" => 1, "duration" => 15,
            "loinc_code" => "2345-7", "loinc_display" => "Glucose [Mass/volume] in Serum or Plasma",
        ]);
        $this->xray = Service::forceCreate([
            "code" => "RAD-1", "name" => "Rontgen Dada", "category" => "radiologi", "base_price" => 1, "duration" => 15,
            "loinc_code" => "36643-5", "loinc_display" => "XR Chest 2 Views",
        ]);
        SatuSehatSetting::current()->fill([
            "client_id" => "cid", "client_secret" => "rahasia", "organization_id" => "ORG-1", "is_enabled" => true,
        ])->save();
        $this->fakeSatuSehat();
    }

    private function fakeSatuSehat(): void
    {
        Http::fake([
            self::STG . "/oauth2/v1/accesstoken*" => Http::response(["access_token" => "tok", "expires_in" => 3599]),
            self::FHIR => function (Request $request) {
                $this->bundles[] = $request->data();
                if ($this->failing) {
                    return Http::response(["resourceType" => "OperationOutcome", "issue" => [["severity" => "error", "code" => "invalid", "details" => ["text" => "ditolak"]]]], 400);
                }
                $entries = collect($request->data()["entry"])->map(fn ($e, $i) => ["response" => [
                    "status" => "201 Created",
                    "resourceType" => $e["resource"]["resourceType"],
                    "resourceID" => strtolower($e["resource"]["resourceType"]) . "-{$i}",
                ]]);
                return Http::response(["resourceType" => "Bundle", "type" => "transaction-response", "entry" => $entries->all()]);
            },
        ]);
    }

    /** Kunjungan berjalan dengan diagnosis + layanan lab & radiologi. */
    private function record(): MedicalRecord
    {
        $queue = Queue::forceCreate([
            "queue_number" => 1, "queue_code" => "A-001", "queue_date" => now()->toDateString(),
            "department_id" => $this->department->id, "patient_id" => $this->patient->id,
            "status" => "in_service", "started_at" => now()->subMinutes(10),
        ]);
        $record = MedicalRecord::create([
            "record_number" => "MR-L-1", "queue_id" => $queue->id, "patient_id" => $this->patient->id,
            "department_id" => $this->department->id, "doctor_id" => $this->doctor->id,
            "visit_date" => now()->toDateString(), "status" => "in_progress",
        ]);
        $record->diagnoses()->create(["icd_code" => "E11.9", "icd_name" => "DM tipe 2", "diagnosis_type" => "primary"]);
        foreach ([$this->glucose, $this->xray] as $service) {
            MedicalRecordService::create(["medical_record_id" => $record->id, "service_id" => $service->id, "service_name" => $service->name, "quantity" => 1, "unit_price" => 1]);
        }
        return $record;
    }

    private function resource(array $bundle, string $type): ?array
    {
        return collect($bundle["entry"])->firstWhere("resource.resourceType", $type)["resource"] ?? null;
    }

    public function test_results_entered_during_the_visit_are_sent_after_the_encounter(): void
    {
        $record = $this->record();
        Sanctum::actingAs($this->doctor);

        $this->getJson("/api/medical-records/{$record->id}/results")->assertOk()
            ->assertJsonCount(2, "data")
            ->assertJsonPath("data.0.result", null);

        $this->putJson("/api/medical-records/{$record->id}/results/{$this->glucose->id}", [
            "value" => "182", "unit" => "mg/dL", "reference_range" => "70 - 140", "interpretation" => "H",
        ])->assertOk()->assertJsonPath("data.0.result.value", "182");
        $this->assertCount(0, $this->bundles, "belum dikirim sebelum kunjungan selesai");

        $this->patchJson("/api/medical-records/{$record->id}/complete", ["create_invoice" => false])->assertOk();

        $this->assertCount(2, $this->bundles); // kunjungan, lalu hasil lab
        $lab = $this->bundles[1];
        $this->assertSame(["ServiceRequest", "Specimen", "Observation", "DiagnosticReport"], collect($lab["entry"])->pluck("resource.resourceType")->all());

        $request = $this->resource($lab, "ServiceRequest");
        $this->assertSame("Encounter/encounter-0", $request["encounter"]["reference"]);
        $this->assertSame(["system" => "http://loinc.org", "code" => "2345-7", "display" => "Glucose [Mass/volume] in Serum or Plasma"], $request["code"]["coding"][0]);
        $this->assertSame("108252007", $request["category"][0]["coding"][0]["code"]);

        $this->assertSame("119364003", $this->resource($lab, "Specimen")["type"]["coding"][0]["code"]); // serum

        $observation = $this->resource($lab, "Observation");
        $this->assertSame(["value" => 182.0, "unit" => "mg/dL", "system" => "http://unitsofmeasure.org", "code" => "mg/dL"], $observation["valueQuantity"]);
        $this->assertSame("H", $observation["interpretation"][0]["coding"][0]["code"]);
        $this->assertSame([["text" => "70 - 140"]], $observation["referenceRange"]);
        $this->assertSame($lab["entry"][0]["fullUrl"], $observation["basedOn"][0]["reference"]);

        $report = $this->resource($lab, "DiagnosticReport");
        $this->assertSame($lab["entry"][2]["fullUrl"], $report["result"][0]["reference"]);

        $result = MedicalRecordResult::first();
        $this->assertSame(MedicalRecord::SS_SENT, $result->satusehat_status);
        $this->assertSame("observation-2", $result->satusehat_resource_ids["observation"]);

        // Ringkasan di tab Kunjungan SATUSEHAT
        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true]));
        $this->getJson("/api/satusehat/encounters")->assertOk()
            ->assertJsonPath("data.0.results", ["total" => 1, "sent" => 1, "failed" => 0, "error" => null])
            ->assertJsonPath("data.0.resources.DiagnosticReport", 1)
            ->assertJsonPath("data.0.resources.Specimen", 1);
    }

    public function test_result_added_after_the_visit_was_sent_goes_out_immediately_and_is_then_locked(): void
    {
        $record = $this->record();
        Sanctum::actingAs($this->doctor);
        $this->patchJson("/api/medical-records/{$record->id}/complete", ["create_invoice" => false])->assertOk();
        $this->assertCount(1, $this->bundles);

        $this->putJson("/api/medical-records/{$record->id}/results/{$this->xray->id}", [
            "conclusion" => "Cor dan pulmo dalam batas normal.",
        ])->assertOk();

        $this->assertCount(2, $this->bundles);
        $rad = $this->bundles[1];
        $this->assertSame(["ServiceRequest", "Observation", "DiagnosticReport"], collect($rad["entry"])->pluck("resource.resourceType")->all());
        $this->assertSame("363679005", $this->resource($rad, "ServiceRequest")["category"][0]["coding"][0]["code"]);
        $this->assertSame("Cor dan pulmo dalam batas normal.", $this->resource($rad, "Observation")["valueString"]);
        $this->assertSame("Cor dan pulmo dalam batas normal.", $this->resource($rad, "DiagnosticReport")["conclusion"]);
        $this->assertSame("RAD", $this->resource($rad, "DiagnosticReport")["category"][0]["coding"][0]["code"]);

        $this->putJson("/api/medical-records/{$record->id}/results/{$this->xray->id}", ["conclusion" => "ubah"])
            ->assertStatus(422);
        $this->deleteJson("/api/medical-records/{$record->id}/results/{$this->xray->id}")->assertStatus(422);
    }

    public function test_text_results_and_validation(): void
    {
        $record = $this->record();
        Sanctum::actingAs($this->doctor);
        $url = "/api/medical-records/{$record->id}/results";

        $this->putJson("{$url}/{$this->glucose->id}", [])->assertUnprocessable()
            ->assertJsonValidationErrors(["value", "conclusion"]);
        $this->putJson("{$url}/{$this->glucose->id}", ["value" => "1", "interpretation" => "X"])->assertUnprocessable()
            ->assertJsonValidationErrors("interpretation");

        $other = Service::forceCreate(["code" => "LAB-2", "name" => "Asam Urat", "category" => "laboratorium", "base_price" => 1, "duration" => 15]);
        $this->putJson("{$url}/{$other->id}", ["value" => "5"])->assertStatus(422); // tidak ada di kunjungan

        $consult = Service::forceCreate(["code" => "KON-1", "name" => "Konsultasi", "category" => "konsultasi", "base_price" => 1, "duration" => 15]);
        MedicalRecordService::create(["medical_record_id" => $record->id, "service_id" => $consult->id, "service_name" => "Konsultasi", "quantity" => 1, "unit_price" => 1]);
        $this->putJson("{$url}/{$consult->id}", ["value" => "5"])->assertStatus(422); // bukan penunjang

        // Layanan tanpa LOINC: tersimpan, tapi tidak dikirim
        MedicalRecordService::create(["medical_record_id" => $record->id, "service_id" => $other->id, "service_name" => "Asam Urat", "quantity" => 1, "unit_price" => 1]);
        $this->putJson("{$url}/{$other->id}", ["value" => "Positif"])->assertOk()
            ->assertJsonFragment(["message" => "Hasil Asam Urat disimpan. Layanan ini belum punya kode LOINC, jadi tidak dikirim ke SATUSEHAT."]);

        // Teks tanpa satuan UCUM dikirim sebagai valueString
        $this->putJson("{$url}/{$this->glucose->id}", ["value" => "110", "unit" => "satuan aneh"])->assertOk();
        $this->patchJson("/api/medical-records/{$record->id}/complete", ["create_invoice" => false])->assertOk();

        $this->assertCount(2, $this->bundles); // kunjungan + gula darah saja (asam urat tanpa LOINC)
        $this->assertSame("110 satuan aneh", $this->resource($this->bundles[1], "Observation")["valueString"]);
        $this->assertNull(MedicalRecordResult::where("service_id", $other->id)->value("satusehat_status"));

        // Layanan dihapus dari kunjungan: hasilnya tetap tampil
        $record->services()->where("service_id", $other->id)->delete();
        $this->getJson($url)->assertOk()->assertJsonFragment(["service_name" => "Asam Urat"]);
    }

    public function test_failed_results_are_retried_by_the_scheduler_and_manually(): void
    {
        $record = $this->record();
        Sanctum::actingAs($this->doctor);
        $this->patchJson("/api/medical-records/{$record->id}/complete", ["create_invoice" => false])->assertOk();

        $this->failing = true;
        $this->putJson("/api/medical-records/{$record->id}/results/{$this->glucose->id}", ["value" => "90", "unit" => "mg/dL"])->assertOk();
        $result = MedicalRecordResult::first();
        $this->assertSame(MedicalRecord::SS_FAILED, $result->satusehat_status);
        $this->assertNotNull($result->satusehat_error);

        $this->failing = false;
        $result->forceFill(["satusehat_queued_at" => now()->subMinutes(20)])->saveQuietly();
        $this->artisan("satusehat:send-pending")->assertSuccessful();
        $this->assertSame(MedicalRecord::SS_SENT, $result->fresh()->satusehat_status);

        // Kirim manual dari panel: tidak ada lagi yang tertunda
        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true]));
        $this->postJson("/api/satusehat/encounters/{$record->id}/results")->assertStatus(422);
    }

    public function test_cashier_cannot_enter_results(): void
    {
        $record = $this->record();
        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_KASIR, "is_active" => true]));
        $this->putJson("/api/medical-records/{$record->id}/results/{$this->glucose->id}", ["value" => "1"])->assertForbidden();
    }
}
