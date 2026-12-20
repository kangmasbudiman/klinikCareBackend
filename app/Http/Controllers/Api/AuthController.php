<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Models\Scopes\ClinicScope;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Login user and create token
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            "email" => "required|email",
            "password" => "required|string|min:6",
        ]);

        // Email unik global: cari di semua klinik, abaikan klinik aktif
        $user = User::withoutGlobalScope(ClinicScope::class)
            ->where("email", $request->email)
            ->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                "email" => ["Email atau password salah."],
            ]);
        }

        if (!$user->is_active) {
            throw ValidationException::withMessages([
                "email" => [
                    "Akun Anda tidak aktif. Silakan hubungi administrator.",
                ],
            ]);
        }

        // Klinik nonaktif / langganan habis: tolak di awal dengan pesan jelas.
        // Langganan habis: admin klinik tetap boleh masuk untuk memperpanjang.
        if ($user->clinic_id && !$user->clinic?->canOperate()) {
            $expired = $user->clinic?->isSubscriptionExpired();
            if (!($expired && $user->canManageSubscription())) {
                throw ValidationException::withMessages([
                    "email" => [
                        $expired
                            ? "Langganan klinik Anda sudah berakhir. Hubungi admin klinik untuk memperpanjang."
                            : "Layanan klinik Anda sedang tidak aktif. Hubungi pengelola klinik.",
                    ],
                ]);
            }
        }

        // Revoke all existing tokens for this user (optional - single device login)
        // $user->tokens()->delete();

        // Create new token
        $token = $user->createToken("auth-token")->plainTextToken;

        return response()->json([
            "success" => true,
            "message" => "Login berhasil",
            "data" => [
                "user" => $this->formatUser($user),
                "token" => $token,
            ],
        ]);
    }

    /**
     * Patient self-activation from the mobile app: prove ownership of an
     * existing patient record (No. RM + tanggal lahir), then create a login.
     */
    public function activatePatient(Request $request): JsonResponse
    {
        $validated = $request->validate([
            "medical_record_number" => "required|string|max:20",
            "birth_date" => "required|date_format:Y-m-d",
            "email" => "required|email|max:255|unique:users,email",
            "password" => "required|string|min:8|confirmed",
        ]);

        $patient = Patient::where(
            "medical_record_number",
            trim($validated["medical_record_number"]),
        )
            ->whereDate("birth_date", $validated["birth_date"])
            ->where("is_active", true)
            ->first();

        // One generic message, so the form can't be used to probe records
        if (!$patient || $patient->user_id) {
            throw ValidationException::withMessages([
                "medical_record_number" => [
                    "Data pasien tidak cocok atau akun sudah diaktifkan. Hubungi klinik bila perlu bantuan.",
                ],
            ]);
        }

        $user = $patient->createAccount(
            $validated["email"],
            $validated["password"],
        );

        return response()->json(
            [
                "success" => true,
                "message" => "Akun berhasil diaktifkan",
                "data" => [
                    "user" => $this->formatUser($user),
                    "token" => $user->createToken("auth-token")->plainTextToken,
                ],
            ],
            201,
        );
    }

    /**
     * Logout user and revoke token
     */
    public function logout(Request $request): JsonResponse
    {
        // Revoke current token
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            "success" => true,
            "message" => "Logout berhasil",
        ]);
    }

    /**
     * Get authenticated user
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(
                [
                    "success" => false,
                    "message" => "Unauthenticated",
                ],
                401,
            );
        }

        return response()->json([
            "success" => true,
            "message" => "Data user berhasil diambil",
            "data" => $this->formatUser($user),
        ]);
    }

    /**
     * Update user profile
     */
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            "name" => "sometimes|string|max:255",
            "phone" => "sometimes|nullable|string|max:20",
            "avatar" => "sometimes|nullable|string|max:255",
        ]);

        $user->update($validated);

        return response()->json([
            "success" => true,
            "message" => "Profil berhasil diperbarui",
            "data" => $this->formatUser($user->fresh()),
        ]);
    }

    /**
     * Update user password
     */
    public function updatePassword(Request $request): JsonResponse
    {
        $request->validate([
            "current_password" => "required|string",
            "password" => "required|string|min:8|confirmed",
        ]);

        $user = $request->user();

        if (!Hash::check($request->current_password, $user->password)) {
            throw ValidationException::withMessages([
                "current_password" => ["Password saat ini tidak sesuai."],
            ]);
        }

        $user->update([
            "password" => Hash::make($request->password),
        ]);

        return response()->json([
            "success" => true,
            "message" => "Password berhasil diperbarui",
        ]);
    }

    /**
     * Format user data for response
     */
    private function formatUser(User $user): array
    {
        // Load departments for dokter/perawat
        $departments = [];
        $primaryDepartmentId = null;

        if (in_array($user->role, [User::ROLE_DOKTER, User::ROLE_PERAWAT])) {
            $user->load("departments");
            $departments = $user->departments
                ->map(function ($dept) {
                    return [
                        "id" => $dept->id,
                        "code" => $dept->code,
                        "name" => $dept->name,
                        "color" => $dept->color,
                        "is_primary" => $dept->pivot->is_primary,
                    ];
                })
                ->toArray();

            $primaryDept = collect($departments)->firstWhere(
                "is_primary",
                true,
            );
            $primaryDepartmentId = $primaryDept ? $primaryDept["id"] : null;
        }

        return [
            "id" => $user->id,
            "name" => $user->name,
            "email" => $user->email,
            "role" => $user->role,
            "role_label" => $user->role_label,
            "phone" => $user->phone,
            "avatar" => $user->avatar,
            "is_active" => $user->is_active,
            "departments" => $departments,
            "primary_department_id" => $primaryDepartmentId,
            // null untuk admin platform
            "clinic" => $user->clinic
                ? [
                    "id" => $user->clinic->id,
                    "code" => $user->clinic->code,
                    "name" => $user->clinic->name,
                    "plan" => $user->clinic->plan,
                    "plan_label" => \App\Models\Clinic::PLAN_LABELS[$user->clinic->plan] ?? $user->clinic->plan,
                    "type" => $user->clinic->type,
                    "type_label" => $user->clinic->type_label,
                    "modules" => $user->clinic->activeModules(),
                    "is_active" => $user->clinic->canOperate(),
                    "subscription_expired" => $user->clinic->isSubscriptionExpired(),
                    "subscription_ends_at" => $user->clinic->subscription_ends_at?->toDateString(),
                ]
                : null,
            "is_platform_admin" => $user->isPlatformAdmin(),
            "patient_id" =>
                $user->role === User::ROLE_PASIEN
                    ? $user->patient()->value("id")
                    : null,
            "email_verified_at" => $user->email_verified_at?->toISOString(),
            "created_at" => $user->created_at->toISOString(),
            "updated_at" => $user->updated_at->toISOString(),
        ];
    }
}
