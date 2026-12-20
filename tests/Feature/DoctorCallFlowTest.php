<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Patient;
use App\Models\Queue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Dokter bisa memanggil & memeriksa pasien langsung dari layar pemeriksaan,
 * tanpa petugas harus menekan "Panggil" lalu "Mulai Layani" di halaman antrian.
 */
class DoctorCallFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $doctor;
    private Department $department;
    private Patient $patient;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->doctor = User::factory()->create(["role" => User::ROLE_DOKTER, "is_active" => true]);
        $this->department = Department::forceCreate(["code" => "UMUM", "name" => "Poli Umum"]);
        $this->patient = Patient::create(["medical_record_number" => "RM-1", "name" => "Budi", "birth_date" => "1990-01-01", "gender" => "male"]);
        Sanctum::actingAs($this->doctor);
    }

    private function queue(string $status, ?string $date = null, bool $withPatient = true): Queue
    {
        $n = ++$this->seq;
        return Queue::forceCreate([
            "queue_number" => $n, "queue_code" => sprintf("A-%03d", $n),
            "queue_date" => $date ?? today()->toDateString(),
            "department_id" => $this->department->id,
            "patient_id" => $withPatient ? $this->patient->id : null,
            "status" => $status,
        ]);
    }

    public function test_pending_lists_waiting_and_called_queues_of_today(): void
    {
        $waiting = $this->queue("waiting");
        $called = $this->queue("called");
        $serving = $this->queue("in_service");
        $this->queue("waiting", today()->subDay()->toDateString()); // antrian basi kemarin
        $this->queue("completed");

        $res = $this->getJson("/api/medical-records/pending")->assertOk();
        // urutan: sedang dilayani, sudah dipanggil, lalu menunggu
        $this->assertSame([$serving->id, $called->id, $waiting->id], array_column($res->json("data.waiting"), "id"));
    }

    public function test_starting_examination_from_waiting_queue_calls_and_starts_it(): void
    {
        $queue = $this->queue("waiting");

        $res = $this->postJson("/api/medical-records", ["queue_id" => $queue->id])->assertCreated();

        $queue->refresh();
        $this->assertSame("in_service", $queue->status);
        $this->assertNotNull($queue->called_at);
        $this->assertNotNull($queue->started_at);
        $this->assertSame($this->doctor->id, $queue->served_by);
        $this->assertSame($queue->id, $res->json("data.queue_id"));
    }

    public function test_cannot_examine_cancelled_queue_or_queue_without_patient(): void
    {
        $this->postJson("/api/medical-records", ["queue_id" => $this->queue("cancelled")->id])->assertStatus(422);
        $this->postJson("/api/medical-records", ["queue_id" => $this->queue("waiting", null, false)->id])->assertStatus(422);
    }

    public function test_taking_queue_creates_default_setting_and_links_patient(): void
    {
        $res = $this->postJson("/api/queues/take", [
            "department_id" => $this->department->id,
            "patient_id" => $this->patient->id,
        ])->assertSuccessful();

        $this->assertSame("U-001", $res->json("data.queue_code"));
        $this->assertSame($this->patient->id, $res->json("data.patient_id"));
        $this->assertTrue(\App\Models\QueueSetting::where("department_id", $this->department->id)->value("is_active"));

        // Poli kedua dengan huruf awal sama mendapat prefix lain
        $gigi = Department::forceCreate(["code" => "UGD", "name" => "Poli Umum 2"]);
        $this->postJson("/api/queues/take", ["department_id" => $gigi->id])->assertSuccessful();
        $this->assertNotSame("U", \App\Models\QueueSetting::where("department_id", $gigi->id)->value("prefix"));
    }
}
