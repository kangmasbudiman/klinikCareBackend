<?php

namespace Tests\Feature;

use App\Models\ClinicSetting;
use App\Models\Department;
use App\Models\MedicalRecord;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Queue;
use App\Models\User;
use App\Support\ClinicTimezone;
use App\Support\CurrentClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pekerjaan yang belum selesai dari hari sebelumnya tidak boleh "hilang",
 * dan "hari ini" mengikuti zona waktu klinik.
 */
class OpenWorklistTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Department $department;
    private Patient $patient;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true]);
        $this->department = Department::forceCreate(["code" => "UMUM", "name" => "Poli Umum"]);
        $this->patient = Patient::create(["medical_record_number" => "RM-1", "name" => "Budi", "birth_date" => "1990-01-01", "gender" => "male"]);
        Sanctum::actingAs($this->admin);
    }

    private function visit(string $date, string $queueStatus, ?string $recordStatus): array
    {
        $n = ++$this->seq;
        $queue = Queue::forceCreate([
            "queue_number" => $n, "queue_code" => sprintf("A-%03d", $n), "queue_date" => $date,
            "department_id" => $this->department->id, "patient_id" => $this->patient->id, "status" => $queueStatus,
        ]);
        $record = $recordStatus === null ? null : MedicalRecord::create([
            "record_number" => "MR-{$n}", "queue_id" => $queue->id, "patient_id" => $this->patient->id,
            "department_id" => $this->department->id, "doctor_id" => $this->admin->id,
            "visit_date" => $date, "status" => $recordStatus,
        ]);
        return [$queue, $record];
    }

    public function test_clinic_timezone_defaults_to_jakarta_and_follows_setting(): void
    {
        $this->assertSame("Asia/Jakarta", date_default_timezone_get());

        ClinicSetting::create(["name" => "Klinik Uji", "timezone" => "Asia/Makassar"]);
        CurrentClinic::set($this->clinic->fresh());
        $this->assertSame("Asia/Makassar", date_default_timezone_get());

        // Tanpa klinik (admin platform/console) kembali ke zona bawaan aplikasi
        CurrentClinic::set(null);
        $this->assertSame("UTC", date_default_timezone_get());
        ClinicTimezone::forget();
    }

    public function test_dates_are_serialized_as_plain_dates(): void
    {
        [, $record] = $this->visit("2026-12-19", "completed", "completed");
        $this->assertSame("2026-12-19", $record->fresh()->toArray()["visit_date"]);
    }

    public function test_pending_examinations_include_previous_days(): void
    {
        $yesterday = today()->subDay()->toDateString();
        $this->visit($yesterday, "in_service", null);          // dipanggil kemarin, belum diperiksa
        $this->visit($yesterday, "in_service", "in_progress");  // pemeriksaan kemarin belum selesai
        $this->visit(today()->toDateString(), "in_service", null);

        $res = $this->getJson("/api/medical-records/pending")->assertOk();
        $this->assertCount(2, $res->json("data.waiting"));
        $this->assertCount(1, $res->json("data.in_progress"));
    }

    public function test_cashier_unpaid_list_includes_previous_days(): void
    {
        [, $old] = $this->visit(today()->subDays(2)->toDateString(), "completed", "completed");
        [, $paid] = $this->visit(today()->subDay()->toDateString(), "completed", "completed");
        $paid->invoice()->create([
            "invoice_number" => "INV-1", "patient_id" => $this->patient->id, "subtotal" => 1000,
            "total_amount" => 1000, "paid_amount" => 1000, "payment_status" => "paid",
        ]);
        Prescription::create(["medical_record_id" => $old->id, "prescription_number" => "RX-1", "status" => "pending"]);

        $res = $this->getJson("/api/medical-records/completed?unpaid_only=1")->assertOk();
        $this->assertSame([$old->id], array_column($res->json("data"), "id"));
        $this->assertCount(1, $res->json("data.0.prescriptions"));

        // Riwayat per tanggal tetap bisa diminta eksplisit
        $this->getJson("/api/medical-records/completed?unpaid_only=1&date=" . today()->toDateString())
            ->assertOk()->assertJsonCount(0, "data");
    }

    public function test_prescription_counts_keep_open_prescriptions_from_previous_days(): void
    {
        [, $old] = $this->visit(today()->subDays(3)->toDateString(), "completed", "completed");
        [, $now] = $this->visit(today()->toDateString(), "completed", "completed");
        $p1 = Prescription::create(["medical_record_id" => $old->id, "prescription_number" => "RX-1", "status" => "pending"]);
        $p1->forceFill(["created_at" => now()->subDays(3)])->save();
        Prescription::create(["medical_record_id" => $now->id, "prescription_number" => "RX-2", "status" => "processed"]);

        $res = $this->getJson("/api/prescriptions?status=pending")->assertOk();
        $this->assertCount(1, $res->json("data"));
        $this->assertSame(["pending" => 1, "processed" => 1, "completed" => 0], $res->json("meta.status_counts"));
    }

    public function test_stale_queues_are_closed_but_unfinished_exams_stay_open(): void
    {
        $yesterday = today()->subDay()->toDateString();
        [$waiting] = $this->visit($yesterday, "waiting", null);
        [$called] = $this->visit($yesterday, "called", null);
        [$done] = $this->visit($yesterday, "in_service", "completed");
        [$open] = $this->visit($yesterday, "in_service", "in_progress");
        [$today] = $this->visit(today()->toDateString(), "waiting", null);

        $this->artisan("queues:close-stale")->assertSuccessful();

        $this->assertSame("skipped", $waiting->fresh()->status);
        $this->assertSame("skipped", $called->fresh()->status);
        $this->assertSame("completed", $done->fresh()->status);
        $this->assertSame("in_service", $open->fresh()->status);
        $this->assertSame("waiting", $today->fresh()->status);
    }
}
