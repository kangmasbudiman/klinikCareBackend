<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\MedicalRecord;
use App\Models\Patient;
use App\Models\Queue;
use App\Models\SatuSehatSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SatuSehatEncounterTest extends TestCase
{
    use RefreshDatabase;

    private const STG = "https://api-satusehat-stg.dto.kemkes.go.id";
    private const FHIR = self::STG . "/fhir-r4/v1";

    private User $doctor;
    private Department $department;
    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->doctor = User::factory()->create([
            "role" => User::ROLE_DOKTER, "is_active" => true,
            "nik" => "7209061211900001", "satusehat_practitioner_id" => "PRAC-1",
        ]);
        $this->department = Department::forceCreate(["code" => "UMUM", "name" => "Poli Umum", "satusehat_location_id" => "LOC-1"]);
        $this->patient = Patient::create([
            "medical_record_number" => "RM-1", "name" => "Budi", "birth_date" => "1990-01-01",
            "gender" => "male", "nik" => "9271060312000001", "satusehat_id" => "P-1",
        ]);
    }

    private function enable(bool $enabled = true): void
    {
        SatuSehatSetting::current()->fill([
            "client_id" => "cid", "client_secret" => "rahasia", "organization_id" => "ORG-1", "is_enabled" => $enabled,
        ])->save();
    }

    /** Rekam medis "in_progress" lengkap dengan diagnosis & tanda vital. */
    private function record(array $diagnoses = [["J06.9", "ISPA"]], array $attrs = []): MedicalRecord
    {
        static $n = 0;
        $n++;
        $queue = Queue::forceCreate([
            "queue_number" => $n, "queue_code" => "A-00{$n}", "queue_date" => now()->toDateString(),
            "department_id" => $this->department->id, "patient_id" => $this->patient->id,
            "status" => "in_service", "started_at" => now()->subMinutes(10),
        ]);
        $record = MedicalRecord::create([
            "record_number" => "MR-T-{$n}", "queue_id" => $queue->id, "patient_id" => $this->patient->id,
            "department_id" => $this->department->id, "doctor_id" => $this->doctor->id,
            "visit_date" => now()->toDateString(), "status" => "in_progress",
            "blood_pressure_systolic" => 120, "blood_pressure_diastolic" => 80, "heart_rate" => 88, "temperature" => 36.8,
            ...$attrs,
        ]);
        foreach ($diagnoses as $i => [$code, $name]) {
            $record->diagnoses()->create(["icd_code" => $code, "icd_name" => $name, "diagnosis_type" => $i === 0 ? "primary" : "secondary"]);
        }
        return $record;
    }

    private function fakeBundleOk(): void
    {
        Http::fake([
            self::STG . "/oauth2/v1/accesstoken*" => Http::response(["access_token" => "tok", "expires_in" => 3599]),
            self::FHIR => function (Request $request) {
                $entries = collect($request->data()["entry"])->map(fn ($e, $i) => ["response" => [
                    "status" => "201 Created",
                    "resourceType" => $e["resource"]["resourceType"],
                    "resourceID" => strtolower($e["resource"]["resourceType"]) . "-{$i}",
                ]]);
                return Http::response(["resourceType" => "Bundle", "type" => "transaction-response", "entry" => $entries->all()]);
            },
        ]);
    }

    private function complete(MedicalRecord $record)
    {
        Sanctum::actingAs($this->doctor);
        return $this->patchJson("/api/medical-records/{$record->id}/complete", ["create_invoice" => false]);
    }

    public function test_completing_a_visit_sends_encounter_condition_and_vitals_in_one_bundle(): void
    {
        $this->enable();
        $this->fakeBundleOk();
        $record = $this->record([["J06.9", "ISPA"], ["R50.9", "Demam"]]);

        $this->complete($record)->assertOk();

        $record->refresh();
        $this->assertSame(MedicalRecord::SS_SENT, $record->satusehat_status);
        $this->assertSame("encounter-0", $record->satusehat_encounter_id);
        $this->assertSame("condition-1", $record->satusehat_resource_ids["condition:" . $record->diagnoses[0]->id]);

        Http::assertSent(function (Request $request) {
            if ($request->url() !== self::FHIR) {
                return false;
            }
            $entries = collect($request->data()["entry"]);
            $encounter = $entries[0]["resource"];
            $types = $entries->pluck("resource.resourceType")->countBy()->all();
            $loinc = $entries->where("resource.resourceType", "Observation")->pluck("resource.code.coding.0.code")->all();

            return $request->data()["type"] === "transaction"
                && $types === ["Encounter" => 1, "Condition" => 2, "Observation" => 4]
                && $encounter["subject"]["reference"] === "Patient/P-1"
                && $encounter["participant"][0]["individual"]["reference"] === "Practitioner/PRAC-1"
                && $encounter["location"][0]["location"]["reference"] === "Location/LOC-1"
                && $encounter["identifier"][0]["system"] === "http://sys-ids.kemkes.go.id/encounter/ORG-1"
                && $encounter["diagnosis"][0]["condition"]["reference"] === $entries[1]["fullUrl"]
                && $entries[1]["resource"]["code"]["coding"][0]["code"] === "J06.9"
                && $entries[1]["resource"]["encounter"]["reference"] === $entries[0]["fullUrl"]
                && $loinc === ["8480-6", "8462-4", "8867-4", "8310-5"];
        });
    }

    public function test_nothing_is_sent_when_integration_is_disabled(): void
    {
        $this->enable(false);
        Http::fake();
        $record = $this->record();

        $this->complete($record)->assertOk();

        $this->assertNull($record->fresh()->satusehat_status);
        Http::assertNothingSent();
    }

    public function test_visit_without_diagnosis_fails_with_clear_message_and_no_api_call(): void
    {
        $this->enable();
        Http::fake();
        $record = $this->record([]);

        $this->complete($record)->assertOk();

        $record->refresh();
        $this->assertSame(MedicalRecord::SS_FAILED, $record->satusehat_status);
        $this->assertStringContainsString("diagnosis ICD-10", $record->satusehat_error);
        Http::assertNothingSent();
    }

    public function test_rejected_bundle_is_marked_failed_and_can_be_resent_manually(): void
    {
        $this->enable();
        Http::fake([
            self::STG . "/oauth2/v1/accesstoken*" => Http::response(["access_token" => "tok", "expires_in" => 3599]),
            self::FHIR => Http::sequence()
                ->push(["resourceType" => "OperationOutcome", "issue" => [["severity" => "error", "details" => ["text" => "Invalid Encounter"]]]], 400)
                ->push(["resourceType" => "Bundle", "entry" => [["response" => ["resourceID" => "enc-ok", "status" => "201 Created"]]]]),
        ]);
        $record = $this->record([["J06.9", "ISPA"]], ["heart_rate" => null, "temperature" => null, "blood_pressure_systolic" => null, "blood_pressure_diastolic" => null]);

        $this->complete($record)->assertOk();
        $record->refresh();
        $this->assertSame(MedicalRecord::SS_FAILED, $record->satusehat_status);
        $this->assertStringContainsString("Invalid Encounter", $record->satusehat_error);
        $this->assertSame(1, $record->satusehat_attempts);

        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true]));
        $this->getJson("/api/satusehat/encounters?status=failed")->assertOk()
            ->assertJsonPath("summary.failed", 1)
            ->assertJsonPath("data.0.record_number", $record->record_number);

        $this->postJson("/api/satusehat/encounters/{$record->id}/send")->assertOk();
        $this->assertSame("enc-ok", $record->fresh()->satusehat_encounter_id);

        // Yang sudah terkirim tidak bisa dikirim dua kali
        $this->postJson("/api/satusehat/encounters/{$record->id}/send")->assertStatus(422);
    }

    public function test_missing_patient_ihs_id_is_looked_up_by_nik_first(): void
    {
        $this->enable();
        $this->patient->forceFill(["satusehat_id" => null])->saveQuietly();
        $bundle = null;
        Http::fake([
            self::STG . "/oauth2/v1/accesstoken*" => Http::response(["access_token" => "tok", "expires_in" => 3599]),
            self::FHIR . "/Patient*" => Http::response(["resourceType" => "Bundle", "entry" => [["resource" => ["id" => "P-NEW"]]]]),
            self::FHIR => function (Request $request) use (&$bundle) {
                $bundle = $request->data();
                return Http::response(["entry" => [["response" => ["resourceID" => "enc-1"]]]]);
            },
        ]);

        $this->complete($this->record())->assertOk();

        $this->assertSame("P-NEW", $this->patient->fresh()->satusehat_id);
        $this->assertSame("Patient/P-NEW", $bundle["entry"][0]["resource"]["subject"]["reference"]);
    }

    public function test_batch_send_covers_visits_completed_before_integration_was_enabled(): void
    {
        $this->fakeBundleOk();
        $old = $this->record();
        $this->complete($old)->assertOk();
        $this->assertNull($old->fresh()->satusehat_status);

        $this->enable();
        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true]));
        $this->postJson("/api/satusehat/encounters/send")->assertOk()
            ->assertJsonPath("data.sent", 1)
            ->assertJsonPath("data.remaining", 0);

        $this->assertSame(MedicalRecord::SS_SENT, $old->fresh()->satusehat_status);
    }

    public function test_scheduler_retries_failed_visits_after_the_backoff(): void
    {
        $this->enable();
        $this->fakeBundleOk();
        $record = $this->record();
        $record->forceFill([
            "status" => "completed", "completed_at" => now(),
            "satusehat_status" => MedicalRecord::SS_FAILED, "satusehat_attempts" => 1,
            "satusehat_queued_at" => now()->subMinutes(5),
        ])->saveQuietly();

        // Belum lewat jeda 15 menit
        $this->artisan("satusehat:send-pending")->assertSuccessful();
        $this->assertSame(MedicalRecord::SS_FAILED, $record->fresh()->satusehat_status);

        $record->forceFill(["satusehat_queued_at" => now()->subMinutes(20)])->saveQuietly();
        $this->artisan("satusehat:send-pending")->assertSuccessful();
        $this->assertSame(MedicalRecord::SS_SENT, $record->fresh()->satusehat_status);
    }

    public function test_visits_of_another_clinic_are_not_listed(): void
    {
        $this->enable();
        $this->fakeBundleOk();
        $this->complete($this->record())->assertOk();

        $other = \App\Models\Clinic::create(["code" => "LAIN", "name" => "Klinik Lain"]);
        $admin = User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true, "clinic_id" => $other->id]);
        Sanctum::actingAs($admin);

        $this->getJson("/api/satusehat/encounters")->assertOk()->assertJsonCount(0, "data");
    }

    public function test_sent_visit_can_be_viewed_as_stored_at_satusehat(): void
    {
        $this->enable();
        $record = $this->record();
        $record->forceFill(["status" => "completed", "satusehat_status" => MedicalRecord::SS_SENT, "satusehat_encounter_id" => "ENC-9"])->saveQuietly();
        Http::fake([
            self::STG . "/oauth2/v1/accesstoken*" => Http::response(["access_token" => "tok", "expires_in" => 3599]),
            self::FHIR . "/Encounter/ENC-9" => Http::response([
                "resourceType" => "Encounter", "id" => "ENC-9", "status" => "finished",
                "class" => ["code" => "AMB", "display" => "ambulatory"],
                "subject" => ["reference" => "Patient/P-1", "display" => "Budi"],
                "participant" => [["individual" => ["reference" => "Practitioner/PRAC-1", "display" => "dr. Ani"]]],
                "location" => [["location" => ["reference" => "Location/LOC-1", "display" => "Poli Umum"]]],
                "period" => ["start" => "2026-12-19T09:00:00+07:00", "end" => "2026-12-19T09:30:00+07:00"],
            ]),
            self::FHIR . "/Condition*" => Http::response(["resourceType" => "Bundle", "total" => 1, "entry" => [["resource" => [
                "id" => "C-1", "code" => ["coding" => [["code" => "J06.9", "display" => "ISPA"]]],
            ]]]]),
            self::FHIR . "/Observation*" => Http::response(["resourceType" => "Bundle", "total" => 1, "entry" => [["resource" => [
                "id" => "O-1", "code" => ["coding" => [["code" => "8867-4", "display" => "Heart rate"]]],
                "valueQuantity" => ["value" => 88, "unit" => "beats/minute"],
            ]]]]),
        ]);

        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true]));
        $this->getJson("/api/satusehat/encounters/{$record->id}/remote")->assertOk()
            ->assertJsonPath("data.encounter.status", "finished")
            ->assertJsonPath("data.encounter.practitioner.display", "dr. Ani")
            ->assertJsonPath("data.conditions.0.code", "J06.9")
            ->assertJsonPath("data.observations.0.value", 88);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), "/Observation?encounter=ENC-9"));
    }

    public function test_unsent_visit_cannot_be_viewed_remotely(): void
    {
        $this->enable();
        Http::fake();
        $record = $this->record();

        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true]));
        $this->getJson("/api/satusehat/encounters/{$record->id}/remote")->assertStatus(422);
        Http::assertNothingSent();
    }
}
