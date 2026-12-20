<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\ClinicSetting;
use App\Models\Role;
use App\Models\User;
use App\Support\CurrentClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClinicRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return [
            "clinic_name" => "Klinik Sehat Sentosa",
            "code" => "sehat",
            "owner_name" => "dr. Rina",
            "phone" => "08123456789",
            "email" => "rina@sehat.test",
            "password" => "rahasia123",
            "password_confirmation" => "rahasia123",
            ...$overrides,
        ];
    }

    public function test_clinic_can_sign_up_for_a_trial_and_log_in(): void
    {
        $this->travelTo(now()->startOfDay()->setTime(10, 0));

        $this->postJson("/api/clinic-registration", $this->payload())
            ->assertCreated()
            ->assertJsonPath("data.code", "SEHAT")
            ->assertJsonPath("data.plan", "trial")
            ->assertJsonPath("data.subscription_ends_at", now()->addDays(14)->toDateString());

        $clinic = Clinic::where("code", "SEHAT")->firstOrFail();
        $this->assertSame(Clinic::VIA_SELF_SIGNUP, $clinic->registered_via);
        $this->assertSame("dr. Rina", $clinic->contact_name);
        CurrentClinic::run($clinic, function () {
            $this->assertSame("Klinik Sehat Sentosa", ClinicSetting::getInstance()->name);
            $this->assertTrue(Role::where("name", "super_admin")->exists());
            $this->assertSame(User::ROLE_SUPER_ADMIN, User::where("email", "rina@sehat.test")->value("role"));
        });

        $this->withHeaders([])->postJson("/api/auth/login", [
            "email" => "rina@sehat.test", "password" => "rahasia123",
        ])->assertOk()->assertJsonPath("data.user.clinic.code", "SEHAT");
    }

    public function test_trial_expiry_locks_clinic_but_owner_can_renew(): void
    {
        $this->postJson("/api/clinic-registration", $this->payload())->assertCreated();
        $this->travel(15)->days();

        // Pemilik (admin klinik) tetap bisa masuk, tapi hanya ke halaman Langganan
        $this->withHeaders([])->postJson("/api/auth/login", [
            "email" => "rina@sehat.test", "password" => "rahasia123",
        ])->assertOk();

        \Laravel\Sanctum\Sanctum::actingAs(User::withoutGlobalScopes()->where("email", "rina@sehat.test")->first());
        $this->getJson("/api/patients")
            ->assertForbidden()->assertJsonPath("code", "subscription_expired");
        $this->getJson("/api/subscription")
            ->assertOk()->assertJsonPath("data.status", "expired");
    }

    public function test_code_and_email_must_be_unique_and_valid(): void
    {
        $this->postJson("/api/clinic-registration", $this->payload(["code" => "TEST"]))
            ->assertStatus(422)->assertJsonValidationErrors("code");
        $this->postJson("/api/clinic-registration", $this->payload(["code" => "a b"]))
            ->assertStatus(422)->assertJsonValidationErrors("code");

        User::factory()->create(["email" => "rina@sehat.test"]);
        $this->postJson("/api/clinic-registration", $this->payload())
            ->assertStatus(422)->assertJsonValidationErrors("email");
    }

    public function test_check_code_reports_availability_and_suggests_a_code(): void
    {
        $this->getJson("/api/clinic-registration/check-code?code=test&name=Klinik%20Test")
            ->assertOk()
            ->assertJsonPath("data.valid", true)
            ->assertJsonPath("data.available", false)
            ->assertJsonPath("data.suggestion", "TEST2")
            ->assertJsonPath("data.trial_days", 14)
            ->assertJsonPath("data.open", true);

        $this->getJson("/api/clinic-registration/check-code?code=baru1")
            ->assertJsonPath("data.available", true);
    }

    /** Cek kode berulang saat mengetik tidak boleh menghabiskan jatah pendaftaran. */
    public function test_checking_codes_while_typing_does_not_block_sign_up(): void
    {
        foreach (["K", "KL", "KLI", "KLIN", "KLINI", "KLINIK", "KLINIK2", "KLINIK3"] as $code) {
            $this->getJson("/api/clinic-registration/check-code?code={$code}")->assertOk();
        }
        $this->postJson("/api/auth/login", ["email" => "x@x.id", "password" => "salah"]);

        $this->postJson("/api/clinic-registration", $this->payload())->assertCreated();
    }

    public function test_self_signup_can_be_turned_off(): void
    {
        config(["clinexa.self_signup" => false]);
        $this->postJson("/api/clinic-registration", $this->payload())->assertForbidden();
        $this->assertFalse(Clinic::where("code", "SEHAT")->exists());
    }
}
