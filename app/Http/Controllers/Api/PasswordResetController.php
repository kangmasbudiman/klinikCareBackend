<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Scopes\ClinicScope;
use App\Models\User;
use App\Notifications\PasswordResetCodeNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Forgot-password flow using a 6-digit code sent by email.
 *
 * A code (rather than a link) works in the mobile app without deep links.
 * Codes are stored hashed, expire, and are invalidated after too many wrong
 * attempts, so they cannot be brute-forced.
 */
class PasswordResetController extends Controller
{
    public const CODE_TTL_MINUTES = 15;
    public const MAX_ATTEMPTS = 5;

    public function sendCode(Request $request): JsonResponse
    {
        $validated = $request->validate(["email" => "required|email"]);
        $email = strtolower(trim($validated["email"]));

        $user = User::withoutGlobalScope(ClinicScope::class)
            ->whereRaw("LOWER(email) = ?", [$email])
            ->first();

        // Same response whether or not the account exists, so this endpoint
        // cannot be used to discover which emails are registered.
        if ($user && $user->is_active) {
            $code = (string) random_int(100000, 999999);

            DB::table("password_reset_tokens")->updateOrInsert(
                ["email" => $user->email],
                ["token" => Hash::make($code), "created_at" => now()],
            );
            Cache::forget($this->attemptsKey($user->email));

            $user->notify(
                new PasswordResetCodeNotification($code, self::CODE_TTL_MINUTES),
            );
        }

        return response()->json([
            "success" => true,
            "message" =>
                "Jika email terdaftar, kode reset password telah dikirim. Periksa kotak masuk atau folder spam.",
        ]);
    }

    public function reset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            "email" => "required|email",
            "code" => "required|digits:6",
            "password" => "required|string|min:8|confirmed",
        ]);
        $email = strtolower(trim($validated["email"]));

        $user = User::withoutGlobalScope(ClinicScope::class)
            ->whereRaw("LOWER(email) = ?", [$email])
            ->first();
        $record = $user
            ? DB::table("password_reset_tokens")->where("email", $user->email)->first()
            : null;

        $invalid = fn () => ValidationException::withMessages([
            "code" => ["Kode salah atau sudah kedaluwarsa. Minta kode baru."],
        ]);

        if (!$user || !$user->is_active || !$record) {
            throw $invalid();
        }

        $expired = Carbon::parse($record->created_at)
            ->addMinutes(self::CODE_TTL_MINUTES)
            ->isPast();
        if ($expired) {
            $this->clear($user->email);
            throw $invalid();
        }

        if (!Hash::check($validated["code"], $record->token)) {
            $attempts = Cache::increment($this->attemptsKey($user->email));
            if ($attempts >= self::MAX_ATTEMPTS) {
                $this->clear($user->email);
            }
            throw $invalid();
        }

        $user->forceFill(["password" => Hash::make($validated["password"])])->save();
        // Sign out every device that used the old password.
        $user->tokens()->delete();
        $this->clear($user->email);

        return response()->json([
            "success" => true,
            "message" => "Password berhasil diubah. Silakan masuk dengan password baru.",
        ]);
    }

    private function clear(string $email): void
    {
        DB::table("password_reset_tokens")->where("email", $email)->delete();
        Cache::forget($this->attemptsKey($email));
    }

    private function attemptsKey(string $email): string
    {
        return "password-reset-attempts:" . sha1(strtolower($email));
    }
}
