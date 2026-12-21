<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Department;
use App\Models\DoctorSchedule;
use App\Models\Invoice;
use App\Models\MedicalRecord;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Teleconsultation;
use App\Models\TelemedicineDoctor;
use App\Models\TelemedicineSetting;
use App\Models\User;
use App\Notifications\TeleconsultationNotification;
use App\Support\CurrentClinic;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TelemedicineTest extends TestCase
{
    use RefreshDatabase;

    private User $doctor;
    private User $admin;
    private Department $department;
    private Patient $patient;
    private User $patientUser;

    protected function setUp(): void
    {
        parent::setUp();
        // Senin 4 Jan 2027, 08.00 waktu klinik
        Carbon::setTestNow(Carbon::parse("2027-01-04 08:00:00"));
        Storage::fake("local");
        Notification::fake();

        $this->department = Department::forceCreate(["code" => "UMUM", "name" => "Poli Umum"]);
        $this->doctor = User::factory()->create(["role" => User::ROLE_DOKTER, "is_active" => true, "name" => "dr. Rina"]);
        $this->admin = User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true]);

        DoctorSchedule::create([
            "doctor_id" => $this->doctor->id,
            "department_id" => $this->department->id,
            "day_of_week" => 1,
            "start_time" => "09:00",
            "end_time" => "11:00",
            "quota" => 20,
            "is_active" => true,
        ]);
        TelemedicineDoctor::create([
            "doctor_id" => $this->doctor->id,
            "department_id" => $this->department->id,
            "fee" => 50000,
            "duration_minutes" => 15,
            "is_active" => true,
        ]);
        TelemedicineSetting::current()->update([
            "bank_name" => "BRI",
            "account_number" => "1234567890",
            "account_name" => "Klinik Uji",
            "payment_window_minutes" => 60,
        ]);

        $this->patient = Patient::create([
            "medical_record_number" => "RM-0001",
            "name" => "Budi",
            "birth_date" => "1990-05-17",
            "gender" => "male",
        ]);
        $this->patientUser = $this->patient->createAccount("budi@pasien.test", "rahasia123");
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function asPatient(?User $user = null): void
    {
        Sanctum::actingAs($user ?? $this->patientUser);
    }

    private function book(string $at = "2027-01-04 09:30:00"): array
    {
        $this->asPatient();

        return $this->postJson("/api/me/telemedicine/consultations", [
            "doctor_id" => $this->doctor->id,
            "scheduled_at" => $at,
            "complaint" => "Demam tiga hari dan batuk",
        ])->assertCreated()->json("data");
    }

    private function uploadProof(int $id)
    {
        $this->asPatient();

        return $this->post("/api/me/telemedicine/consultations/{$id}/proof", [
            "proof" => UploadedFile::fake()->image("bukti.jpg"),
            "payer_name" => "Budi",
            "payer_bank" => "BRI",
            "transfer_date" => "2027-01-04",
        ], ["Accept" => "application/json"]);
    }

    private function paidConsultation(string $at = "2027-01-04 09:30:00"): int
    {
        $id = $this->book($at)["id"];
        $this->uploadProof($id)->assertOk();
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/telemedicine/consultations/{$id}/confirm-payment")->assertOk();

        return $id;
    }

    public function test_patient_sees_doctors_and_slots_from_practice_schedule(): void
    {
        $this->asPatient();

        $this->getJson("/api/me/telemedicine/doctors")
            ->assertOk()
            ->assertJsonPath("data.0.name", "dr. Rina")
            ->assertJsonPath("data.0.fee", 50000)
            ->assertJsonPath("data.0.schedules.0.start_time", "09:00")
            ->assertJsonPath("meta.payment_ready", true);

        $slots = $this->getJson("/api/me/telemedicine/doctors/{$this->doctor->id}/slots?date=2027-01-04")
            ->assertOk()
            ->json("data");

        $this->assertCount(8, $slots); // 09.00–11.00 per 15 menit
        $this->assertSame("09:00", $slots[0]["time"]);
        $this->assertSame("10:45", $slots[7]["time"]);
        $this->assertTrue($slots[0]["available"]);

        // Selasa tidak ada jadwal praktik
        $this->getJson("/api/me/telemedicine/doctors/{$this->doctor->id}/slots?date=2027-01-05")
            ->assertOk()->assertJsonCount(0, "data");
    }

    public function test_booking_holds_slot_and_blocks_double_booking(): void
    {
        $data = $this->book();
        $this->assertSame(Teleconsultation::PENDING_PAYMENT, $data["status"]);
        $this->assertSame(50000, $data["fee"]);
        $this->assertSame("1234567890", $data["payment"]["account_number"]);
        $this->assertArrayNotHasKey("room_name", $data);

        // Pasien lain tidak bisa memesan jam yang sama
        $other = Patient::create(["medical_record_number" => "RM-0002", "name" => "Sari", "birth_date" => "1992-01-01", "gender" => "female"]);
        $this->asPatient($other->createAccount("sari@pasien.test", "rahasia123"));
        $this->postJson("/api/me/telemedicine/consultations", [
            "doctor_id" => $this->doctor->id,
            "scheduled_at" => "2027-01-04 09:30:00",
            "complaint" => "Sakit kepala",
        ])->assertStatus(422)->assertJsonValidationErrors("scheduled_at");

        $slots = collect($this->getJson("/api/me/telemedicine/doctors/{$this->doctor->id}/slots?date=2027-01-04")->json("data"));
        $this->assertFalse($slots->firstWhere("time", "09:30")["available"]);
    }

    public function test_booking_rejects_time_outside_schedule_or_too_soon(): void
    {
        $this->asPatient();
        foreach (["2027-01-04 11:00:00", "2027-01-04 09:07:00", "2027-01-05 09:00:00"] as $at) {
            $this->postJson("/api/me/telemedicine/consultations", [
                "doctor_id" => $this->doctor->id,
                "scheduled_at" => $at,
                "complaint" => "Demam tiga hari",
            ])->assertStatus(422);
        }

        Carbon::setTestNow(Carbon::parse("2027-01-04 09:10:00"));
        $this->postJson("/api/me/telemedicine/consultations", [
            "doctor_id" => $this->doctor->id,
            "scheduled_at" => "2027-01-04 09:15:00",
            "complaint" => "Demam tiga hari",
        ])->assertStatus(422);
    }

    public function test_booking_requires_clinic_bank_account(): void
    {
        TelemedicineSetting::current()->update(["account_number" => null]);
        $this->asPatient();
        $this->postJson("/api/me/telemedicine/consultations", [
            "doctor_id" => $this->doctor->id,
            "scheduled_at" => "2027-01-04 09:30:00",
            "complaint" => "Demam tiga hari",
        ])->assertStatus(422);
    }

    public function test_full_flow_payment_chat_video_and_completion(): void
    {
        $id = $this->book()["id"];

        // Sebelum bayar: chat & video tertutup
        $this->postJson("/api/me/telemedicine/consultations/{$id}/messages", ["body" => "Halo dok"])->assertStatus(422);
        $this->getJson("/api/me/telemedicine/consultations/{$id}/video")->assertStatus(409);

        $this->uploadProof($id)->assertOk()->assertJsonPath("data.status", Teleconsultation::AWAITING_CONFIRMATION);

        // Kasir/admin melihat bukti lalu konfirmasi
        Sanctum::actingAs($this->admin);
        $this->get("/api/telemedicine/consultations/{$id}/proof")->assertOk();
        $this->getJson("/api/telemedicine/summary")->assertJsonPath("data.awaiting_confirmation", 1);
        $this->postJson("/api/telemedicine/consultations/{$id}/confirm-payment")
            ->assertOk()
            ->assertJsonPath("data.status", Teleconsultation::CONFIRMED);

        $invoice = Invoice::firstOrFail();
        $this->assertSame("paid", $invoice->payment_status);
        $this->assertSame("transfer", $invoice->payment_method);
        $this->assertEquals(50000, $invoice->total_amount);
        Notification::assertSentTo($this->patientUser, TeleconsultationNotification::class,
            fn ($n) => $n->type === TeleconsultationNotification::PAYMENT_CONFIRMED);

        // Chat dua arah
        $this->asPatient();
        $this->postJson("/api/me/telemedicine/consultations/{$id}/messages", ["body" => "Halo dok, saya demam"])->assertCreated();
        $this->post("/api/me/telemedicine/consultations/{$id}/messages", [
            "attachment" => UploadedFile::fake()->image("ruam.jpg"),
        ], ["Accept" => "application/json"])->assertCreated()->assertJsonPath("data.has_attachment", true);

        Sanctum::actingAs($this->doctor);
        $messages = $this->getJson("/api/telemedicine/consultations/{$id}/messages")->assertOk()->json("data");
        $this->assertSame("system", $messages[0]["sender_type"]);
        $this->assertSame("Halo dok, saya demam", $messages[1]["body"]);
        $lastId = end($messages)["id"];
        $this->get("/api/telemedicine/consultations/{$id}/messages/{$lastId}/attachment")->assertOk();

        $this->postJson("/api/telemedicine/consultations/{$id}/messages", ["body" => "Baik, sejak kapan?"])
            ->assertCreated()->assertJsonPath("data.sender_type", "doctor");
        $this->getJson("/api/telemedicine/consultations/{$id}/messages?after_id={$lastId}")
            ->assertOk()->assertJsonCount(1, "data");

        // Video: terlalu awal (08.00, jadwal 09.30) → tertutup; 09.25 → terbuka
        $this->getJson("/api/telemedicine/consultations/{$id}/video")->assertStatus(409);
        Carbon::setTestNow(Carbon::parse("2027-01-04 09:25:00"));
        $url = $this->getJson("/api/telemedicine/consultations/{$id}/video")->assertOk()->json("data.url");
        $this->assertStringStartsWith("https://meet.jit.si/clinexa-", $url);

        $this->postJson("/api/telemedicine/consultations/{$id}/start")
            ->assertOk()->assertJsonPath("data.status", Teleconsultation::IN_PROGRESS);
        Notification::assertSentTo($this->patientUser, TeleconsultationNotification::class,
            fn ($n) => $n->type === TeleconsultationNotification::STARTED);

        $this->asPatient();
        $patientUrl = $this->getJson("/api/me/telemedicine/consultations/{$id}/video")->assertOk()->json("data.url");
        $this->assertSame(strtok($url, "#"), strtok($patientUrl, "#")); // ruang yang sama

        // Dokter menyelesaikan dengan SOAP + resep
        Sanctum::actingAs($this->doctor);
        $this->postJson("/api/telemedicine/consultations/{$id}/complete", [
            "soap_objective" => "Tampak lemas via video",
            "soap_assessment" => "ISPA",
            "soap_plan" => "Istirahat, minum air",
            "diagnosis" => "ISPA",
            "prescription" => ["items" => [["medicine_name" => "Paracetamol 500mg", "quantity" => 10, "frequency" => "3x1"]]],
        ])->assertOk()->assertJsonPath("data.status", Teleconsultation::COMPLETED);

        $record = MedicalRecord::firstOrFail();
        $this->assertSame("telemedicine", $record->visit_channel);
        $this->assertNull($record->queue_id);
        $this->assertSame("completed", $record->status);
        $this->assertSame("Demam tiga hari dan batuk", $record->chief_complaint);
        $this->assertNull($record->satusehat_status); // tidak dikirim sebagai kunjungan rawat jalan
        $this->assertSame(1, Prescription::where("medical_record_id", $record->id)->count());
        $this->assertSame($record->id, $invoice->fresh()->medical_record_id);

        // Setelah selesai chat tertutup, pasien melihat catatan dokter & riwayat
        $this->asPatient();
        $this->postJson("/api/me/telemedicine/consultations/{$id}/messages", ["body" => "Terima kasih"])->assertStatus(422);
        $this->getJson("/api/me/telemedicine/consultations/{$id}")
            ->assertOk()
            ->assertJsonPath("data.doctor_notes.assessment", "ISPA")
            ->assertJsonMissingPath("data.medical_record");
        $this->getJson("/api/me/medical-history")->assertOk()->assertJsonPath("data.0.visit_channel", "telemedicine");
    }

    public function test_rejected_proof_can_be_reuploaded(): void
    {
        $id = $this->book()["id"];
        $this->uploadProof($id)->assertOk();

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/telemedicine/consultations/{$id}/reject-payment", ["reason" => "Nominal kurang"])
            ->assertOk()->assertJsonPath("data.status", Teleconsultation::REJECTED);
        Notification::assertSentTo($this->patientUser, TeleconsultationNotification::class,
            fn ($n) => $n->type === TeleconsultationNotification::PAYMENT_REJECTED);

        $this->uploadProof($id)->assertOk()->assertJsonPath("data.status", Teleconsultation::AWAITING_CONFIRMATION);
    }

    public function test_unpaid_booking_expires_and_frees_slot(): void
    {
        $id = $this->book("2027-01-04 10:00:00")["id"];
        Carbon::setTestNow(Carbon::parse("2027-01-04 09:01:00")); // lewat 60 menit

        $this->artisan("telemedicine:expire-unpaid")->assertSuccessful();
        $this->assertSame(Teleconsultation::EXPIRED, Teleconsultation::find($id)->status);

        $this->uploadProof($id)->assertStatus(422);
        $slots = collect($this->getJson("/api/me/telemedicine/doctors/{$this->doctor->id}/slots?date=2027-01-04")->json("data"));
        $this->assertTrue($slots->firstWhere("time", "10:00")["available"]);
    }

    public function test_patient_can_cancel_only_before_paying(): void
    {
        $id = $this->book()["id"];
        $this->postJson("/api/me/telemedicine/consultations/{$id}/cancel")
            ->assertOk()->assertJsonPath("data.status", Teleconsultation::CANCELLED);

        $paid = $this->paidConsultation("2027-01-04 10:00:00");
        $this->asPatient();
        $this->postJson("/api/me/telemedicine/consultations/{$paid}/cancel")->assertStatus(422);

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/telemedicine/consultations/{$paid}/cancel", ["reason" => "Dokter berhalangan"])
            ->assertOk()->assertJsonPath("data.status", Teleconsultation::CANCELLED);
    }

    public function test_one_unpaid_booking_per_patient(): void
    {
        $this->book();
        $this->postJson("/api/me/telemedicine/consultations", [
            "doctor_id" => $this->doctor->id,
            "scheduled_at" => "2027-01-04 10:00:00",
            "complaint" => "Konsultasi lain",
        ])->assertStatus(422);
    }

    public function test_patient_cannot_open_other_patients_consultation(): void
    {
        $id = $this->book()["id"];
        $other = Patient::create(["medical_record_number" => "RM-0002", "name" => "Sari", "birth_date" => "1992-01-01", "gender" => "female"]);
        $this->asPatient($other->createAccount("sari@pasien.test", "rahasia123"));

        $this->getJson("/api/me/telemedicine/consultations/{$id}")->assertNotFound();
        $this->getJson("/api/me/telemedicine/consultations/{$id}/messages")->assertNotFound();
    }

    public function test_doctor_only_sees_own_consultations_and_cashier_cannot_complete(): void
    {
        $id = $this->paidConsultation();

        $otherDoctor = User::factory()->create(["role" => User::ROLE_DOKTER, "is_active" => true]);
        Sanctum::actingAs($otherDoctor);
        $this->getJson("/api/telemedicine/consultations")->assertOk()->assertJsonCount(0, "data");
        $this->getJson("/api/telemedicine/consultations/{$id}")->assertNotFound();

        $cashier = User::factory()->create(["role" => User::ROLE_KASIR, "is_active" => true]);
        Sanctum::actingAs($cashier);
        $this->getJson("/api/telemedicine/consultations")->assertOk()->assertJsonCount(1, "data");
        $this->postJson("/api/telemedicine/consultations/{$id}/complete", ["soap_assessment" => "x"])->assertForbidden();
        $this->getJson("/api/telemedicine/consultations/{$id}/messages")->assertForbidden();

        // Pasien tidak bisa memakai rute klinik
        $this->asPatient();
        $this->getJson("/api/telemedicine/consultations")->assertForbidden();
    }

    public function test_admin_configures_bank_and_doctors(): void
    {
        Sanctum::actingAs($this->admin);
        $this->putJson("/api/telemedicine/settings", [
            "bank_name" => "Mandiri",
            "account_number" => "999",
            "account_name" => "PT Klinik",
            "payment_window_minutes" => 120,
        ])->assertOk()->assertJsonPath("data.bank_name", "Mandiri");

        $newDoctor = User::factory()->create(["role" => User::ROLE_DOKTER, "is_active" => true]);
        $this->getJson("/api/telemedicine/doctors")->assertOk()->assertJsonCount(2, "data");
        $this->putJson("/api/telemedicine/doctors/{$newDoctor->id}", [
            "is_active" => true,
            "fee" => 75000,
            "duration_minutes" => 20,
            "department_id" => $this->department->id,
        ])->assertOk();

        $this->assertSame(75000, TelemedicineDoctor::where("doctor_id", $newDoctor->id)->value("fee"));

        // Dokter tidak bisa mengubah pengaturan
        Sanctum::actingAs($this->doctor);
        $this->putJson("/api/telemedicine/settings", [])->assertForbidden();
    }

    public function test_routes_blocked_when_module_disabled(): void
    {
        $this->clinic->update(["modules" => ["farmasi"]]);
        $this->asPatient();
        $this->getJson("/api/me/telemedicine/doctors")->assertForbidden()->assertJsonPath("code", "module_disabled");
    }

    public function test_consultations_are_isolated_per_clinic(): void
    {
        $id = $this->book()["id"];

        $other = Clinic::create(["code" => "LAIN", "name" => "Klinik Lain"]);
        $otherAdmin = CurrentClinic::run($other, fn () => User::factory()->create([
            "role" => User::ROLE_ADMIN_KLINIK,
            "is_active" => true,
            "clinic_id" => $other->id,
        ]));
        Sanctum::actingAs($otherAdmin);

        $this->getJson("/api/telemedicine/consultations")->assertOk()->assertJsonCount(0, "data");
        $this->getJson("/api/telemedicine/consultations/{$id}")->assertNotFound();
    }
}
