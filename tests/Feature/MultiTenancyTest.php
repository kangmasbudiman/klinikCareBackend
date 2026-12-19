<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Concerns\BelongsToClinic;
use App\Models\Department;
use App\Models\Patient;
use App\Models\QueueSetting;
use App\Models\Role;
use App\Models\User;
use App\Support\CurrentClinic;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Isolasi data antar klinik. Klinik A = klinik default tes ($this->clinic).
 */
class MultiTenancyTest extends TestCase
{
    use RefreshDatabase;

    private Clinic $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->other = Clinic::create(["code" => "LAIN", "name" => "Klinik Lain"]);
    }

    /** Jalankan $fn sebagai data milik klinik $clinic. */
    private function in(Clinic $clinic, callable $fn): mixed
    {
        return CurrentClinic::run($clinic, $fn);
    }

    private function patient(string $mrn, string $nik = null): Patient
    {
        return Patient::create([
            "medical_record_number" => $mrn,
            "nik" => $nik,
            "name" => "Pasien {$mrn}",
            "birth_date" => "1990-01-01",
            "gender" => "male",
        ]);
    }

    private function department(string $code = "UMUM"): Department
    {
        $d = Department::forceCreate(["code" => $code, "name" => "Poli {$code}"]);
        QueueSetting::forceCreate(["department_id" => $d->id, "prefix" => "A", "daily_quota" => 50, "is_active" => true]);
        return $d;
    }

    private function staff(?Clinic $clinic = null, string $role = User::ROLE_ADMIN_KLINIK): User
    {
        return $this->in($clinic ?? $this->clinic, fn() => User::factory()->create(["role" => $role, "is_active" => true]));
    }

    public function test_every_tenant_table_has_clinic_id_and_model_uses_scope(): void
    {
        foreach (Tenancy::scopedTables() as $table) {
            $this->assertTrue(Schema::hasColumn($table, "clinic_id"), "{$table} tanpa clinic_id");
        }

        foreach (glob(app_path("Models/*.php")) as $file) {
            $class = "App\\Models\\" . basename($file, ".php");
            if (!is_subclass_of($class, Model::class)) {
                continue;
            }
            $table = (new $class())->getTable();
            if (in_array($table, Tenancy::scopedTables(), true)) {
                $this->assertContains(BelongsToClinic::class, class_uses_recursive($class), "{$class} tidak memakai BelongsToClinic");
            }
        }
    }

    public function test_staff_only_sees_and_touches_own_clinic_patients(): void
    {
        $mine = $this->patient("RM-A1");
        $theirs = $this->in($this->other, fn() => $this->patient("RM-B1"));

        Sanctum::actingAs($this->staff());

        $ids = collect($this->getJson("/api/patients")->assertOk()->json("data"))->pluck("id");
        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($theirs->id));

        $this->getJson("/api/patients/{$theirs->id}")->assertNotFound();
        $this->putJson("/api/patients/{$theirs->id}", ["name" => "Diubah"])->assertNotFound();
        $this->deleteJson("/api/patients/{$theirs->id}")->assertNotFound();
        $this->assertSame("Pasien RM-B1", Patient::withoutGlobalScopes()->find($theirs->id)->name);
    }

    public function test_header_cannot_switch_clinic_for_logged_in_user(): void
    {
        $theirs = $this->in($this->other, fn() => $this->patient("RM-B1"));
        Sanctum::actingAs($this->staff());

        $this->withHeaders(["X-Clinic-Code" => "LAIN"])
            ->getJson("/api/patients/{$theirs->id}")
            ->assertNotFound();
    }

    public function test_cannot_reference_other_clinic_records_in_input(): void
    {
        $theirDept = $this->in($this->other, fn() => $this->department("GIGI"));
        Sanctum::actingAs($this->staff());

        $this->postJson("/api/queues/take", ["department_id" => $theirDept->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors("department_id");
    }

    public function test_codes_and_numbers_are_unique_per_clinic_only(): void
    {
        $this->patient("RM-0001", "3201010101010001");
        $this->department("UMUM");

        // Nomor RM, NIK, dan kode poli yang sama boleh di klinik lain
        $this->in($this->other, function () {
            $this->patient("RM-0001", "3201010101010001");
            $this->department("UMUM");
        });

        // Validasi unique juga per klinik
        Sanctum::actingAs($this->staff($this->other));
        $this->postJson("/api/patients", [
            "name" => "Baru",
            "nik" => "3201010101010001",
            "birth_date" => "1991-01-01",
            "gender" => "female",
            "patient_type" => "umum",
        ])->assertStatus(422)->assertJsonValidationErrors("nik");

        Sanctum::actingAs($this->staff());
        $this->postJson("/api/patients", [
            "name" => "Baru",
            "nik" => "3201010101010002",
            "birth_date" => "1991-01-01",
            "gender" => "female",
            "patient_type" => "umum",
        ])->assertCreated();

        // Nomor RM otomatis dihitung per klinik
        $fresh = Clinic::create(["code" => "BARU", "name" => "Klinik Baru"]);
        $this->assertStringEndsWith("-0001", $this->in($fresh, fn() => Patient::generateMedicalRecordNumber()));
        $this->assertStringEndsWith("-0003", $this->in($this->clinic, fn() => Patient::generateMedicalRecordNumber()));
    }

    public function test_guest_routes_need_a_valid_clinic_code(): void
    {
        $this->department("UMUM");
        $this->in($this->other, fn() => $this->department("LAIN"));

        $this->defaultHeaders = [];
        $this->getJson("/api/kiosk/departments")->assertNotFound()->assertJsonPath("code", "clinic_required");
        $this->getJson("/api/kiosk/departments", ["X-Clinic-Code" => "TIDAKADA"])->assertNotFound();

        $codes = collect($this->getJson("/api/kiosk/departments", ["X-Clinic-Code" => "lain"])->assertOk()->json("data"))->pluck("code");
        $this->assertEquals(["LAIN"], $codes->all());

        $this->getJson("/api/clinic-info?clinic=TEST")->assertOk();
    }

    public function test_kiosk_queue_is_created_in_the_named_clinic(): void
    {
        $dept = $this->in($this->other, fn() => $this->department("GIGI"));

        $this->defaultHeaders = [];
        $id = $this->postJson("/api/kiosk/take-queue", ["department_id" => $dept->id], ["X-Clinic-Code" => "LAIN"])
            ->assertCreated()->json("data.id");

        $this->assertSame($this->other->id, \App\Models\Queue::withoutGlobalScopes()->find($id)->clinic_id);

        // Poli klinik lain tidak bisa dipakai lewat kiosk klinik ini
        $this->postJson("/api/kiosk/take-queue", ["department_id" => $dept->id], ["X-Clinic-Code" => "TEST"])
            ->assertStatus(422);
    }

    public function test_patient_activation_matches_record_in_the_named_clinic_only(): void
    {
        $this->patient("RM-0001");
        $theirs = $this->in($this->other, fn() => $this->patient("RM-0001"));

        $this->defaultHeaders = [];
        $this->postJson("/api/auth/activate-patient", [
            "medical_record_number" => "RM-0001",
            "birth_date" => "1990-01-01",
            "email" => "pasien@lain.test",
            "password" => "rahasia123",
            "password_confirmation" => "rahasia123",
        ], ["X-Clinic-Code" => "LAIN"])->assertCreated()
            ->assertJsonPath("data.user.clinic.code", "LAIN");

        $this->assertNotNull(Patient::withoutGlobalScopes()->find($theirs->id)->user_id);
        $user = User::withoutGlobalScopes()->where("email", "pasien@lain.test")->first();
        $this->assertSame($this->other->id, $user->clinic_id);
    }

    public function test_suspended_clinic_is_blocked(): void
    {
        $user = $this->staff();
        $user->forceFill(["password" => "rahasia123"])->save();
        $this->clinic->update(["subscription_ends_at" => now()->subDay()->toDateString()]);

        $this->defaultHeaders = []; // web login tidak mengirim kode klinik
        $this->postJson("/api/auth/login", ["email" => $user->email, "password" => "rahasia123"])
            ->assertStatus(422);

        Sanctum::actingAs($user);
        $this->getJson("/api/patients")->assertForbidden()->assertJsonPath("code", "clinic_suspended");
        $this->getJson("/api/auth/me")->assertOk()->assertJsonPath("data.clinic.is_active", false);
    }

    public function test_platform_admin_manages_clinics_but_cannot_read_clinic_data(): void
    {
        $platform = CurrentClinic::run(null, fn() => tap(new User([
            "name" => "Pemilik", "email" => "owner@platform.test", "password" => "rahasia123",
            "role" => User::ROLE_PLATFORM_ADMIN, "is_active" => true,
        ]))->save());
        $platform = User::withoutGlobalScopes()->where("email", "owner@platform.test")->first();
        $this->assertNull($platform->clinic_id);

        Sanctum::actingAs($platform);
        $this->getJson("/api/patients")->assertForbidden();

        $this->postJson("/api/platform/clinics", [
            "code" => "sehat",
            "name" => "Klinik Sehat",
            "plan" => "basic",
            "admin_name" => "Admin Sehat",
            "admin_email" => "admin@sehat.test",
            "admin_password" => "rahasia123",
        ])->assertCreated()->assertJsonPath("data.code", "SEHAT");

        $sehat = Clinic::where("code", "SEHAT")->first();
        $this->in($sehat, function () {
            $this->assertSame("Klinik Sehat", \App\Models\ClinicSetting::getInstance()->name);
            $this->assertTrue(Role::where("name", "super_admin")->exists());
        });
        $this->assertGreaterThanOrEqual(3, collect($this->getJson("/api/platform/clinics")->assertOk()->json("data"))->count());

        // Admin klinik baru bisa login dan hanya melihat kliniknya
        $this->app["auth"]->forgetGuards();
        $this->postJson("/api/auth/login", ["email" => "admin@sehat.test", "password" => "rahasia123"])
            ->assertOk()->assertJsonPath("data.user.clinic.code", "SEHAT");
    }

    public function test_clinic_super_admin_cannot_use_platform_routes(): void
    {
        Sanctum::actingAs($this->staff(null, User::ROLE_SUPER_ADMIN));
        $this->getJson("/api/platform/clinics")->assertForbidden();
        $this->postJson("/api/platform/icd-codes", ["code" => "X00"])->assertForbidden();
    }
}
