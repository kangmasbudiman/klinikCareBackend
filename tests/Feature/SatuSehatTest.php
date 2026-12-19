<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Department;
use App\Models\Patient;
use App\Models\SatuSehatLog;
use App\Models\SatuSehatSetting;
use App\Models\User;
use App\Support\CurrentClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SatuSehatTest extends TestCase
{
    use RefreshDatabase;

    private const STG = "https://api-satusehat-stg.dto.kemkes.go.id";

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true]));
    }

    private function configure(): void
    {
        SatuSehatSetting::current()->fill([
            "client_id" => "cid", "client_secret" => "rahasia", "organization_id" => "ORG-1",
        ])->save();
    }

    private function fakeApi(array $routes = []): void
    {
        Http::fake([
            self::STG . "/oauth2/v1/accesstoken*" => Http::response(["access_token" => "tok", "expires_in" => "3599"]),
            ...$routes,
        ]);
    }

    public function test_settings_store_secret_encrypted_and_never_return_it(): void
    {
        $this->putJson("/api/satusehat/settings", [
            "environment" => "sandbox", "client_id" => "cid", "client_secret" => "rahasia",
            "organization_id" => "ORG-1", "is_enabled" => true,
        ])->assertOk()
            ->assertJsonPath("data.has_client_secret", true)
            ->assertJsonMissingPath("data.client_secret");

        $raw = DB::table("satusehat_settings")->value("client_secret");
        $this->assertNotSame("rahasia", $raw);
        $this->assertSame("rahasia", SatuSehatSetting::current()->client_secret);

        // Secret kosong saat simpan ulang = tidak diubah
        $this->putJson("/api/satusehat/settings", [
            "environment" => "sandbox", "client_id" => "cid", "client_secret" => "",
            "organization_id" => "ORG-1", "is_enabled" => true,
        ])->assertOk();
        $this->assertSame("rahasia", SatuSehatSetting::current()->client_secret);
    }

    public function test_cannot_enable_without_complete_credentials(): void
    {
        $this->putJson("/api/satusehat/settings", [
            "environment" => "sandbox", "client_id" => "cid", "is_enabled" => true,
        ])->assertStatus(422);
    }

    public function test_connection_test_success_and_failure_are_recorded(): void
    {
        $this->configure();
        $this->fakeApi([self::STG . "/fhir-r4/v1/Organization/ORG-1" => Http::response(["resourceType" => "Organization", "id" => "ORG-1", "name" => "Klinik Uji"])]);

        $this->postJson("/api/satusehat/test")->assertOk()
            ->assertJsonPath("data.last_test_ok", true)
            ->assertJsonPath("message", "Terhubung ke organisasi: Klinik Uji");

    }

    public function test_wrong_credentials_fail_the_connection_test(): void
    {
        $this->configure();
        Http::fake([self::STG . "/oauth2/v1/accesstoken*" => Http::response(["error" => "invalid_client"], 401)]);

        $this->postJson("/api/satusehat/test")->assertStatus(422)
            ->assertJsonPath("data.last_test_ok", false)
            ->assertJsonPath("message", "Gagal mendapatkan token: periksa Client ID & Client Secret (401).");

        // Token & secret tidak pernah tersimpan di log
        $this->assertFalse(SatuSehatLog::query()->get()->contains(
            fn($log) => str_contains(json_encode($log->toArray()), "rahasia") || str_contains(json_encode($log->toArray()), "\"tok\""),
        ));
    }

    public function test_doctor_ihs_found_by_nik_and_nik_change_resets_it(): void
    {
        $this->configure();
        $doctor = User::factory()->create(["role" => User::ROLE_DOKTER, "nik" => "3171010101800001"]);
        $this->fakeApi([self::STG . "/fhir-r4/v1/Practitioner*" => Http::response([
            "resourceType" => "Bundle", "total" => 1, "entry" => [["resource" => ["resourceType" => "Practitioner", "id" => "N10000001"]]],
        ])]);

        $this->postJson("/api/satusehat/practitioners/{$doctor->id}/sync")->assertOk()
            ->assertJsonPath("data.status", "found");
        $this->assertSame("N10000001", $doctor->fresh()->satusehat_practitioner_id);

        Http::assertSent(fn(Request $r) => str_contains(urldecode($r->url()), "identifier=https://fhir.kemkes.go.id/id/nik|3171010101800001")
            && $r->hasHeader("Authorization", "Bearer tok"));

        $doctor->update(["nik" => "3171010101800002"]);
        $this->assertNull($doctor->fresh()->satusehat_practitioner_id);
    }

    public function test_patient_batch_reports_found_not_found_and_invalid(): void
    {
        $this->configure();
        $make = fn($mrn, $nik) => Patient::create(["medical_record_number" => $mrn, "nik" => $nik, "name" => "P {$mrn}", "birth_date" => "1990-01-01", "gender" => "male"]);
        $found = $make("RM1", "3171010101900001");
        $missing = $make("RM2", "3171010101900002");
        $make("RM3", "123"); // NIK tidak valid

        $this->fakeApi([self::STG . "/fhir-r4/v1/Patient*" => function (Request $r) {
            $hit = str_contains(urldecode($r->url()), "3171010101900001");
            return Http::response(["resourceType" => "Bundle", "total" => $hit ? 1 : 0, "entry" => $hit ? [["resource" => ["id" => "P0001"]]] : []]);
        }]);

        $this->postJson("/api/satusehat/patients/sync")->assertOk()
            ->assertJsonPath("data.found", 1)
            ->assertJsonPath("data.not_found", 1)
            ->assertJsonPath("data.invalid_nik", 1)
            ->assertJsonPath("data.remaining", 0);

        $this->assertSame("P0001", $found->fresh()->satusehat_id);
        $this->assertNull($missing->fresh()->satusehat_id);
        $this->getJson("/api/satusehat/readiness")->assertOk()->assertJsonPath("data.patients.with_ihs", 1);
    }

    public function test_department_registered_as_location_then_updated(): void
    {
        $this->configure();
        $dept = Department::forceCreate(["code" => "UMUM", "name" => "Poli Umum", "is_active" => true]);
        $this->fakeApi([
            self::STG . "/fhir-r4/v1/Location/LOC-9" => Http::response(["resourceType" => "Location", "id" => "LOC-9"]),
            self::STG . "/fhir-r4/v1/Location*" => fn(Request $r) => $r->method() === "GET"
                ? Http::response(["resourceType" => "Bundle", "total" => 0])
                : Http::response(["resourceType" => "Location", "id" => "LOC-9"], 201),
        ]);

        $this->postJson("/api/satusehat/locations/sync")->assertOk()->assertJsonPath("data.registered", 1);
        $this->assertSame("LOC-9", $dept->fresh()->satusehat_location_id);
        Http::assertSent(fn(Request $r) => $r->method() === "POST" && str_ends_with($r->url(), "/Location")
            && $r["identifier"][0]["system"] === "http://sys-ids.kemkes.go.id/location/ORG-1"
            && $r["managingOrganization"]["reference"] === "Organization/ORG-1");

        $this->postJson("/api/satusehat/locations/{$dept->id}/sync")->assertOk();
        Http::assertSent(fn(Request $r) => $r->method() === "PUT" && str_ends_with($r->url(), "/Location/LOC-9"));
    }

    public function test_location_already_registered_at_satusehat_is_reused_not_duplicated(): void
    {
        $this->configure();
        $dept = Department::forceCreate(["code" => "ANAK", "name" => "Poli Anak", "is_active" => true]);
        $this->fakeApi([self::STG . "/fhir-r4/v1/Location*" => Http::response([
            "resourceType" => "Bundle", "total" => 1, "entry" => [["resource" => ["resourceType" => "Location", "id" => "LOC-OLD"]]],
        ])]);

        $this->postJson("/api/satusehat/locations/{$dept->id}/sync")->assertOk();

        $this->assertSame("LOC-OLD", $dept->fresh()->satusehat_location_id);
        Http::assertSent(fn(Request $r) => $r->method() === "GET"
            && str_contains(urldecode($r->url()), "identifier=http://sys-ids.kemkes.go.id/location/ORG-1|ANAK"));
        Http::assertNotSent(fn(Request $r) => $r->method() === "POST" && str_contains($r->url(), "/Location"));
    }

    public function test_api_error_is_shown_and_logged(): void
    {
        $this->configure();
        $dept = Department::forceCreate(["code" => "GIGI", "name" => "Poli Gigi", "is_active" => true]);
        $this->fakeApi([self::STG . "/fhir-r4/v1/Location*" => fn(Request $r) => $r->method() === "GET"
            ? Http::response(["resourceType" => "Bundle", "total" => 0])
            : Http::response([
                "resourceType" => "OperationOutcome", "issue" => [["severity" => "error", "diagnostics" => "managingOrganization tidak valid"]],
            ], 400)]);

        $this->postJson("/api/satusehat/locations/{$dept->id}/sync")->assertStatus(422)
            ->assertJsonPath("message", "SATUSEHAT menolak permintaan (400): managingOrganization tidak valid");

        $log = SatuSehatLog::latest("id")->first();
        $this->assertFalse($log->success);
        $this->assertSame("Location", $log->resource_type);
        $this->getJson("/api/satusehat/logs?status=failed")->assertOk()->assertJsonPath("meta.total", 1);
    }

    public function test_settings_and_logs_are_per_clinic_and_admin_only(): void
    {
        $this->configure();
        $other = Clinic::create(["code" => "LAIN", "name" => "Klinik Lain"]);
        CurrentClinic::run($other, fn() => $this->assertFalse(SatuSehatSetting::current()->exists));

        $this->app["auth"]->forgetGuards();
        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_DOKTER, "is_active" => true]));
        $this->getJson("/api/satusehat/settings")->assertForbidden();
    }
}
