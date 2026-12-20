<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\User;
use App\Support\CurrentClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SubscriptionInfoTest extends TestCase
{
    use RefreshDatabase;

    private function asAdmin(): void
    {
        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true]));
    }

    public function test_admin_sees_plan_status_and_modules(): void
    {
        $this->clinic->update([
            "plan" => Clinic::PLAN_BASIC,
            "subscription_ends_at" => now()->addDays(10)->toDateString(),
            "modules" => ["farmasi"],
            "extra_modules" => ["rawat_inap"],
        ]);
        $this->asAdmin();

        $this->getJson("/api/subscription")
            ->assertOk()
            ->assertJsonPath("data.plan_label", "Klinik")
            ->assertJsonPath("data.status", "expiring")
            ->assertJsonPath("data.days_left", 10)
            ->assertJsonPath("data.extra_modules", ["rawat_inap"])
            ->assertJsonPath("data.active_modules", ["farmasi"])
            ->assertJsonPath("data.contact.whatsapp", null);
    }

    public function test_status_values(): void
    {
        $this->asAdmin();
        $this->clinic->update(["plan" => Clinic::PLAN_PRO, "subscription_ends_at" => null]);
        $this->getJson("/api/subscription")->assertJsonPath("data.status", "active")->assertJsonPath("data.days_left", null);

        $this->clinic->update(["subscription_ends_at" => now()->addDays(60)->toDateString()]);
        $this->getJson("/api/subscription")->assertJsonPath("data.status", "active");

        $this->clinic->update(["plan" => Clinic::PLAN_TRIAL, "subscription_ends_at" => now()->addDays(3)->toDateString()]);
        $this->getJson("/api/subscription")->assertJsonPath("data.status", "trial")->assertJsonPath("data.days_left", 3);
    }

    public function test_staff_cannot_see_subscription(): void
    {
        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_KASIR, "is_active" => true]));
        $this->getJson("/api/subscription")->assertForbidden();
    }

    public function test_platform_admin_sets_sales_contact(): void
    {
        CurrentClinic::set(null);
        Sanctum::actingAs(User::factory()->create([
            "role" => User::ROLE_PLATFORM_ADMIN, "clinic_id" => null, "is_active" => true,
        ]));
        $this->putJson("/api/platform/sales-contact", ["whatsapp" => "0812-3456-7890", "email" => "sales@clinexa.test"])
            ->assertOk()
            ->assertJsonPath("data.contact.whatsapp", "6281234567890");
        $this->putJson("/api/platform/sales-contact", ["whatsapp" => "abc"])->assertUnprocessable();

        CurrentClinic::set($this->clinic);
        $this->asAdmin();
        $this->getJson("/api/subscription")->assertJsonPath("data.contact.email", "sales@clinexa.test");
    }
}
