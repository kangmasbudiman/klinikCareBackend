<?php

namespace Tests\Feature;

use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PatientAccountManagementTest extends TestCase
{
    use RefreshDatabase;

    private Patient $patient;
    private User $patientUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->patient = Patient::create([
            "medical_record_number" => "RM-0101",
            "name" => "Siti",
            "birth_date" => "1992-02-02",
            "gender" => "female",
        ]);
        $this->patientUser = $this->patient->createAccount("siti@pasien.test", "rahasia123");
        $this->patientUser->createToken("mobile");

        Sanctum::actingAs(User::factory()->create(["role" => "perawat", "is_active" => true]));
    }

    public function test_staff_can_reset_patient_password(): void
    {
        $this->postJson("/api/patients/{$this->patient->id}/account/reset-password", [
            "password" => "PasswordBaru1",
        ])->assertOk();

        $user = $this->patientUser->fresh();
        $this->assertTrue(Hash::check("PasswordBaru1", $user->password));
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_reset_requires_min_length(): void
    {
        $this->postJson("/api/patients/{$this->patient->id}/account/reset-password", [
            "password" => "pendek",
        ])->assertUnprocessable()->assertJsonValidationErrors("password");
    }

    public function test_staff_can_deactivate_and_reactivate(): void
    {
        $this->patchJson("/api/patients/{$this->patient->id}/account/status", [
            "is_active" => false,
        ])->assertOk()->assertJsonPath("data.is_active", false);

        $user = $this->patientUser->fresh();
        $this->assertFalse((bool) $user->is_active);
        $this->assertSame(0, $user->tokens()->count());

        $this->patchJson("/api/patients/{$this->patient->id}/account/status", [
            "is_active" => true,
        ])->assertOk()->assertJsonPath("data.is_active", true);
    }

    public function test_returns_404_when_patient_has_no_account(): void
    {
        $other = Patient::create([
            "medical_record_number" => "RM-0102",
            "name" => "Tanpa Akun",
            "birth_date" => "1990-01-01",
            "gender" => "male",
        ]);

        $this->patchJson("/api/patients/{$other->id}/account/status", [
            "is_active" => false,
        ])->assertNotFound();
    }

    public function test_cashier_cannot_manage_account(): void
    {
        Sanctum::actingAs(User::factory()->create(["role" => "kasir", "is_active" => true]));

        $this->patchJson("/api/patients/{$this->patient->id}/account/status", [
            "is_active" => false,
        ])->assertForbidden();
    }
}
