<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\MedicalRecord;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Queue;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Resep rawat jalan: satu resep per kunjungan, stok keluar saat diserahkan. */
class PrescriptionStockTest extends TestCase
{
    use RefreshDatabase;

    private User $doctor;
    private User $pharmacist;
    private MedicalRecord $record;
    private Medicine $paracetamol;
    private Medicine $amoxicillin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->doctor = User::factory()->create(["role" => User::ROLE_DOKTER, "is_active" => true]);
        $this->pharmacist = User::factory()->create(["role" => User::ROLE_APOTEKER, "is_active" => true]);

        $department = Department::forceCreate(["code" => "UMUM", "name" => "Poli Umum"]);
        $patient = Patient::create(["medical_record_number" => "RM-1", "name" => "Budi", "birth_date" => "1990-01-01", "gender" => "male"]);
        $queue = Queue::forceCreate([
            "queue_number" => 1, "queue_code" => "A-001", "queue_date" => now()->toDateString(),
            "department_id" => $department->id, "patient_id" => $patient->id, "status" => "in_service",
        ]);
        $this->record = MedicalRecord::create([
            "record_number" => "MR-1", "queue_id" => $queue->id, "patient_id" => $patient->id,
            "department_id" => $department->id, "doctor_id" => $this->doctor->id,
            "visit_date" => now()->toDateString(), "status" => "in_progress",
        ]);

        $this->paracetamol = $this->medicine("OBT1", "Paracetamol", [[3, now()->addMonth()], [20, now()->addYear()]]);
        $this->amoxicillin = $this->medicine("OBT2", "Amoxicillin", [[10, now()->addYear()]]);
    }

    private function medicine(string $code, string $name, array $batches): Medicine
    {
        $m = Medicine::create(["code" => $code, "name" => $name, "unit" => "Tablet", "selling_price" => 1000, "min_stock" => 0]);
        foreach ($batches as $i => [$qty, $expiry]) {
            MedicineBatch::create([
                "medicine_id" => $m->id, "batch_number" => "{$code}-{$i}", "expiry_date" => $expiry->toDateString(),
                "initial_qty" => $qty, "current_qty" => $qty, "status" => "available",
            ]);
        }
        return $m;
    }

    private function stock(Medicine $m): int
    {
        return $m->fresh()->current_stock;
    }

    private function savePrescription(array $items)
    {
        Sanctum::actingAs($this->doctor);
        return $this->postJson("/api/medical-records/{$this->record->id}/prescription", ["items" => $items]);
    }

    private function setStatus(Prescription $p, string $status)
    {
        Sanctum::actingAs($this->pharmacist);
        return $this->patchJson("/api/prescriptions/{$p->id}/status", ["status" => $status]);
    }

    private function items(int $paracetamolQty = 5): array
    {
        return [
            ["medicine_id" => $this->paracetamol->id, "medicine_name" => "Paracetamol", "quantity" => $paracetamolQty, "dosage" => "500mg", "frequency" => "3x1"],
            ["medicine_name" => "Amoxicillin", "quantity" => 2], // tanpa id -> ditautkan lewat nama
            ["medicine_name" => "Puyer batuk racikan", "quantity" => 1], // tidak ada di master
        ];
    }

    public function test_saving_examination_twice_keeps_one_prescription(): void
    {
        $this->savePrescription($this->items(5))->assertCreated();
        $this->savePrescription($this->items(6))->assertOk();

        $this->assertSame(1, Prescription::count());
        $p = Prescription::with("items")->first();
        $this->assertCount(3, $p->items);
        $this->assertSame(6, $p->items->firstWhere("medicine_name", "Paracetamol")->quantity);
        $this->assertSame($this->amoxicillin->id, $p->items->firstWhere("medicine_name", "Amoxicillin")->medicine_id);
        $this->assertNull($p->items->firstWhere("medicine_name", "Puyer batuk racikan")->medicine_id);
    }

    public function test_completing_prescription_dispenses_stock_fefo(): void
    {
        $this->savePrescription($this->items(5));
        $p = Prescription::first();

        $this->setStatus($p, "processed")->assertOk();
        $this->assertSame(23, $this->stock($this->paracetamol)); // belum diserahkan

        $this->setStatus($p, "completed")->assertOk()
            ->assertJsonPath("unlinked_items", ["Puyer batuk racikan"]);

        $this->assertSame(18, $this->stock($this->paracetamol));
        $this->assertSame([0, 18], MedicineBatch::where("medicine_id", $this->paracetamol->id)->orderBy("expiry_date")->pluck("current_qty")->all());
        $this->assertSame(8, $this->stock($this->amoxicillin));
        $this->assertSame(3, StockMovement::where("reference_type", "prescription")->count());
    }

    public function test_cannot_complete_when_stock_short(): void
    {
        $this->savePrescription($this->items(50));
        $p = Prescription::first();

        $this->setStatus($p, "completed")->assertUnprocessable()->assertJsonValidationErrors("items");

        $this->assertSame("pending", $p->fresh()->status);
        $this->assertSame(23, $this->stock($this->paracetamol));
        $this->assertSame(10, $this->stock($this->amoxicillin)); // seluruh transaksi dibatalkan
    }

    public function test_reverting_completed_prescription_returns_stock_once(): void
    {
        $this->savePrescription($this->items(5));
        $p = Prescription::first();
        $this->setStatus($p, "completed")->assertOk();

        $this->setStatus($p, "cancelled")->assertOk();
        $this->assertSame(23, $this->stock($this->paracetamol));
        $this->assertSame(10, $this->stock($this->amoxicillin));

        // status lain dari cancelled tidak mengembalikan lagi
        $this->setStatus($p, "pending")->assertOk();
        $this->assertSame(23, $this->stock($this->paracetamol));
    }

    public function test_doctor_cannot_change_dispensed_prescription(): void
    {
        $this->savePrescription($this->items(5));
        $this->setStatus(Prescription::first(), "completed")->assertOk();

        // Simpan ulang tanpa perubahan (mis. dokter menyimpan catatan) tetap boleh
        $this->savePrescription($this->items(5))->assertOk();
        // Mengubah isi resep yang sudah diserahkan ditolak
        $this->savePrescription($this->items(8))->assertUnprocessable();

        $this->assertSame(1, Prescription::count());
        $this->assertSame(18, $this->stock($this->paracetamol));
    }

    public function test_stock_untouched_when_pharmacy_module_off(): void
    {
        $this->savePrescription($this->items(5));
        $p = Prescription::first();
        $this->clinic->update(["modules" => ["penunjang"]]);

        // Rute status resep sendiri dijaga modul farmasi
        $this->setStatus($p, "completed")->assertForbidden();
        $this->assertSame(23, $this->stock($this->paracetamol));
    }
}
