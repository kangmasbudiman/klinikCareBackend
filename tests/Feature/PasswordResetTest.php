<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\PasswordResetCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            "email" => "budi@pasien.test",
            "role" => "pasien",
            "is_active" => true,
            "password" => Hash::make("lama12345"),
        ], $attributes));
    }

    /** Request a code and capture it from the sent notification. */
    private function requestCode(User $user): string
    {
        $code = null;
        $this->postJson("/api/auth/forgot-password", ["email" => $user->email])->assertOk();
        Notification::assertSentTo($user, PasswordResetCodeNotification::class, function ($n) use (&$code, $user) {
            preg_match("/\*\*(\d{6})\*\*/", implode("\n", $n->toMail($user)->introLines), $m);
            $code = $m[1] ?? null;
            return true;
        });

        return $code;
    }

    public function test_user_can_reset_password_with_emailed_code(): void
    {
        Notification::fake();
        $user = $this->makeUser();
        $user->createToken("old-device");
        $code = $this->requestCode($user);
        $this->assertMatchesRegularExpression("/^\d{6}$/", $code);

        $this->postJson("/api/auth/reset-password", [
            "email" => "BUDI@pasien.test",
            "code" => $code,
            "password" => "baru12345",
            "password_confirmation" => "baru12345",
        ])->assertOk();

        $this->assertTrue(Hash::check("baru12345", $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count(), "old sessions are revoked");

        // The code is single-use.
        $this->postJson("/api/auth/reset-password", [
            "email" => $user->email,
            "code" => $code,
            "password" => "lagi12345",
            "password_confirmation" => "lagi12345",
        ])->assertUnprocessable();
    }

    public function test_unknown_or_inactive_email_gets_same_response_and_no_mail(): void
    {
        Notification::fake();
        $inactive = $this->makeUser(["email" => "off@pasien.test", "is_active" => false]);

        $unknown = $this->postJson("/api/auth/forgot-password", ["email" => "nobody@pasien.test"]);
        $off = $this->postJson("/api/auth/forgot-password", ["email" => $inactive->email]);

        $unknown->assertOk();
        $this->assertSame($unknown->json("message"), $off->json("message"));
        Notification::assertNothingSent();
    }

    public function test_code_is_invalidated_after_too_many_wrong_attempts(): void
    {
        Notification::fake();
        $user = $this->makeUser();
        $code = $this->requestCode($user);
        $wrong = $code === "000000" ? "111111" : "000000";

        foreach (range(1, 5) as $_) {
            $this->postJson("/api/auth/reset-password", [
                "email" => $user->email,
                "code" => $wrong,
                "password" => "baru12345",
                "password_confirmation" => "baru12345",
            ])->assertUnprocessable();
        }

        // Even the right code no longer works.
        $this->postJson("/api/auth/reset-password", [
            "email" => $user->email,
            "code" => $code,
            "password" => "baru12345",
            "password_confirmation" => "baru12345",
        ])->assertUnprocessable()->assertJsonValidationErrors("code");
        $this->assertTrue(Hash::check("lama12345", $user->fresh()->password));
    }

    public function test_expired_code_is_rejected(): void
    {
        Notification::fake();
        $user = $this->makeUser();
        $code = $this->requestCode($user);

        $this->travel(16)->minutes();

        $this->postJson("/api/auth/reset-password", [
            "email" => $user->email,
            "code" => $code,
            "password" => "baru12345",
            "password_confirmation" => "baru12345",
        ])->assertUnprocessable();
    }
}
