<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\SatuSehatLog;
use App\Models\SatuSehatSetting;
use App\Models\User;
use App\Support\CurrentClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformSatuSehatTest extends TestCase
{
    use RefreshDatabase;

    private Clinic $other;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        // Klinik default (TEST) punya kredensial; klinik LAIN belum
        SatuSehatSetting::current()->fill([
            "client_id" => "cid-test", "client_secret" => "rahasia", "organization_id" => "ORG-TEST", "is_enabled" => true,
        ])->save();
        SatuSehatLog::create(["resource_type" => "Organization", "action" => "test", "http_method" => "GET", "url" => "x", "success" => true]);

        $this->other = Clinic::create(["code" => "LAIN", "name" => "Klinik Lain"]);
    }

    private function actAsPlatformAdmin(): void
    {
        $admin = CurrentClinic::run(null, function () {
            $u = new User([
                "name" => "Pemilik", "email" => "owner@platform.test", "password" => "rahasia123",
                "role" => User::ROLE_PLATFORM_ADMIN, "is_active" => true,
            ]);
            $u->save();
            return $u;
        });
        CurrentClinic::set(null);
        Sanctum::actingAs($admin);
    }

    public function test_platform_admin_sees_each_clinics_own_satusehat_panel(): void
    {
        $this->actAsPlatformAdmin();

        $this->getJson("/api/platform/clinics/{$this->clinic->id}/satusehat/settings")->assertOk()
            ->assertJsonPath("data.organization_id", "ORG-TEST")
            ->assertJsonPath("data.is_enabled", true)
            ->assertJsonMissingPath("data.client_secret");
        $this->getJson("/api/platform/clinics/{$this->clinic->id}/satusehat/logs")->assertOk()->assertJsonPath("meta.total", 1);

        $this->getJson("/api/platform/clinics/{$this->other->id}/satusehat/settings")->assertOk()
            ->assertJsonPath("data.is_configured", false);
        $this->getJson("/api/platform/clinics/{$this->other->id}/satusehat/logs")->assertOk()->assertJsonPath("meta.total", 0);
        $this->getJson("/api/platform/clinics/{$this->other->id}/satusehat/readiness")->assertOk();
        $this->getJson("/api/platform/clinics/{$this->other->id}/satusehat/encounters")->assertOk()->assertJsonPath("summary.sent", 0);
    }

    public function test_platform_admin_connection_test_uses_that_clinics_credentials(): void
    {
        Http::fake([
            "*/oauth2/v1/accesstoken*" => Http::response(["access_token" => "tok", "expires_in" => 3599]),
            "*/fhir-r4/v1/Organization/ORG-TEST" => Http::response(["resourceType" => "Organization", "name" => "Klinik Uji"]),
        ]);
        $this->actAsPlatformAdmin();

        $this->postJson("/api/platform/clinics/{$this->clinic->id}/satusehat/test")->assertOk()
            ->assertJsonPath("data.last_test_ok", true);

        Http::assertSent(fn ($r) => str_contains($r->url(), "accesstoken") && $r["client_id"] === "cid-test");
    }

    public function test_remote_view_cannot_reach_a_record_of_another_clinic(): void
    {
        $this->actAsPlatformAdmin();
        $this->getJson("/api/platform/clinics/{$this->other->id}/satusehat/encounters/999/remote")->assertNotFound();
    }

    public function test_clinic_admin_cannot_use_platform_satusehat_endpoints(): void
    {
        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_SUPER_ADMIN, "is_active" => true]));

        $this->getJson("/api/platform/clinics/{$this->other->id}/satusehat/settings")->assertForbidden();
    }
}
