<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\SubscriptionOrder;
use App\Models\User;
use App\Notifications\SubscriptionOrderDecided;
use App\Notifications\SubscriptionProofSubmitted;
use App\Support\CurrentClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SubscriptionOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake("local");
        Notification::fake();
        $this->admin = User::factory()->create([
            "role" => User::ROLE_ADMIN_KLINIK, "is_active" => true, "password" => bcrypt("rahasia123"),
        ]);
    }

    private function platformAdmin(): User
    {
        return CurrentClinic::run(null, fn () => User::factory()->create([
            "role" => User::ROLE_PLATFORM_ADMIN, "clinic_id" => null, "is_active" => true,
        ]));
    }

    private function proof(SubscriptionOrder $order)
    {
        return $this->post("/api/subscription/orders/{$order->id}/proof", [
            "proof" => UploadedFile::fake()->image("bukti.jpg"),
            "payer_name" => "dr. Ayu",
            "payer_bank" => "BCA",
            "transfer_date" => now()->toDateString(),
        ], ["Accept" => "application/json"]);
    }

    public function test_expired_admin_can_login_and_renew_but_staff_cannot(): void
    {
        $this->clinic->update(["plan" => Clinic::PLAN_BASIC, "subscription_ends_at" => now()->subDays(3)->toDateString()]);
        $kasir = User::factory()->create(["role" => User::ROLE_KASIR, "is_active" => true, "password" => bcrypt("rahasia123")]);

        $this->defaultHeaders = []; // web login tidak mengirim kode klinik
        $this->postJson("/api/auth/login", ["email" => $kasir->email, "password" => "rahasia123"])
            ->assertUnprocessable()
            ->assertJsonFragment(["Langganan klinik Anda sudah berakhir. Hubungi admin klinik untuk memperpanjang."]);
        $this->postJson("/api/auth/login", ["email" => $this->admin->email, "password" => "rahasia123"])->assertOk();

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/subscription")->assertOk()->assertJsonPath("data.status", "expired");
        $this->getJson("/api/patients")->assertForbidden()->assertJsonPath("code", "subscription_expired");

        Sanctum::actingAs($kasir);
        $this->getJson("/api/subscription")->assertForbidden()->assertJsonPath("code", "subscription_expired");
    }

    public function test_deactivated_clinic_stays_locked_for_admin(): void
    {
        $this->clinic->update(["is_active" => false]);
        $this->defaultHeaders = [];
        $this->postJson("/api/auth/login", ["email" => $this->admin->email, "password" => "rahasia123"])->assertUnprocessable();
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/subscription")->assertForbidden()->assertJsonPath("code", "clinic_suspended");
    }

    public function test_full_manual_transfer_flow_extends_and_upgrades(): void
    {
        $this->clinic->update([
            "plan" => Clinic::PLAN_BASIC,
            "subscription_ends_at" => now()->subDays(5)->toDateString(),
            "modules" => ["farmasi"],
        ]);
        $platform = $this->platformAdmin();
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/subscription/orders", ["plan" => "perintis", "months" => 1])->assertUnprocessable();
        $this->postJson("/api/subscription/orders", ["plan" => "pro", "months" => 3])->assertUnprocessable();

        $id = $this->postJson("/api/subscription/orders", ["plan" => "pro", "months" => 12])
            ->assertCreated()
            ->assertJsonPath("data.amount", 4990000)
            ->assertJsonPath("data.status", "pending_payment")
            ->json("data.id");
        $order = SubscriptionOrder::find($id);

        $this->proof($order)->assertOk()->assertJsonPath("data.status", "awaiting_confirmation");
        Storage::disk("local")->assertExists($order->fresh()->proof_path);
        // Tidak bisa membuat tagihan lain selama menunggu konfirmasi
        $this->postJson("/api/subscription/orders", ["plan" => "basic", "months" => 1])->assertUnprocessable();

        Notification::assertSentTo($platform, SubscriptionProofSubmitted::class);

        CurrentClinic::set(null);
        Sanctum::actingAs($platform);
        $this->getJson("/api/platform/subscription-orders?status=awaiting_confirmation")
            ->assertOk()->assertJsonPath("meta.awaiting", 1)->assertJsonPath("data.0.clinic.code", "TEST");
        $this->get("/api/platform/subscription-orders/{$id}/proof")->assertOk();

        $this->postJson("/api/platform/subscription-orders/{$id}/confirm")
            ->assertOk()
            ->assertJsonPath("data.status", "paid")
            ->assertJsonPath("data.period_start", now()->toDateString());

        $clinic = $this->clinic->fresh();
        $this->assertSame("pro", $clinic->plan);
        $this->assertSame(now()->addYear()->subDay()->toDateString(), $clinic->subscription_ends_at->toDateString());
        $this->assertTrue($clinic->canOperate());
        // Naik ke Klinik Plus → modul paket baru (rawat inap) ikut aktif
        $this->assertTrue($clinic->hasModule("rawat_inap"));
        Notification::assertSentTo($this->admin, SubscriptionOrderDecided::class);

        $this->postJson("/api/platform/subscription-orders/{$id}/confirm")->assertUnprocessable();
    }

    public function test_renewal_before_expiry_continues_from_end_date(): void
    {
        $ends = now()->addDays(10);
        $this->clinic->update(["plan" => Clinic::PLAN_BASIC, "subscription_ends_at" => $ends->toDateString()]);
        $order = SubscriptionOrder::create([
            "clinic_id" => $this->clinic->id, "order_number" => "LGN-X-0001", "plan" => "basic",
            "months" => 1, "amount" => 249000, "status" => SubscriptionOrder::STATUS_AWAITING,
        ]);

        Sanctum::actingAs($this->platformAdmin());
        CurrentClinic::set(null);
        $this->postJson("/api/platform/subscription-orders/{$order->id}/confirm")->assertOk();

        $this->assertSame(
            $ends->copy()->addDay()->addMonthNoOverflow()->subDay()->toDateString(),
            $this->clinic->fresh()->subscription_ends_at->toDateString(),
        );
    }

    public function test_reject_requires_reason_and_clinic_can_order_again(): void
    {
        Sanctum::actingAs($this->admin);
        $id = $this->postJson("/api/subscription/orders", ["plan" => "basic", "months" => 1])->json("data.id");
        $this->proof(SubscriptionOrder::find($id))->assertOk();

        Sanctum::actingAs($this->platformAdmin());
        CurrentClinic::set(null);
        $this->postJson("/api/platform/subscription-orders/{$id}/reject")->assertUnprocessable();
        $this->postJson("/api/platform/subscription-orders/{$id}/reject", ["admin_note" => "Dana belum masuk"])
            ->assertOk()->assertJsonPath("data.status", "rejected");
        Notification::assertSentTo($this->admin, SubscriptionOrderDecided::class);

        CurrentClinic::set($this->clinic);
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/subscription/orders", ["plan" => "basic", "months" => 1])->assertCreated();
    }

    public function test_clinic_cannot_touch_other_clinic_orders(): void
    {
        $other = Clinic::create(["code" => "LAIN", "name" => "Lain"]);
        $order = SubscriptionOrder::create([
            "clinic_id" => $other->id, "order_number" => "LGN-X-0002", "plan" => "basic",
            "months" => 1, "amount" => 249000, "status" => SubscriptionOrder::STATUS_PENDING,
        ]);
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/subscription/orders/{$order->id}/cancel")->assertNotFound();
        $this->proof($order)->assertNotFound();
    }

    public function test_new_order_replaces_unpaid_one_and_bank_is_platform_only(): void
    {
        Sanctum::actingAs($this->admin);
        $first = $this->postJson("/api/subscription/orders", ["plan" => "basic", "months" => 1])->json("data.id");
        $this->postJson("/api/subscription/orders", ["plan" => "basic", "months" => 12])->assertCreated();
        $this->assertSame("cancelled", SubscriptionOrder::find($first)->status);
        $this->putJson("/api/platform/payment-bank", ["bank_name" => "BCA"])->assertForbidden();

        Sanctum::actingAs($this->platformAdmin());
        CurrentClinic::set(null);
        $this->putJson("/api/platform/payment-bank", ["bank_name" => "BCA", "account_number" => "abc"])->assertUnprocessable();
        $this->putJson("/api/platform/payment-bank", ["bank_name" => "BCA", "account_name" => "PT Contoh"])
            ->assertOk()->assertJsonPath("data.bank_name", "BCA");
    }
}
