<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DeviceToken;
use App\Models\Patient;
use App\Models\Queue;
use App\Models\QueueSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QueueNotificationTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->department = Department::forceCreate(["code" => "UMUM", "name" => "Poli Umum"]);
        QueueSetting::forceCreate([
            "department_id" => $this->department->id,
            "prefix" => "A",
            "daily_quota" => 100,
            "is_active" => true,
        ]);
        $this->staff = User::factory()->create(["role" => "perawat", "is_active" => true]);
    }

    /** Waiting queue for a new patient who has an app account. */
    private function queueWithAccount(int $n): array
    {
        $patient = Patient::create([
            "medical_record_number" => "RM-{$n}",
            "name" => "Pasien {$n}",
            "birth_date" => "1990-01-01",
            "gender" => "male",
        ]);
        $user = $patient->createAccount("p{$n}@pasien.test", "rahasia123");

        Sanctum::actingAs($this->staff);
        $id = $this->postJson("/api/kiosk/take-queue", [
            "department_id" => $this->department->id,
        ])->json("data.id");
        $queue = Queue::findOrFail($id);
        $queue->update(["patient_id" => $patient->id]);
        // SQLite stores dates with a time part; keep "today" comparable
        DB::table("queues")->update(["queue_date" => now()->toDateString()]);

        return [$queue->fresh(), $user];
    }

    private function types(User $user): array
    {
        return $user->fresh()->notifications->pluck("data.type")->all();
    }

    public function test_calling_a_queue_notifies_its_patient(): void
    {
        [$queue, $user] = $this->queueWithAccount(1);

        Sanctum::actingAs($this->staff);
        $this->patchJson("/api/queues/{$queue->id}/call", ["counter_number" => 2])->assertOk();

        $notification = $user->fresh()->notifications->firstWhere("data.type", "queue_called");
        $this->assertNotNull($notification);
        $this->assertStringContainsString("Poli Umum (loket 2)", $notification->data["message"]);
    }

    public function test_patients_near_the_front_get_one_heads_up(): void
    {
        $queues = collect(range(1, 5))->map(fn ($n) => $this->queueWithAccount($n));

        Sanctum::actingAs($this->staff);
        $this->patchJson("/api/queues/{$queues[0][0]->id}/call")->assertOk();

        // Queues 2-4 are now the first three waiting; 5 is too far back
        $this->assertContains("queue_near", $this->types($queues[1][1]));
        $this->assertContains("queue_near", $this->types($queues[3][1]));
        $this->assertNotContains("queue_near", $this->types($queues[4][1]));

        // Next call moves queue 5 into the window; queue 3 is not told twice
        $this->patchJson("/api/queues/{$queues[1][0]->id}/call")->assertOk();
        $this->assertContains("queue_near", $this->types($queues[4][1]));
        $this->assertSame(1, collect($this->types($queues[2][1]))->filter(fn ($t) => $t === "queue_near")->count());
    }

    public function test_skipping_notifies_patient(): void
    {
        [$queue, $user] = $this->queueWithAccount(1);

        Sanctum::actingAs($this->staff);
        $this->patchJson("/api/queues/{$queue->id}/skip")->assertOk();

        $this->assertContains("queue_skipped", $this->types($user));
    }

    public function test_patient_lists_and_marks_notifications_read(): void
    {
        [$queue, $user] = $this->queueWithAccount(1);
        Sanctum::actingAs($this->staff);
        $this->patchJson("/api/queues/{$queue->id}/call")->assertOk();

        Sanctum::actingAs($user->fresh());
        $this->getJson("/api/me/notifications")
            ->assertOk()
            ->assertJsonPath("meta.unread_count", 1)
            ->assertJsonPath("data.0.type", "queue_called")
            ->assertJsonPath("data.0.is_read", false)
            ->assertJsonPath("data.0.data.queue_id", $queue->id);

        $this->postJson("/api/me/notifications/read")->assertOk()->assertJsonPath("unread_count", 0);
    }

    public function test_device_token_register_moves_between_accounts_and_unregisters(): void
    {
        [, $first] = $this->queueWithAccount(1);
        [, $second] = $this->queueWithAccount(2);

        Sanctum::actingAs($first->fresh());
        $this->postJson("/api/me/device-tokens", ["token" => "tok-abc", "platform" => "ios"])->assertOk();

        Sanctum::actingAs($second->fresh());
        $this->postJson("/api/me/device-tokens", ["token" => "tok-abc", "platform" => "ios"])->assertOk();
        $this->assertSame($second->id, DeviceToken::where("token", "tok-abc")->value("user_id"));

        $this->deleteJson("/api/me/device-tokens", ["token" => "tok-abc"])->assertOk();
        $this->assertDatabaseMissing("device_tokens", ["token" => "tok-abc"]);
    }

    public function test_push_is_sent_through_fcm_when_configured_and_dead_tokens_removed(): void
    {
        $key = openssl_pkey_new(["private_key_bits" => 2048]);
        openssl_pkey_export($key, $privateKey);
        $path = tempnam(sys_get_temp_dir(), "fcm");
        file_put_contents($path, json_encode([
            "type" => "service_account",
            "project_id" => "clinexa-test",
            "client_email" => "push@clinexa-test.iam.gserviceaccount.com",
            "private_key" => $privateKey,
            "token_uri" => "https://oauth2.googleapis.com/token",
        ]));
        config(["services.fcm.credentials" => $path]);

        Http::fake([
            "oauth2.googleapis.com/*" => Http::response(["access_token" => "ya29.test", "expires_in" => 3600]),
            "fcm.googleapis.com/*" => function (HttpRequest $request) {
                return $request["message"]["token"] === "dead-token"
                    ? Http::response(["error" => ["status" => "NOT_FOUND", "details" => [["errorCode" => "UNREGISTERED"]]]], 404)
                    : Http::response(["name" => "projects/clinexa-test/messages/1"]);
            },
        ]);

        [$queue, $user] = $this->queueWithAccount(1);
        DeviceToken::create(["user_id" => $user->id, "token" => "good-token"]);
        DeviceToken::create(["user_id" => $user->id, "token" => "dead-token"]);

        Sanctum::actingAs($this->staff);
        $this->patchJson("/api/queues/{$queue->id}/call")->assertOk();

        Http::assertSent(fn (HttpRequest $r) =>
            str_contains($r->url(), "projects/clinexa-test/messages:send")
            && $r["message"]["token"] === "good-token"
            && $r["message"]["notification"]["title"] === "Giliran Anda!"
            && $r->hasHeader("Authorization", "Bearer ya29.test"));
        $this->assertDatabaseMissing("device_tokens", ["token" => "dead-token"]);
        $this->assertDatabaseHas("device_tokens", ["token" => "good-token"]);

        unlink($path);
    }

    public function test_push_failure_does_not_break_the_call(): void
    {
        config(["services.fcm.credentials" => "/does/not/exist.json"]);
        [$queue, $user] = $this->queueWithAccount(1);
        DeviceToken::create(["user_id" => $user->id, "token" => "good-token"]);

        Sanctum::actingAs($this->staff);
        $this->patchJson("/api/queues/{$queue->id}/call")->assertOk();
        $this->assertContains("queue_called", $this->types($user));
    }
}
