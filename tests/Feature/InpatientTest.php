<?php

namespace Tests\Feature;

use App\Models\Admission;
use App\Models\Clinic;
use App\Models\InpatientBed;
use App\Models\InpatientRoom;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\User;
use App\Support\CurrentClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InpatientTest extends TestCase
{
    use RefreshDatabase;

    private User $doctor;
    private Patient $patient;
    private InpatientRoom $vip;
    private InpatientRoom $kelas2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clinic->update(["modules" => ["rawat_inap"]]);
        $this->doctor = User::factory()->create(["role" => User::ROLE_DOKTER, "is_active" => true]);
        $this->patient = $this->makePatient("RM001");
        $this->vip = InpatientRoom::create(["code" => "VIP1", "name" => "Melati", "room_class" => "vip", "daily_rate" => 500000]);
        $this->vip->beds()->create(["code" => "A"]);
        $this->kelas2 = InpatientRoom::create(["code" => "K2", "name" => "Mawar", "room_class" => "kelas_2", "daily_rate" => 200000]);
        $this->kelas2->beds()->create(["code" => "A"]);
        $this->kelas2->beds()->create(["code" => "B"]);
    }

    private function makePatient(string $mrn): Patient
    {
        return Patient::create([
            "medical_record_number" => $mrn, "name" => "Pasien {$mrn}",
            "birth_date" => "1990-01-01", "gender" => "male",
        ]);
    }

    private function login(string $role = User::ROLE_PERAWAT): User
    {
        $user = User::factory()->create(["role" => $role, "is_active" => true]);
        Sanctum::actingAs($user);
        return $user;
    }

    private function admit(?InpatientBed $bed = null, ?Patient $patient = null)
    {
        return $this->postJson("/api/inpatient/admissions", [
            "patient_id" => ($patient ?? $this->patient)->id,
            "doctor_id" => $this->doctor->id,
            "inpatient_bed_id" => ($bed ?? $this->vip->beds->first())->id,
            "admission_diagnosis" => "Demam berdarah",
        ]);
    }

    public function test_admit_patient_occupies_bed(): void
    {
        $this->login();

        $this->admit()->assertCreated()->assertJsonPath("data.status", "active");

        $bed = $this->vip->beds->first()->fresh();
        $this->assertSame(InpatientBed::STATUS_OCCUPIED, $bed->status);
        $this->getJson("/api/inpatient/rooms")->assertOk()
            ->assertJsonPath("stats.occupied", 1)
            ->assertJsonPath("stats.available", 2);
    }

    public function test_cannot_use_occupied_bed_or_admit_twice(): void
    {
        $this->login();
        $this->admit()->assertCreated();

        $this->admit(null, $this->makePatient("RM002"))->assertUnprocessable()->assertJsonValidationErrors("inpatient_bed_id");
        $this->admit($this->kelas2->beds->first())->assertUnprocessable()->assertJsonValidationErrors("patient_id");
    }

    public function test_doctor_must_be_a_doctor(): void
    {
        $this->login();
        $nurse = User::factory()->create(["role" => User::ROLE_PERAWAT]);

        $this->postJson("/api/inpatient/admissions", [
            "patient_id" => $this->patient->id, "doctor_id" => $nurse->id,
            "inpatient_bed_id" => $this->vip->beds->first()->id, "admission_diagnosis" => "X",
        ])->assertUnprocessable()->assertJsonValidationErrors("doctor_id");
    }

    public function test_full_stay_bills_rooms_per_night_and_charges(): void
    {
        $this->login();
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(10, 0));
        $id = $this->admit()->json("data.id");

        // 2 malam di VIP, lalu pindah ke kelas 2
        $this->travelTo(now()->setDate(2026, 12, 3)->setTime(9, 0));
        $this->postJson("/api/inpatient/admissions/{$id}/transfer", [
            "inpatient_bed_id" => $this->kelas2->beds->first()->id,
        ])->assertOk();
        $this->assertSame(InpatientBed::STATUS_CLEANING, $this->vip->beds->first()->fresh()->status);

        $this->postJson("/api/inpatient/admissions/{$id}/notes", [
            "subjective" => "Masih demam", "temperature" => 38.2,
        ])->assertCreated();
        $this->postJson("/api/inpatient/admissions/{$id}/charges", [
            "item_type" => "other", "item_name" => "Infus RL", "quantity" => 3, "unit_price" => 25000,
        ])->assertCreated();

        // 1 malam di kelas 2, lalu pulang
        $this->travelTo(now()->setDate(2026, 12, 4)->setTime(11, 0));
        $this->getJson("/api/inpatient/admissions/{$id}")->assertOk()
            ->assertJsonPath("data.billing.nights", 3)
            ->assertJsonPath("data.billing.total", 1000000 + 200000 + 75000);

        $this->postJson("/api/inpatient/admissions/{$id}/discharge", ["discharge_type" => "sembuh"])
            ->assertOk()
            ->assertJsonPath("data.status", "discharged");

        $invoice = Invoice::where("admission_id", $id)->firstOrFail();
        $this->assertNull($invoice->medical_record_id);
        $this->assertEquals(1275000, (float) $invoice->total_amount);
        $this->assertCount(3, $invoice->items);
        $this->assertSame(InpatientBed::STATUS_CLEANING, $this->kelas2->beds->first()->fresh()->status);
    }

    public function test_same_day_discharge_bills_one_night(): void
    {
        $this->login();
        $id = $this->admit()->json("data.id");

        $this->postJson("/api/inpatient/admissions/{$id}/discharge", ["discharge_type" => "aps"])->assertOk();

        $this->assertEquals(500000, (float) Invoice::where("admission_id", $id)->value("total_amount"));
    }

    public function test_cashier_sees_and_pays_inpatient_invoice(): void
    {
        $this->login();
        $id = $this->admit()->json("data.id");
        $this->postJson("/api/inpatient/admissions/{$id}/discharge", ["discharge_type" => "sembuh"])->assertOk();

        $this->login(User::ROLE_KASIR);
        $invoiceId = $this->getJson("/api/inpatient/invoices/unpaid")->assertOk()
            ->assertJsonCount(1, "data")->json("data.0.id");

        $this->patchJson("/api/invoices/{$invoiceId}/pay", ["paid_amount" => 500000, "payment_method" => "cash"])
            ->assertOk();
        $this->getJson("/api/inpatient/invoices/unpaid")->assertJsonCount(0, "data");
    }

    public function test_discharged_stay_is_locked(): void
    {
        $this->login();
        $id = $this->admit()->json("data.id");
        $this->postJson("/api/inpatient/admissions/{$id}/discharge", ["discharge_type" => "sembuh"])->assertOk();

        $this->postJson("/api/inpatient/admissions/{$id}/notes", ["subjective" => "x"])->assertUnprocessable();
    }

    public function test_cancel_frees_the_bed_without_invoice(): void
    {
        $this->login();
        $id = $this->admit()->json("data.id");

        $this->login(User::ROLE_ADMIN_KLINIK);
        $this->postJson("/api/inpatient/admissions/{$id}/cancel")->assertOk();

        $this->assertSame(InpatientBed::STATUS_AVAILABLE, $this->vip->beds->first()->fresh()->status);
        $this->assertSame(0, Invoice::count());
    }

    public function test_cannot_admit_patient_from_another_clinic(): void
    {
        $other = Clinic::create(["code" => "LAIN", "name" => "Lain"]);
        $foreign = CurrentClinic::run($other, fn () => $this->makePatient("RM999"));
        $this->login();

        $this->admit(null, $foreign)->assertUnprocessable()->assertJsonValidationErrors("patient_id");
    }

    public function test_room_master_is_admin_only_and_module_gated(): void
    {
        $this->login();
        $this->postJson("/api/inpatient/rooms", ["code" => "X", "name" => "X", "room_class" => "vip", "daily_rate" => 1])
            ->assertForbidden();

        $this->login(User::ROLE_ADMIN_KLINIK);
        $this->postJson("/api/inpatient/rooms", [
            "code" => "K3", "name" => "Anggrek", "room_class" => "kelas_3", "daily_rate" => 150000,
            "bed_codes" => ["1", "2", "3"],
        ])->assertCreated()->assertJsonCount(3, "data.beds");

        $this->clinic->update(["modules" => []]);
        $this->getJson("/api/inpatient/rooms")->assertForbidden();
    }

    public function test_bed_status_can_be_set_ready_after_cleaning(): void
    {
        $this->login();
        $bed = $this->vip->beds->first();
        $bed->update(["status" => InpatientBed::STATUS_CLEANING]);

        $this->patchJson("/api/inpatient/beds/{$bed->id}/status", ["status" => "available"])->assertOk();
        $this->assertSame("available", $bed->fresh()->status);
    }
}
