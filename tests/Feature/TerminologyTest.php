<?php

namespace Tests\Feature;

use App\Models\LoincCode;
use App\Models\Medicine;
use App\Models\SatuSehatSetting;
use App\Models\Service;
use App\Models\User;
use Database\Seeders\LoincCodeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Rekomendasi kode KFA di form obat & master LOINC untuk layanan penunjang. */
class TerminologyTest extends TestCase
{
    use RefreshDatabase;

    private const STG = "https://api-satusehat-stg.dto.kemkes.go.id";

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function login(string $role): User
    {
        $user = User::factory()->create(["role" => $role, "is_active" => true]);
        Sanctum::actingAs($user);
        return $user;
    }

    public function test_pharmacist_gets_kfa_suggestions_and_saves_medicine_with_kfa(): void
    {
        SatuSehatSetting::current()->fill(["client_id" => "cid", "client_secret" => "s", "organization_id" => "ORG", "is_enabled" => true])->save();
        Http::fake([
            self::STG . "/oauth2/v1/accesstoken*" => Http::response(["access_token" => "tok", "expires_in" => 3599]),
            self::STG . "/kfa-v2/products/all*" => Http::response(["items" => ["data" => [
                ["kfa_code" => "93019288", "name" => "Paracetamol 500 mg Tablet", "dosage_form" => ["name" => "Tablet"]],
            ]]]),
        ]);
        $this->login(User::ROLE_APOTEKER);

        $this->getJson("/api/medicines/kfa-search?keyword=paracetamol 500")->assertOk()
            ->assertJsonPath("data.0.kfa_code", "93019288");

        $id = $this->postJson("/api/medicines", [
            "name" => "Paracetamol 500mg", "unit" => "Tablet", "selling_price" => 1000,
            "kfa_code" => "93019288", "kfa_name" => "Paracetamol 500 mg Tablet",
        ])->assertCreated()->json("data.id");
        $this->assertSame("93019288", Medicine::find($id)->kfa_code);

        // Menghapus kode juga mengosongkan namanya.
        $this->putJson("/api/medicines/{$id}", ["name" => "Paracetamol 500mg", "unit" => "Tablet", "kfa_code" => null])->assertOk();
        $this->assertNull(Medicine::find($id)->kfa_name);
    }

    public function test_kfa_suggestions_need_satusehat_credentials_and_pharmacy_role(): void
    {
        $this->login(User::ROLE_APOTEKER);
        $this->getJson("/api/medicines/kfa-search?keyword=paracetamol")->assertStatus(422);

        $this->login(User::ROLE_KASIR);
        $this->getJson("/api/medicines/kfa-search?keyword=paracetamol")->assertForbidden();
    }

    public function test_loinc_search_matches_indonesian_names_and_services_store_the_code(): void
    {
        $this->seed(LoincCodeSeeder::class);
        $this->login(User::ROLE_ADMIN_KLINIK);

        $this->getJson("/api/loinc-codes/search?q=gula puasa")->assertOk()
            ->assertJsonCount(1, "data")
            ->assertJsonPath("data.0.code", "1558-6");
        // "Cek" diabaikan; nama layanan klinik langsung memberi rekomendasi.
        $this->getJson("/api/loinc-codes/search?q=Cek Asam Urat")->assertOk()
            ->assertJsonPath("data.0.code", "3084-1");
        $this->getJson("/api/loinc-codes/search?q=Rontgen Thorax&category=radiologi")->assertOk()
            ->assertJsonPath("data.0.category", "radiologi");

        $id = $this->postJson("/api/services", [
            "code" => "LAB-GDP", "name" => "Gula Darah Puasa", "category" => "laboratorium",
            "base_price" => 25000, "duration" => 15,
            "loinc_code" => "1558-6", "loinc_display" => "Fasting glucose [Mass/volume] in Serum or Plasma",
        ])->assertCreated()->json("data.id");
        $this->assertSame("1558-6", Service::find($id)->loinc_code);

        $this->postJson("/api/services", [
            "code" => "LAB-X", "name" => "X", "category" => "laboratorium", "base_price" => 1, "duration" => 15,
            "loinc_code" => "bukan-kode",
        ])->assertUnprocessable()->assertJsonValidationErrors("loinc_code");
    }

    public function test_loinc_import_command_reads_kemenkes_style_csv(): void
    {
        $file = tempnam(sys_get_temp_dir(), "loinc") . ".csv";
        file_put_contents($file, "\xEF\xBB\xBFKode LOINC;Display;Nama Pemeriksaan\n2951-2;Sodium [Moles/volume] in Serum or Plasma;Natrium\nxx;Rusak;-\n");

        $this->artisan("loinc:import", ["file" => $file])->assertSuccessful();
        @unlink($file);

        $code = LoincCode::where("code", "2951-2")->first();
        $this->assertSame("Natrium", $code->name_id);
        $this->assertSame("laboratorium", $code->category);
        $this->assertSame(1, LoincCode::count());
    }
}
