<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\SatuSehatSetting;
use App\Models\User;
use App\Support\CurrentClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClinicModuleTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $role): User
    {
        $user = User::factory()->create(["role" => $role, "is_active" => true]);
        Sanctum::actingAs($user);
        return $user;
    }

    private function signup(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/clinic-registration", [
            "clinic_name" => "Klinik Ayu",
            "code" => "AYU",
            "owner_name" => "dr. Ayu",
            "phone" => "08123456789",
            "email" => "ayu@klinik.test",
            "password" => "rahasia123",
            "password_confirmation" => "rahasia123",
            ...$overrides,
        ]);
    }

    public function test_signup_uses_default_modules_of_the_clinic_type(): void
    {
        $this->signup(["type" => "kecantikan"])
            ->assertCreated()
            ->assertJsonPath("data.type", "kecantikan")
            ->assertJsonPath("data.modules", ["farmasi", "kecantikan"]);
    }

    public function test_signup_can_pick_its_own_modules(): void
    {
        $this->signup(["type" => "umum", "modules" => ["satusehat", "farmasi", "farmasi"]])
            ->assertCreated()
            ->assertJsonPath("data.modules", ["farmasi", "satusehat"]);
    }

    public function test_signup_without_type_is_a_general_clinic(): void
    {
        $this->signup()->assertCreated()->assertJsonPath("data.type", "umum");
    }

    public function test_signup_rejects_unknown_type_or_module(): void
    {
        $this->signup(["type" => "bengkel"])->assertUnprocessable()->assertJsonValidationErrors("type");
        $this->signup(["modules" => ["terbang"]])->assertUnprocessable()->assertJsonValidationErrors("modules.0");
    }

    public function test_disabled_module_routes_are_blocked(): void
    {
        $this->clinic->update(["modules" => ["penunjang"]]);
        $this->login(User::ROLE_SUPER_ADMIN);

        $this->getJson("/api/suppliers")->assertForbidden()->assertJsonPath("code", "module_disabled");
        $this->getJson("/api/medical-letters")->assertForbidden();
        $this->getJson("/api/satusehat/settings")->assertForbidden();
        // Master obat tetap bisa dipakai untuk menulis resep
        $this->getJson("/api/medicines")->assertOk();
    }

    public function test_enabled_module_routes_still_work(): void
    {
        $this->clinic->update(["modules" => ["farmasi"]]);
        $this->login(User::ROLE_SUPER_ADMIN);

        $this->getJson("/api/suppliers")->assertOk();
    }

    public function test_kiosk_queue_needs_self_service_module(): void
    {
        $this->clinic->update(["modules" => []]);

        $this->getJson("/api/kiosk/queue-display")->assertForbidden();
    }

    public function test_clinic_admin_can_change_type_and_modules(): void
    {
        $this->login(User::ROLE_ADMIN_KLINIK);

        $this->putJson("/api/clinic-modules", ["type" => "rawat_inap", "modules" => ["farmasi", "rawat_inap"]])
            ->assertOk()
            ->assertJsonPath("data.type", "rawat_inap")
            ->assertJsonPath("data.modules", ["farmasi", "rawat_inap"]);

        $this->getJson("/api/auth/me")->assertJsonPath("data.clinic.modules", ["farmasi", "rawat_inap"]);
    }

    public function test_turning_off_satusehat_stops_sending(): void
    {
        SatuSehatSetting::create(["environment" => "sandbox", "is_enabled" => true]);
        $this->login(User::ROLE_SUPER_ADMIN);

        $this->putJson("/api/clinic-modules", ["modules" => ["farmasi"]])->assertOk();

        $this->assertFalse(SatuSehatSetting::current()->is_enabled);
    }

    public function test_other_staff_cannot_change_modules(): void
    {
        $this->login(User::ROLE_DOKTER);

        $this->putJson("/api/clinic-modules", ["modules" => []])->assertForbidden();
    }

    public function test_platform_admin_can_set_modules_for_a_clinic(): void
    {
        $other = Clinic::create(["code" => "LAIN", "name" => "Klinik Lain"]);
        CurrentClinic::set(null);
        Sanctum::actingAs(User::factory()->create([
            "role" => User::ROLE_PLATFORM_ADMIN, "clinic_id" => null, "is_active" => true,
        ]));

        $this->putJson("/api/platform/clinics/{$other->id}", ["type" => "gigi", "modules" => ["gigi"]])
            ->assertOk()
            ->assertJsonPath("data.type", "gigi")
            ->assertJsonPath("data.modules", ["gigi"]);
    }
}
