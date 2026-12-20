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
        $user = $this->staff(null, User::ROLE_KASIR);
        $user->forceFill(["password" => "rahasia123"])->save();
        $this->clinic->update(["subscription_ends_at" => now()->subDay()->toDateString()]);

        $this->defaultHeaders = []; // web login tidak mengirim kode klinik
        $this->postJson("/api/auth/login", ["email" => $user->email, "password" => "rahasia123"])
            ->assertStatus(422);

        Sanctum::actingAs($user);
        $this->getJson("/api/patients")->assertForbidden()->assertJsonPath("code", "subscription_expired");
        $this->getJson("/api/auth/me")->assertOk()->assertJsonPath("data.clinic.is_active", false);

        // Dinonaktifkan admin platform: kode berbeda
        $this->clinic->update(["is_active" => false]);
        $this->getJson("/api/patients")->assertForbidden()->assertJsonPath("code", "clinic_suspended");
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

    private function platformAdmin(): User
    {
        CurrentClinic::run(null, fn() => (new User([
            "name" => "Pemilik", "email" => "owner2@platform.test", "password" => "rahasia123",
            "role" => User::ROLE_PLATFORM_ADMIN, "is_active" => true,
        ]))->save());
        return User::withoutGlobalScopes()->where("email", "owner2@platform.test")->first();
    }

    public function test_platform_admin_manages_global_icd_codes_and_permissions(): void
    {
        Sanctum::actingAs($this->platformAdmin());

        // ICD: buat, baca, ubah, nonaktifkan
        $id = $this->postJson("/api/platform/icd-codes", [
            "code" => "Z99.9", "type" => "icd10", "name_id" => "Uji pusat",
        ])->assertCreated()->json("data.id");
        $this->getJson("/api/platform/icd-codes?search=Z99.9")->assertOk()->assertJsonPath("data.0.code", "Z99.9");
        $this->getJson("/api/platform/icd-codes/stats")->assertOk();
        $this->putJson("/api/platform/icd-codes/{$id}", [
            "code" => "Z99.9", "type" => "icd10", "name_id" => "Uji pusat diubah",
        ])->assertOk()->assertJsonPath("data.name_id", "Uji pusat diubah");
        $this->patchJson("/api/platform/icd-codes/{$id}/toggle-status")->assertOk();

        // Hak akses: buat, baca, hapus
        $pid = $this->postJson("/api/platform/permissions", [
            "name" => "laporan_uji.view", "display_name" => "Lihat Laporan Uji",
            "module" => "laporan_uji", "action" => "view",
        ])->assertCreated()->json("data.id");
        $this->getJson("/api/platform/permissions/grouped")->assertOk();
        $this->getJson("/api/platform/permissions?search=laporan_uji")->assertOk()->assertJsonPath("data.0.id", $pid);
        $this->deleteJson("/api/platform/permissions/{$pid}")->assertOk();

        // Klinik tetap bisa membaca kode buatan pusat
        $this->app["auth"]->forgetGuards();
        Sanctum::actingAs($this->staff());
        $this->getJson("/api/icd-codes?search=Z99.9")->assertOk()->assertJsonPath("data.0.code", "Z99.9");
        $this->putJson("/api/icd-codes/{$id}", ["code" => "Z99.9"])->assertStatus(405);
    }

    public function test_icd_code_used_in_any_clinic_diagnosis_cannot_be_deleted(): void
    {
        Sanctum::actingAs($this->platformAdmin());
        $id = $this->postJson("/api/platform/icd-codes", [
            "code" => "Z88.1", "type" => "icd10", "name_id" => "Dipakai",
        ])->assertCreated()->json("data.id");

        // Rekam medis palsu: cek FK ditunda sampai commit (tes di-rollback)
        \Illuminate\Support\Facades\DB::statement("PRAGMA defer_foreign_keys = ON");
        \Illuminate\Support\Facades\DB::table("medical_record_diagnoses")->insert([
            "clinic_id" => $this->other->id, "medical_record_id" => 999,
            "icd_code" => "Z88.1", "diagnosis_type" => "primary",
        ]);

        $this->deleteJson("/api/platform/icd-codes/{$id}")->assertStatus(422);
    }

    public function test_permission_used_by_a_clinic_role_cannot_be_deleted(): void
    {
        $permission = \App\Models\Permission::create([
            "name" => "laporan_uji.view", "display_name" => "Lihat Laporan Uji",
            "module" => "laporan_uji", "action" => "view",
        ]);
        $this->in($this->other, fn() => Role::create(["name" => "kasir_uji", "display_name" => "Kasir Uji"])
            ->permissions()->attach($permission->id));

        Sanctum::actingAs($this->platformAdmin());
        $this->deleteJson("/api/platform/permissions/{$permission->id}")
            ->assertStatus(422)
            ->assertJsonPath("success", false);
        $this->assertDatabaseHas("permissions", ["id" => $permission->id]);
    }
}
