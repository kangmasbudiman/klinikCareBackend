<?php

namespace Tests\Feature;

use App\Models\BpjsLog;
use App\Models\BpjsSetting;
use App\Models\Department;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordDiagnosis;
use App\Models\Patient;
use App\Models\Queue;
use App\Models\QueueSetting;
use App\Models\User;
use App\Services\Bpjs\BpjsSync;
use App\Services\Bpjs\PcareClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Bridging BPJS PCare dengan server PCare tiruan (respons terenkripsi seperti aslinya). */
class BpjsPcareTest extends TestCase
{
    use RefreshDatabase;

    private const CONS = "12345";
    private const SECRET = "rahasia-uji";
    private const CARD = "0001234567890";

    private User $admin;
    private User $doctor;
    private Department $department;
    private Patient $patient;
    /** Antrean respons per pola URL. */
    private array $responses = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(["role" => User::ROLE_ADMIN_KLINIK, "is_active" => true]);
        $this->doctor = User::factory()->create(["role" => User::ROLE_DOKTER, "is_active" => true, "bpjs_doctor_code" => "D01"]);
        $this->department = Department::forceCreate(["code" => "UMUM", "name" => "Poli Umum", "bpjs_poli_code" => "001"]);
        QueueSetting::forceCreate(["department_id" => $this->department->id, "prefix" => "A", "daily_quota" => 100, "is_active" => true]);
        $this->patient = Patient::create([
            "medical_record_number" => "RM-1", "name" => "Siti", "birth_date" => "1990-01-01", "gender" => "female",
            "patient_type" => "bpjs", "bpjs_number" => self::CARD,
        ]);
        BpjsSetting::create([
            "environment" => "development", "cons_id" => self::CONS, "secret_key" => self::SECRET,
            "user_key" => "uk", "pcare_username" => "pcare", "pcare_password" => "pw", "is_enabled" => true,
        ]);
        Sanctum::actingAs($this->admin);
        $this->fakePcare();
    }

    /** Server PCare tiruan: enkripsi "response" memakai timestamp dari header permintaan. */
    private function fakePcare(): void
    {
        $this->responses = [
            "peserta/" => [200, ["noKartu" => self::CARD, "nama" => "SITI", "aktif" => true, "ketAktif" => "AKTIF",
                "kdProviderPst" => ["kdProvider" => "0101R001", "nmProvider" => "KLINIK UJI"], "jnsKelas" => ["nama" => "KELAS III"]]],
            "pendaftaran" => [201, ["field" => "noUrut", "message" => "A7"]],
            "kunjungan" => [201, [["field" => "noKunjungan", "message" => "0101R0011226Y000001"]]],
            "kesadaran" => [200, ["count" => 2, "list" => [["kdSadar" => "01", "nmSadar" => "Compos mentis"], ["kdSadar" => "02", "nmSadar" => "Somnolence"]]]],
        ];
        Http::fake(function (HttpRequest $request) {
            foreach ($this->responses as $pattern => [$code, $payload]) {
                if (str_contains($request->url(), "/pcare-rest-dev/{$pattern}")) {
                    $ts = $request->header("X-timestamp")[0];
                    $body = ["metaData" => ["code" => $code, "message" => $code < 300 ? "OK" : "Gagal"]];
                    $body["response"] = $code < 300
                        ? PcareClient::encrypt(json_encode($payload), self::CONS, self::SECRET, $ts)
                        : $payload;
                    return Http::response($body, 200);
                }
            }
            return Http::response("not found", 404);
        });
    }

    private function takeQueue(): Queue
    {
        $res = $this->postJson("/api/queues/take", ["department_id" => $this->department->id, "patient_id" => $this->patient->id])->assertCreated();
        return Queue::findOrFail($res->json("data.id"));
    }

    private function completeVisit(Queue $queue): MedicalRecord
    {
        $record = MedicalRecord::create([
            "record_number" => "MR-1", "queue_id" => $queue->id, "patient_id" => $this->patient->id,
            "department_id" => $this->department->id, "doctor_id" => $this->doctor->id, "visit_date" => today(),
            "chief_complaint" => "Demam 3 hari", "blood_pressure_systolic" => 120, "blood_pressure_diastolic" => 80,
            "heart_rate" => 88, "respiratory_rate" => 20, "temperature" => 38.2, "weight" => 55, "height" => 158,
            "status" => "in_progress",
        ]);
        MedicalRecordDiagnosis::create(["medical_record_id" => $record->id, "icd_code" => "A01.0", "icd_name" => "Demam tifoid", "diagnosis_type" => "primary"]);
        $this->patchJson("/api/medical-records/{$record->id}/complete", ["create_invoice" => false])->assertOk();
        return $record->fresh();
    }

    public function test_signature_and_decryption_follow_bpjs_spec(): void
    {
        $client = new PcareClient(BpjsSetting::current());
        $headers = $client->headers(1700000000);
        $this->assertSame(base64_encode(hash_hmac("sha256", self::CONS . "&1700000000", self::SECRET, true)), $headers["X-signature"]);
        $this->assertSame("Basic " . base64_encode("pcare:pw:095"), $headers["X-authorization"]);

        $cipher = PcareClient::encrypt('{"nama":"Ani Ü"}', self::CONS, self::SECRET, 1700000000);
        $this->assertSame('{"nama":"Ani Ü"}', PcareClient::decrypt($cipher, self::CONS, self::SECRET, 1700000000));
    }

    public function test_settings_never_return_secrets_and_test_connection_works(): void
    {
        $this->getJson("/api/bpjs/settings")->assertOk()
            ->assertJsonPath("data.has_secret_key", true)
            ->assertJsonMissingPath("data.secret_key");

        // Kosongkan secret saat simpan = tidak diubah
        $this->putJson("/api/bpjs/settings", ["environment" => "development", "cons_id" => self::CONS, "secret_key" => "", "is_enabled" => true])
            ->assertOk();
        $this->assertSame(self::SECRET, BpjsSetting::current()->secret_key);

        $this->postJson("/api/bpjs/test")->assertOk()->assertJsonPath("data.last_test_ok", true);
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader("X-cons-id", self::CONS) && $r->hasHeader("user_key", "uk"));
    }

    public function test_check_participant_by_card_number(): void
    {
        $this->getJson("/api/bpjs/peserta?number=" . self::CARD)->assertOk()
            ->assertJsonPath("data.nama", "SITI")
            ->assertJsonPath("data.aktif", true)
            ->assertJsonPath("data.kode_provider", "0101R001");

        $this->getJson("/api/bpjs/peserta?number=123")->assertStatus(422);
    }

    public function test_queue_registers_and_completed_exam_sends_visit(): void
    {
        $queue = $this->takeQueue();
        $this->assertSame(BpjsSync::REGISTERED, $queue->bpjs_status);
        $this->assertSame("A7", $queue->bpjs_queue_no);

        Http::assertSent(function (HttpRequest $r) {
            if (!str_ends_with($r->url(), "/pendaftaran")) return false;
            $body = json_decode($r->body(), true);
            return $body["noKartu"] === self::CARD && $body["kdPoli"] === "001"
                && $body["kdProviderPeserta"] === "0101R001" && $body["tglDaftar"] === today()->format("d-m-Y");
        });

        $record = $this->completeVisit($queue);
        $this->assertSame(BpjsSync::SENT, $record->bpjs_status);
        $this->assertSame("0101R0011226Y000001", $record->bpjs_visit_no);

        Http::assertSent(function (HttpRequest $r) {
            if (!str_ends_with($r->url(), "/kunjungan") || $r->method() !== "POST") return false;
            $b = json_decode($r->body(), true);
            return $b["kdDiag1"] === "A01.0" && $b["kdDokter"] === "D01" && $b["sistole"] === 120 && $b["keluhan"] === "Demam 3 hari";
        });
        $this->assertGreaterThanOrEqual(3, BpjsLog::count());
    }

    public function test_visits_monitor_lists_bpjs_patients(): void
    {
        $queue = $this->takeQueue();
        $this->completeVisit($queue);
        $this->getJson("/api/bpjs/visits")->assertOk()
            ->assertJsonPath("meta.counts.total", 1)
            ->assertJsonPath("meta.counts.visit_sent", 1)
            ->assertJsonPath("data.0.patient.name", "Siti")
            ->assertJsonPath("data.0.registration.queue_no", "A7")
            ->assertJsonPath("data.0.visit.status", "sent");
    }

    public function test_non_bpjs_patient_is_not_sent(): void
    {
        $this->patient->update(["patient_type" => "umum"]);
        $queue = $this->takeQueue();
        $this->assertNull($queue->bpjs_status);
        Http::assertNothingSent();
    }

    public function test_missing_mapping_fails_with_clear_message_and_retry_works(): void
    {
        $this->department->forceFill(["bpjs_poli_code" => null])->save();
        $queue = $this->takeQueue();
        $this->assertSame(BpjsSync::FAILED, $queue->bpjs_status);
        $this->assertStringContainsString("belum dipetakan", $queue->bpjs_error);

        $this->putJson("/api/bpjs/departments/{$this->department->id}/poli", ["code" => "001"])->assertOk();
        $this->postJson("/api/bpjs/queues/{$queue->id}/register")->assertOk();
        $this->assertSame("A7", $queue->fresh()->bpjs_queue_no);
    }

    public function test_bpjs_rejection_is_recorded_and_retried_by_scheduler(): void
    {
        $this->responses = ["pendaftaran" => [412, [["field" => "noKartu", "message" => "Peserta sudah terdaftar"]]]] + $this->responses;
        $queue = $this->takeQueue();
        $this->assertSame(BpjsSync::FAILED, $queue->bpjs_status);
        $this->assertStringContainsString("Peserta sudah terdaftar", $queue->bpjs_error);

        // BPJS pulih; penjadwal mencoba ulang setelah jeda
        unset($this->responses["pendaftaran"]);
        $this->responses["pendaftaran"] = [201, ["field" => "noUrut", "message" => "A9"]];
        Queue::whereKey($queue->id)->update(["bpjs_queued_at" => now()->subHour()]);
        Artisan::call("bpjs:send-pending");
        $this->assertSame("A9", $queue->fresh()->bpjs_queue_no);
    }

    public function test_visit_registers_first_when_registration_missing(): void
    {
        BpjsSetting::current()->update(["auto_register" => false]);
        $queue = $this->takeQueue();
        $this->assertNull($queue->bpjs_status);

        $record = $this->completeVisit($queue);
        $this->assertSame(BpjsSync::SENT, $record->bpjs_status);
        $this->assertSame(BpjsSync::REGISTERED, $queue->fresh()->bpjs_status);
    }

    public function test_cancelled_queue_deletes_registration(): void
    {
        // pola "pendaftaran/peserta" harus dicek sebelum "pendaftaran"
        $this->responses = ["pendaftaran/peserta" => [200, "OK"]] + $this->responses;
        $queue = $this->takeQueue();
        $this->patchJson("/api/queues/{$queue->id}/cancel")->assertOk();
        $this->assertSame(BpjsSync::CANCELLED, $queue->fresh()->bpjs_status);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === "DELETE" && str_contains($r->url(), "/noUrut/A7/kdPoli/001"));
    }

    public function test_module_and_role_guard(): void
    {
        $this->clinic->forceFill(["modules" => ["farmasi"]])->save();
        $this->getJson("/api/bpjs/settings")->assertForbidden();

        $this->clinic->forceFill(["modules" => null])->save();
        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_DOKTER, "is_active" => true]));
        $this->getJson("/api/bpjs/settings")->assertForbidden();
        $this->getJson("/api/bpjs/peserta?number=" . self::CARD)->assertOk();
    }
}
