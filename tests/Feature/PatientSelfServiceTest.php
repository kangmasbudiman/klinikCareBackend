<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Patient;
use App\Models\Queue;
use App\Models\QueueSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PatientSelfServiceTest extends TestCase
{
    use RefreshDatabase;

    private function makePatient(string $mrn = "RM-0001"): Patient
    {
        return Patient::create([
            "medical_record_number" => $mrn,
            "name" => "Budi {$mrn}",
            "birth_date" => "1990-05-17",
            "gender" => "male",
            "phone" => "08123456789",
        ]);
    }

    private function makeDepartment(): Department
    {
        $department = Department::forceCreate([
            "code" => "UMUM",
            "name" => "Poli Umum",
        ]);
        QueueSetting::forceCreate([
            "department_id" => $department->id,
            "prefix" => "A",
            "daily_quota" => 100,
            "is_active" => true,
        ]);

        return $department;
    }

    /** Create a waiting queue through the kiosk flow, owned by $patient */
    private function queueFor(Patient $patient, Department $department): Queue
    {
        $id = $this->postJson("/api/kiosk/take-queue", [
            "department_id" => $department->id,
        ])->json("data.id");

        $queue = Queue::findOrFail($id);
        $queue->update(["patient_id" => $patient->id]);

        return $queue;
    }

    private function actingAsPatient(Patient $patient): User
    {
        $user = $patient->createAccount("{$patient->id}@pasien.test", "rahasia123");
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_patient_can_activate_account_with_mrn_and_birth_date(): void
    {
        $patient = $this->makePatient();

        $response = $this->postJson("/api/auth/activate-patient", [
            "medical_record_number" => "RM-0001",
            "birth_date" => "1990-05-17",
            "email" => "budi@pasien.test",
            "password" => "rahasia123",
            "password_confirmation" => "rahasia123",
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath("data.user.role", "pasien")
            ->assertJsonPath("data.user.patient_id", $patient->id);
        $this->assertNotEmpty($response->json("data.token"));
        $this->assertSame(
            "budi@pasien.test",
            $patient->fresh()->user->email,
        );
    }

    public function test_activation_rejects_wrong_birth_date_and_second_activation(): void
    {
        $patient = $this->makePatient();
        $payload = [
            "medical_record_number" => "RM-0001",
            "birth_date" => "1991-01-01",
            "email" => "x@pasien.test",
            "password" => "rahasia123",
            "password_confirmation" => "rahasia123",
        ];

        $this->postJson("/api/auth/activate-patient", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors("medical_record_number");

        $patient->createAccount("first@pasien.test", "rahasia123");

        $this->postJson("/api/auth/activate-patient", [
            ...$payload,
            "birth_date" => "1990-05-17",
        ])->assertUnprocessable();
    }

    public function test_login_returns_patient_id(): void
    {
        $patient = $this->makePatient();
        $patient->createAccount("budi@pasien.test", "rahasia123");

        $this->postJson("/api/auth/login", [
            "email" => "budi@pasien.test",
            "password" => "rahasia123",
        ])->assertJsonPath("data.user.patient_id", $patient->id);
    }

    public function test_me_endpoints_only_show_own_data(): void
    {
        $department = $this->makeDepartment();
        $me = $this->makePatient("RM-0001");
        $other = $this->makePatient("RM-0002");

        $otherQueue = $this->queueFor($other, $department);

        $this->actingAsPatient($me);

        $this->getJson("/api/me/patient")
            ->assertOk()
            ->assertJsonPath("data.id", $me->id);

        $this->getJson("/api/me/queues")
            ->assertOk()
            ->assertJsonCount(0, "data");

        $this->getJson("/api/me/queues/{$otherQueue->id}")->assertNotFound();

        // Staff endpoints stay closed to patients
        $this->getJson("/api/patients/{$other->id}")->assertForbidden();
    }

    public function test_patient_takes_queue_for_self_with_position(): void
    {
        $department = $this->makeDepartment();
        $other = $this->makePatient("RM-0002");
        $me = $this->makePatient("RM-0001");

        // Someone already waiting ahead (number 0 so the next number is
        // 1 even on SQLite, where queue_date is stored with a time part)
        Queue::create([
            "queue_number" => 0,
            "queue_code" => "A-000",
            "queue_date" => now()->toDateString(),
            "patient_id" => $other->id,
            "department_id" => $department->id,
            "status" => "waiting",
        ]);

        $this->actingAsPatient($me);

        $response = $this->postJson("/api/me/queues", [
            "department_id" => $department->id,
            "patient_id" => $other->id, // must be ignored
        ])->assertCreated();

        $queueId = $response->json("data.id");
        $this->assertSame($me->id, Queue::find($queueId)->patient_id);

        $this->getJson("/api/me/queues/{$queueId}")
            ->assertOk()
            ->assertJsonPath("data.people_ahead", 1)
            ->assertJsonPath("data.position", 2);

        // No second active queue in the same department today
        $this->postJson("/api/me/queues", [
            "department_id" => $department->id,
        ])->assertUnprocessable();
    }

    public function test_patient_account_without_linked_record_gets_clear_error(): void
    {
        Sanctum::actingAs(User::factory()->create(["role" => "pasien", "is_active" => true]));

        $this->getJson("/api/me/patient")->assertStatus(409);
    }

    public function test_public_kiosk_ignores_patient_id(): void
    {
        $department = $this->makeDepartment();
        $patient = $this->makePatient();

        $response = $this->postJson("/api/kiosk/take-queue", [
            "department_id" => $department->id,
            "patient_id" => $patient->id,
        ])->assertCreated();

        $this->assertNull(Queue::find($response->json("data.id"))->patient_id);
    }

    public function test_staff_can_create_app_account_for_patient(): void
    {
        $patient = $this->makePatient();
        Sanctum::actingAs(User::factory()->create(["role" => "perawat", "is_active" => true]));

        $this->getJson("/api/patients/{$patient->id}/account")
            ->assertOk()
            ->assertJsonPath("data.has_account", false);

        $this->postJson("/api/patients/{$patient->id}/account", [
            "email" => "budi@pasien.test",
            "password" => "rahasia123",
        ])->assertCreated();

        $this->assertSame("pasien", $patient->fresh()->user->role);

        $this->postJson("/api/patients/{$patient->id}/account", [
            "email" => "lain@pasien.test",
            "password" => "rahasia123",
        ])->assertUnprocessable();
    }

    public function test_department_list_reports_remaining_quota_and_closed_departments(): void
    {
        $open = $this->makeDepartment();
        $closed = Department::forceCreate(["code" => "KLT", "name" => "Poli Kulit"]);
        $this->postJson("/api/kiosk/take-queue", ["department_id" => $open->id])->assertCreated();
        // SQLite stores date casts with a time part; store a plain date like MySQL does.
        \Illuminate\Support\Facades\DB::table("queues")->update(["queue_date" => now()->toDateString()]);

        $departments = collect($this->getJson("/api/kiosk/departments")->assertOk()->json("data"))
            ->keyBy("id");

        $this->assertTrue($departments[$open->id]["queue_open"]);
        $this->assertSame(100, $departments[$open->id]["daily_quota"]);
        $this->assertSame(99, $departments[$open->id]["remaining_quota"]);

        $this->assertFalse($departments[$closed->id]["queue_open"]);
        $this->assertSame(0, $departments[$closed->id]["remaining_quota"]);
    }
}
