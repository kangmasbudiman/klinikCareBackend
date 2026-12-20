<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\ClinicSetting;
use App\Models\Department;
use App\Models\User;
use App\Support\CurrentClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OnboardingTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $role): User
    {
        $user = User::factory()->create(["role" => $role, "is_active" => true]);
        Sanctum::actingAs($user);
        return $user;
    }

    private function step(array $steps, string $key): array
    {
        return collect($steps)->firstWhere("key", $key);
    }

    public function test_new_clinic_starts_with_nothing_done(): void
    {
        $this->login(User::ROLE_SUPER_ADMIN);

        $res = $this->getJson("/api/onboarding")->assertOk();

        $this->assertSame(0, $res->json("data.completed"));
        $this->assertSame(9, $res->json("data.total"));
        $this->assertFalse($res->json("data.all_required_done"));
    }

    public function test_steps_are_ticked_from_existing_data(): void
    {
        $this->login(User::ROLE_ADMIN_KLINIK);
        ClinicSetting::getInstance()->update(["address" => "Jl. Mawar 1", "phone" => "0211234"]);
        Department::create(["code" => "UMUM", "name" => "Poli Umum", "is_active" => true]);
        User::factory()->create(["role" => User::ROLE_DOKTER]);

        $steps = $this->getJson("/api/onboarding")->assertOk()->json("data.steps");

        $this->assertTrue($this->step($steps, "profile")["done"]);
        $this->assertTrue($this->step($steps, "departments")["done"]);
        $this->assertTrue($this->step($steps, "doctors")["done"]);
        $this->assertFalse($this->step($steps, "schedules")["done"]);
    }

    public function test_other_clinics_data_does_not_count(): void
    {
        $other = Clinic::create(["code" => "LAIN", "name" => "Klinik Lain"]);
        CurrentClinic::run($other, fn () => Department::create([
            "code" => "UMUM", "name" => "Poli Umum", "is_active" => true,
        ]));

        $this->login(User::ROLE_SUPER_ADMIN);
        $steps = $this->getJson("/api/onboarding")->assertOk()->json("data.steps");

        $this->assertFalse($this->step($steps, "departments")["done"]);
    }

    public function test_only_clinic_admins_can_see_it(): void
    {
        $this->login(User::ROLE_KASIR);

        $this->getJson("/api/onboarding")->assertForbidden();
    }
}
