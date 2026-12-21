<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\ClinicSetting;
use App\Support\CurrentClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicClinicSearchTest extends TestCase
{
    use RefreshDatabase;

    private function makeClinic(string $code, string $name, array $setting = [], array $attrs = []): Clinic
    {
        $clinic = Clinic::create(array_merge(["code" => $code, "name" => $name], $attrs));
        CurrentClinic::run($clinic, fn () => ClinicSetting::create(array_merge(["name" => $name], $setting)));

        return $clinic;
    }

    public function test_search_by_name_city_and_code(): void
    {
        $this->makeClinic("SEHAT1", "Klinik Sehat Sentosa", ["city" => "Makassar", "address" => "Jl. Merdeka 45"]);
        $this->makeClinic("MAWAR", "Klinik Mawar", ["city" => "Bandung"]);

        $byName = $this->getJson("/api/public/clinics?q=sehat")->assertOk()->json("data");
        $this->assertSame(["SEHAT1"], array_column($byName, "code"));
        $this->assertSame("Jl. Merdeka 45, Makassar", $byName[0]["address"]);
        $this->assertArrayHasKey("telemedicine", $byName[0]);

        $byCity = $this->getJson("/api/public/clinics?q=bandung")->assertOk()->json("data");
        $this->assertSame(["MAWAR"], array_column($byCity, "code"));

        $byCode = $this->getJson("/api/public/clinics?q=mawar")->assertOk()->json("data");
        $this->assertSame(["MAWAR"], array_column($byCode, "code"));
    }

    public function test_hidden_inactive_and_expired_clinics_are_not_listed(): void
    {
        $this->makeClinic("TAMPIL", "Klinik Cempaka Tampil");
        $this->makeClinic("SEMBUNYI", "Klinik Cempaka Sembunyi", ["listed_in_app" => false]);
        $this->makeClinic("NONAKTIF", "Klinik Cempaka Nonaktif", [], ["is_active" => false]);
        $this->makeClinic("HABIS", "Klinik Cempaka Habis", [], ["subscription_ends_at" => now()->subDays(2)]);

        $codes = array_column($this->getJson("/api/public/clinics?q=cempaka")->assertOk()->json("data"), "code");
        $this->assertSame(["TAMPIL"], $codes);
    }

    public function test_search_ignores_clinic_header_and_does_not_leak_private_fields(): void
    {
        $this->makeClinic("ANGGREK", "Klinik Anggrek", ["npwp" => "01.234.567.8-901.000", "owner_name" => "Pemilik"]);

        // Aplikasi mungkin masih mengirim kode klinik yang dipilih sebelumnya.
        $data = $this->withHeaders(["X-Clinic-Code" => "TEST"])
            ->getJson("/api/public/clinics?q=anggrek")
            ->assertOk()
            ->json("data");

        $this->assertSame(["ANGGREK"], array_column($data, "code"));
        $this->assertArrayNotHasKey("npwp", $data[0]);
        $this->assertArrayNotHasKey("owner_name", $data[0]);
    }

    public function test_query_must_be_at_least_two_characters(): void
    {
        $this->getJson("/api/public/clinics?q=a")->assertStatus(422);
        $this->getJson("/api/public/clinics")->assertStatus(422);
    }

    public function test_admin_can_toggle_listing(): void
    {
        $admin = \App\Models\User::factory()->create(["role" => "admin_klinik", "clinic_id" => $this->clinic->id, "is_active" => true]);
        \Laravel\Sanctum\Sanctum::actingAs($admin);

        $this->putJson("/api/clinic-settings", ["name" => "Klinik Uji", "listed_in_app" => false])->assertOk();
        $this->assertFalse(ClinicSetting::getInstance()->listed_in_app);

        $this->getJson("/api/clinic-info")->assertOk()->assertJsonPath("data.code", "TEST");
    }
}
