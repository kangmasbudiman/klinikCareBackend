<?php

namespace Tests\Feature;

use App\Models\Admission;
use App\Models\Clinic;
use App\Models\Department;
use App\Models\DoctorSignature;
use App\Models\MedicalRecord;
use App\Models\MedicalResume;
use App\Models\MedicalResumeShare;
use App\Models\Patient;
use App\Models\User;
use App\Notifications\MedicalResumeLink;
use App\Notifications\MedicalResumeReady;
use App\Support\CurrentClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MedicalResumeTest extends TestCase
{
    use RefreshDatabase;

    // JPEG 8x8 putih
    private const JPEG = "/9j/4AAQSkZJRgABAQEAYABgAAD//gA+Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBkZWZhdWx0IHF1YWxpdHkK/9sAQwAIBgYHBgUIBwcHCQkICgwUDQwLCwwZEhMPFB0aHx4dGhwcICQuJyAiLCMcHCg3KSwwMTQ0NB8nOT04MjwuMzQy/9sAQwEJCQkMCwwYDQ0YMiEcITIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIy/8AAEQgACAAIAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A9/ooooA//9k=";

    private User $doctor;
    private Patient $patient;
    private MedicalRecord $record;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->doctor = User::factory()->create(["role" => User::ROLE_DOKTER, "is_active" => true, "name" => "dr. Ayu"]);
        $this->patient = Patient::create([
            "medical_record_number" => "RM001", "name" => "Budi Santoso", "birth_date" => "1990-05-17",
            "gender" => "male", "phone" => "0812-3456-789",
        ]);
        $department = Department::forceCreate(["code" => "UMUM", "name" => "Poli Umum"]);
        $this->record = MedicalRecord::create([
            "record_number" => "MR-1", "patient_id" => $this->patient->id, "department_id" => $department->id,
            "doctor_id" => $this->doctor->id, "visit_date" => "2026-12-20", "status" => "completed",
            "completed_at" => now(), "chief_complaint" => "Demam 3 hari", "recommendations" => "Istirahat",
        ]);
        $this->record->diagnoses()->create(["icd_code" => "A90", "icd_name" => "Dengue fever", "diagnosis_type" => "primary"]);
    }

    private function signature(User $user, string $pin = "482913"): void
    {
        DoctorSignature::create(["user_id" => $user->id, "sip_number" => "SIP/001", "image" => self::JPEG, "pin" => $pin]);
    }

    private function sign(array $extra = [])
    {
        return $this->postJson("/api/resumes", ["medical_record_id" => $this->record->id, "pin" => "482913", ...$extra]);
    }

    private function signed(): MedicalResume
    {
        $this->signature($this->doctor);
        Sanctum::actingAs($this->doctor);
        $this->sign()->assertCreated();

        return MedicalResume::latest("id")->first();
    }

    public function test_signature_setup_requires_account_password_and_real_jpeg(): void
    {
        Sanctum::actingAs($this->doctor);
        $body = ["sip_number" => "SIP/001", "pin" => "482913", "password" => "password",
            "image" => "data:image/jpeg;base64," . base64_encode("bukan gambar")];

        $this->putJson("/api/doctor-signature", [...$body, "password" => "salah"])->assertJsonValidationErrors("password");
        $this->putJson("/api/doctor-signature", $body)->assertJsonValidationErrors("image");
        $body["image"] = "data:image/jpeg;base64," . self::JPEG;
        $this->putJson("/api/doctor-signature", $body)->assertOk()->assertJsonPath("data.configured", true)
            ->assertJsonMissingPath("data.pin");
        $this->assertNotSame("482913", DoctorSignature::first()->pin);

        // Ubah SIP saja: gambar dan PIN lama tetap
        $this->putJson("/api/doctor-signature", ["sip_number" => "SIP/002", "password" => "password"])->assertOk();
        $this->assertSame(self::JPEG, DoctorSignature::first()->image);
    }

    public function test_doctor_signs_and_content_is_locked(): void
    {
        $this->patient->createAccount("budi@pasien.test", "rahasia123");
        $this->signature($this->doctor);
        Sanctum::actingAs($this->doctor);

        $this->getJson("/api/resumes/context?medical_record_id={$this->record->id}")->assertOk()
            ->assertJsonPath("data.can_sign", true)
            ->assertJsonPath("data.draft.anamnesis", "Demam 3 hari")
            ->assertJsonPath("data.draft.diagnoses.0.code", "A90")
            ->assertJsonPath("data.resume", null);

        $this->sign(["advice" => "Minum air putih"])->assertCreated()->assertJsonPath("data.resume.version", 1);
        Notification::assertSentTo($this->patient->fresh()->user, MedicalResumeReady::class);

        // Rekam medis berubah → resume tetap
        $this->record->update(["chief_complaint" => "Diubah"]);
        $resume = MedicalResume::first();
        $this->assertSame("Demam 3 hari", $resume->data()["anamnesis"]);
        $this->assertSame("Minum air putih", $resume->data()["advice"]);
        $this->assertTrue($resume->isIntact());

        // Koreksi = versi baru dengan nomor sama
        $this->sign(["advice" => "Kontrol"])->assertCreated()->assertJsonPath("data.resume.version", 2);
        $this->assertSame(1, MedicalResume::distinct()->count("resume_number"));
        $this->assertSame(1, MedicalResume::where("status", "signed")->count());
    }

    public function test_only_treating_doctor_with_right_pin_can_sign_finished_visit(): void
    {
        Sanctum::actingAs($this->doctor);
        $this->sign()->assertJsonValidationErrors("signature");
        $this->signature($this->doctor);

        $this->record->update(["status" => "in_progress"]);
        $this->sign()->assertJsonValidationErrors("status");
        $this->record->update(["status" => "completed"]);

        $other = User::factory()->create(["role" => User::ROLE_DOKTER, "is_active" => true]);
        $this->signature($other);
        Sanctum::actingAs($other);
        $this->sign()->assertForbidden();

        $cashier = User::factory()->create(["role" => User::ROLE_KASIR, "is_active" => true]);
        Sanctum::actingAs($cashier);
        $this->getJson("/api/resumes/context?medical_record_id={$this->record->id}")->assertForbidden();

        Sanctum::actingAs($this->doctor);
        for ($i = 0; $i < 5; $i++) {
            $this->sign(["pin" => "000000"])->assertJsonValidationErrors("pin");
        }
        // Terkunci, walau PIN benar
        $this->sign()->assertJsonValidationErrors("pin");
        $this->assertSame(0, MedicalResume::count());
    }

    public function test_pdf_and_verification_page(): void
    {
        $resume = $this->signed();
        $pdf = $this->get("/api/resumes/{$resume->id}/pdf")->assertOk()->assertHeader("Content-Type", "application/pdf");
        $this->assertStringStartsWith("%PDF", $pdf->getContent());

        $verify = $this->getJson("/api/public/resumes/verify/{$resume->verify_token}")->assertOk()
            ->assertJsonPath("data.result", "valid")
            ->assertJsonPath("data.patient_initials", "B*** S***");
        $this->assertStringNotContainsString("Dengue", $verify->getContent());
        $this->assertStringNotContainsString("Budi", $verify->getContent());

        MedicalResume::query()->update(["content" => str_replace("Demam", "Batuk", $resume->content)]);
        $this->getJson("/api/public/resumes/verify/{$resume->verify_token}")->assertJsonPath("data.result", "altered");
        $this->getJson("/api/public/resumes/verify/tidakada")->assertNotFound();
    }

    public function test_patient_opens_link_with_birth_date(): void
    {
        $resume = $this->signed();
        $res = $this->postJson("/api/resumes/{$resume->id}/share", ["channel" => "whatsapp", "phone" => "0812-3456-789"])
            ->assertCreated();
        $this->assertStringStartsWith("https://wa.me/628123456789?text=", $res->json("data.whatsapp_url"));
        $this->assertStringNotContainsString("Dengue", urldecode($res->json("data.whatsapp_url")));
        $token = substr($res->json("data.url"), -48);

        $this->app["auth"]->forgetGuards();
        $this->defaultHeaders = [];
        CurrentClinic::set(null);
        $this->postJson("/api/public/resumes/open", ["token" => $token, "birth_date" => "1990-05-18"])
            ->assertUnprocessable()->assertJsonMissingPath("data");
        $url = $this->postJson("/api/public/resumes/open", ["token" => $token, "birth_date" => "1990-05-17"])
            ->assertOk()->json("data.pdf_url");
        $this->get($url)->assertOk()->assertHeader("Content-Type", "application/pdf");
        $this->get("/api/public/resumes/{$resume->id}/pdf")->assertForbidden();
        $this->assertNotNull(MedicalResumeShare::first()->opened_at);

        // Kedaluwarsa
        MedicalResumeShare::query()->update(["expires_at" => now()->subMinute()]);
        $this->postJson("/api/public/resumes/open", ["token" => $token, "birth_date" => "1990-05-17"])->assertStatus(410);
    }

    public function test_link_locks_after_five_wrong_birth_dates(): void
    {
        $resume = $this->signed();
        $token = substr($this->postJson("/api/resumes/{$resume->id}/share", ["channel" => "link"])->json("data.url"), -48);
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson("/api/public/resumes/open", ["token" => $token, "birth_date" => "2000-01-0{$i}"])->assertUnprocessable();
        }
        $this->postJson("/api/public/resumes/open", ["token" => $token, "birth_date" => "1990-05-17"])->assertStatus(410);
    }

    public function test_email_link_has_no_medical_content(): void
    {
        $resume = $this->signed();
        $this->postJson("/api/resumes/{$resume->id}/share", ["channel" => "email"])->assertJsonValidationErrors("email");
        $this->postJson("/api/resumes/{$resume->id}/share", ["channel" => "email", "email" => "budi@pasien.test"])->assertCreated();
        Notification::assertSentOnDemand(MedicalResumeLink::class, function ($n, $channels, $notifiable) {
            $html = (string) $n->toMail($notifiable)->render();
            return str_contains($html, "/resume/") && !str_contains($html, "Dengue");
        });
    }

    public function test_patient_app_only_sees_own_resumes(): void
    {
        $resume = $this->signed();
        Sanctum::actingAs($this->patient->createAccount("budi@pasien.test", "rahasia123"));
        $this->getJson("/api/me/resumes")->assertOk()->assertJsonCount(1, "data")
            ->assertJsonPath("data.0.resume_number", $resume->resume_number);
        $url = $this->postJson("/api/me/resumes/{$resume->id}/link")->assertOk()->json("data.url");
        $this->get($url)->assertOk();
        $this->getJson("/api/me/medical-history")->assertOk()->assertJsonPath("data.0.resume.id", $resume->id)
            ->assertJsonMissingPath("data.0.resume.content")->assertJsonMissingPath("data.0.resume.signature_image");

        $other = Patient::create(["medical_record_number" => "RM002", "name" => "Sari", "birth_date" => "1991-01-01", "gender" => "female"]);
        Sanctum::actingAs($other->createAccount("sari@pasien.test", "rahasia123"));
        $this->getJson("/api/me/resumes")->assertJsonCount(0, "data");
        $this->postJson("/api/me/resumes/{$resume->id}/link")->assertNotFound();
    }

    public function test_inpatient_resume_and_clinic_isolation(): void
    {
        $this->signature($this->doctor);
        $admission = Admission::create([
            "admission_number" => "RI-1", "patient_id" => $this->patient->id, "doctor_id" => $this->doctor->id,
            "admitted_at" => now()->subDays(2), "discharged_at" => now(), "status" => "discharged",
            "admission_diagnosis" => "Demam berdarah", "discharge_type" => "membaik", "discharge_notes" => "Kontrol 3 hari",
        ]);
        $admission->charges()->create(["item_type" => "medicine", "item_name" => "Infus RL", "quantity" => 4,
            "unit_price" => 1000, "total_price" => 4000, "charged_at" => now(), "user_id" => $this->doctor->id]);
        Sanctum::actingAs($this->doctor);
        $res = $this->postJson("/api/resumes", ["admission_id" => $admission->id, "pin" => "482913"])->assertCreated()
            ->assertJsonPath("data.resume.type", "rawat_inap")
            ->assertJsonPath("data.signed_content.condition", "Membaik / kontrol rawat jalan");
        $id = $res->json("data.resume.id");
        $this->get("/api/resumes/{$id}/pdf")->assertOk();

        $clinicB = Clinic::create(["code" => "LAIN", "name" => "Klinik Lain"]);
        $foreign = CurrentClinic::run($clinicB, fn () => User::factory()->create(["role" => User::ROLE_DOKTER, "is_active" => true, "clinic_id" => $clinicB->id]));
        Sanctum::actingAs($foreign);
        $this->getJson("/api/resumes/{$id}/pdf")->assertNotFound();
        $this->getJson("/api/resumes/context?admission_id={$admission->id}")->assertNotFound();
    }
}
