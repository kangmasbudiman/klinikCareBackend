<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\MedicalRecord;
use App\Models\Patient;
use App\Models\Queue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OdontogramTest extends TestCase
{
    use RefreshDatabase;

    private User $doctor;
    private Patient $patient;
    private Department $department;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->doctor = User::factory()->create(["role" => User::ROLE_DOKTER, "is_active" => true]);
        $this->department = Department::forceCreate(["code" => "GIGI", "name" => "Poli Gigi"]);
        $this->patient = Patient::create(["medical_record_number" => "RM-1", "name" => "Sari", "birth_date" => "1990-01-01", "gender" => "female"]);
        Sanctum::actingAs($this->doctor);
    }

    private function record(string $status = "in_progress"): MedicalRecord
    {
        $n = ++$this->seq;
        $queue = Queue::forceCreate([
            "queue_number" => $n, "queue_code" => "G-00$n", "queue_date" => today()->toDateString(),
            "department_id" => $this->department->id, "patient_id" => $this->patient->id, "status" => "in_service",
        ]);
        return MedicalRecord::create([
            "record_number" => "MR-$n", "queue_id" => $queue->id, "patient_id" => $this->patient->id,
            "department_id" => $this->department->id, "doctor_id" => $this->doctor->id,
            "visit_date" => today()->toDateString(), "status" => $status,
        ]);
    }

    public function test_chart_accumulates_across_visits(): void
    {
        $first = $this->record();
        $this->postJson("/api/medical-records/{$first->id}/odontogram", ["entries" => [
            ["tooth" => 36, "surfaces" => ["O", "M"], "condition" => "karies"],
            ["tooth" => 18, "condition" => "perlu_cabut"],
        ]])->assertCreated();
        $first->update(["status" => "completed"]);

        $second = $this->record();
        $this->postJson("/api/medical-records/{$second->id}/odontogram", ["entries" => [
            ["tooth" => 36, "surfaces" => ["O"], "condition" => "tambalan_komposit", "treatment" => "Tambal komposit"],
            ["tooth" => 18, "condition" => "hilang", "treatment" => "Pencabutan"],
        ]])->assertCreated();

        $res = $this->getJson("/api/patients/{$this->patient->id}/odontogram")->assertOk();
        $this->assertSame(["O" => "tambalan_komposit", "M" => "karies"], $res->json("data.state.36.surfaces"));
        $this->assertSame("hilang", $res->json("data.state.18.condition"));
        $this->assertCount(4, $res->json("data.entries"));

        // "sehat" pada satu permukaan menghapus tandanya saja
        $this->postJson("/api/medical-records/{$second->id}/odontogram", ["entries" => [
            ["tooth" => 36, "surfaces" => ["M"], "condition" => "sehat"],
        ]])->assertCreated();
        $this->assertSame(["O" => "tambalan_komposit"],
            $this->getJson("/api/patients/{$this->patient->id}/odontogram")->json("data.state.36.surfaces"));
    }

    public function test_validation_and_locking(): void
    {
        $open = $this->record();
        $this->postJson("/api/medical-records/{$open->id}/odontogram", ["entries" => [["tooth" => 19, "condition" => "karies"]]])
            ->assertStatus(422);
        $this->postJson("/api/medical-records/{$open->id}/odontogram", ["entries" => [["tooth" => 11, "condition" => "karies"]]])
            ->assertStatus(422); // karies butuh permukaan

        $done = $this->record("completed");
        $this->postJson("/api/medical-records/{$done->id}/odontogram", ["entries" => [["tooth" => 11, "condition" => "mahkota"]]])
            ->assertStatus(422);

        $id = $this->postJson("/api/medical-records/{$open->id}/odontogram", ["entries" => [["tooth" => 55, "condition" => "belum_erupsi"]]])
            ->assertCreated()->json("data.0.id");
        $this->deleteJson("/api/odontogram-entries/$id")->assertOk();
    }

    public function test_requires_dental_module(): void
    {
        $this->clinic->forceFill(["modules" => ["farmasi"]])->save();
        $this->getJson("/api/patients/{$this->patient->id}/odontogram")->assertStatus(403);
    }
}
