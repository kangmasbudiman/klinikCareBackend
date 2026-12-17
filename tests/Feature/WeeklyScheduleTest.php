<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DoctorSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WeeklyScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function schedule(Department $dept, User $doctor, int $day, string $start, bool $active = true): DoctorSchedule
    {
        return DoctorSchedule::create([
            "doctor_id" => $doctor->id,
            "department_id" => $dept->id,
            "day_of_week" => $day,
            "start_time" => $start,
            "end_time" => "12:00",
            "quota" => 20,
            "is_active" => $active,
        ]);
    }

    public function test_public_weekly_schedule_lists_active_schedules_in_active_departments(): void
    {
        $umum = Department::forceCreate(["code" => "UMUM", "name" => "Poli Umum", "is_active" => true]);
        $tutup = Department::forceCreate(["code" => "TUTUP", "name" => "Poli Tutup", "is_active" => false]);
        $doctor = User::factory()->create(["role" => "dokter", "name" => "dr. Sari"]);

        $this->schedule($umum, $doctor, 3, "09:00");
        $this->schedule($umum, $doctor, 1, "08:00");
        $this->schedule($umum, $doctor, 2, "08:00", active: false);
        $this->schedule($tutup, $doctor, 1, "08:00");

        $res = $this->getJson("/api/kiosk/doctor-schedules")->assertOk();

        $res->assertJsonCount(2, "data")
            ->assertJsonPath("data.0.day_of_week", 1)
            ->assertJsonPath("data.0.day_label", "Senin")
            ->assertJsonPath("data.0.doctor.name", "dr. Sari")
            ->assertJsonPath("data.0.department.name", "Poli Umum")
            ->assertJsonPath("data.1.day_of_week", 3)
            ->assertJsonMissingPath("data.0.doctor.email");
        $this->assertArrayHasKey("today", $res->json());
    }

    public function test_weekly_schedule_can_filter_by_department(): void
    {
        $a = Department::forceCreate(["code" => "A", "name" => "Poli A", "is_active" => true]);
        $b = Department::forceCreate(["code" => "B", "name" => "Poli B", "is_active" => true]);
        $doctor = User::factory()->create(["role" => "dokter"]);
        $this->schedule($a, $doctor, 1, "08:00");
        $this->schedule($b, $doctor, 1, "08:00");

        $this->getJson("/api/kiosk/doctor-schedules?department_id={$b->id}")
            ->assertOk()
            ->assertJsonCount(1, "data")
            ->assertJsonPath("data.0.department.id", $b->id);
    }
}
