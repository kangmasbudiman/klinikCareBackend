<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\User;
use App\Support\CurrentClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlanModulesTest extends TestCase
{
    use RefreshDatabase;

    private function asPlatformAdmin(): void
    {
        CurrentClinic::set(null);
        Sanctum::actingAs(User::factory()->create([
            "role" => User::ROLE_PLATFORM_ADMIN, "clinic_id" => null, "is_active" => true,
        ]));
    }

    public function test_clinic_admin_cannot_enable_modules_outside_the_plan(): void
    {
        $this->clinic->update(["plan" => Clinic::PLAN_BASIC, "modules" => ["farmasi"]]);
        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true]));

        $this->getJson("/api/clinic-modules")
            ->assertOk()
            ->assertJsonPath("data.plan", "basic")
            ->assertJsonMissing(["entitled_modules" => ["rawat_inap"]]);

        $res = $this->putJson("/api/clinic-modules", ["modules" => ["farmasi", "bpjs", "rawat_inap"]])
            ->assertOk()
            ->assertJsonPath("data.modules", ["farmasi", "bpjs"]);
        $this->assertStringContainsString("Rawat Inap", $res->json("message"));

        $this->assertFalse($this->clinic->fresh()->hasModule("rawat_inap"));
        $this->getJson("/api/inpatient/rooms")->assertForbidden();
        // Mematikan modul yang termasuk paket tetap boleh
        $this->putJson("/api/clinic-modules", ["modules" => ["farmasi"]])->assertJsonPath("data.modules", ["farmasi"]);
    }

    public function test_module_outside_plan_is_inactive_even_if_stored(): void
    {
        // Data lama: modul tercatat aktif, tapi paket tidak mencakupnya
        $this->clinic->update(["plan" => Clinic::PLAN_BASIC, "modules" => ["farmasi", "rawat_inap"]]);
        $user = User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true]);
        Sanctum::actingAs($user);

        $this->getJson("/api/inpatient/rooms")->assertForbidden();
        $this->getJson("/api/auth/me")->assertOk()->assertJsonPath("data.clinic.modules", ["farmasi"]);
    }

    public function test_platform_admin_grants_add_on_and_plan_upgrade_activates_modules(): void
    {
        $clinic = Clinic::create(["code" => "LAIN", "name" => "Klinik Lain", "plan" => Clinic::PLAN_BASIC, "modules" => ["farmasi"]]);
        $this->asPlatformAdmin();

        // Add-on: rawat inap di luar paket Klinik
        $this->putJson("/api/platform/clinics/{$clinic->id}", ["modules" => ["farmasi", "rawat_inap"]])
            ->assertOk()
            ->assertJsonPath("data.extra_modules", ["rawat_inap"])
            ->assertJsonPath("data.active_modules", ["farmasi", "rawat_inap"]);

        // Upgrade ke Klinik Plus: rawat inap kini isi paket (bukan add-on lagi),
        // modul paket lain langsung aktif
        $this->putJson("/api/platform/clinics/{$clinic->id}", ["plan" => Clinic::PLAN_PRO])
            ->assertOk()
            ->assertJsonPath("data.extra_modules", null)
            ->assertJsonPath("data.active_modules", ["farmasi", "rawat_inap"]);

        // Turun ke paket Klinik: rawat inap mati karena bukan add-on
        $this->putJson("/api/platform/clinics/{$clinic->id}", ["plan" => Clinic::PLAN_BASIC])->assertOk();
        $this->assertFalse($clinic->fresh()->hasModule("rawat_inap"));
    }

    public function test_platform_admin_edits_plan_matrix(): void
    {
        $this->asPlatformAdmin();
        $this->getJson("/api/platform/plan-modules")->assertOk()->assertJsonPath("data.matrix.basic.0", "farmasi");

        $plans = Clinic::DEFAULT_PLAN_MODULES;
        $plans["basic"] = ["farmasi", "rawat_inap"];
        $this->putJson("/api/platform/plan-modules", ["plans" => $plans])
            ->assertOk()
            ->assertJsonPath("data.matrix.basic", ["farmasi", "rawat_inap"]);

        $this->assertSame(["farmasi", "rawat_inap"], Clinic::modulesForPlan("basic"));
        $this->assertTrue(Clinic::create(["code" => "BARU", "name" => "B", "plan" => "basic"])->hasModule("rawat_inap"));
    }

    public function test_only_platform_admin_can_edit_plan_matrix(): void
    {
        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_SUPER_ADMIN, "is_active" => true]));
        $this->getJson("/api/platform/plan-modules")->assertForbidden();
        $this->putJson("/api/platform/plan-modules", ["plans" => []])->assertForbidden();
    }
}
