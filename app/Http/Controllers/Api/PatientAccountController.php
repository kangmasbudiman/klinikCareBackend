<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Patient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Staff-side management of a patient's mobile app login.
 */
class PatientAccountController extends Controller
{
    public function show(Patient $patient): JsonResponse
    {
        $user = $patient->user;

        return response()->json([
            "success" => true,
            "data" => $user
                ? [
                    "has_account" => true,
                    "email" => $user->email,
                    "is_active" => $user->is_active,
                    "created_at" => $user->created_at?->toISOString(),
                ]
                : ["has_account" => false],
        ]);
    }

    public function store(Request $request, Patient $patient): JsonResponse
    {
        if ($patient->user_id) {
            return response()->json(
                [
                    "success" => false,
                    "message" => "Pasien ini sudah memiliki akun aplikasi",
                ],
                422,
            );
        }

        $validated = $request->validate([
            "email" => "required|email|max:255|unique:users,email",
            "password" => "required|string|min:8",
        ]);

        $user = $patient->createAccount(
            $validated["email"],
            $validated["password"],
        );

        return response()->json(
            [
                "success" => true,
                "message" => "Akun aplikasi pasien berhasil dibuat",
                "data" => [
                    "has_account" => true,
                    "email" => $user->email,
                    "is_active" => $user->is_active,
                ],
            ],
            201,
        );
    }

    /**
     * Staff sets a new password, e.g. when the patient forgot it and
     * has no access to their email. Signs the patient out everywhere.
     */
    public function resetPassword(Request $request, Patient $patient): JsonResponse
    {
        $user = $patient->user;
        if (!$user) {
            return $this->noAccount();
        }

        $validated = $request->validate([
            "password" => "required|string|min:8",
        ]);

        $user->forceFill([
            "password" => Hash::make($validated["password"]),
        ])->save();
        $user->tokens()->delete();

        return response()->json([
            "success" => true,
            "message" => "Password akun aplikasi berhasil direset",
        ]);
    }

    /**
     * Enable or disable the patient's app login. Disabling also signs the
     * patient out of every device.
     */
    public function updateStatus(Request $request, Patient $patient): JsonResponse
    {
        $user = $patient->user;
        if (!$user) {
            return $this->noAccount();
        }

        $validated = $request->validate([
            "is_active" => "required|boolean",
        ]);

        $user->forceFill(["is_active" => $validated["is_active"]])->save();
        if (!$user->is_active) {
            $user->tokens()->delete();
        }

        return response()->json([
            "success" => true,
            "message" => $user->is_active
                ? "Akun aplikasi diaktifkan"
                : "Akun aplikasi dinonaktifkan",
            "data" => [
                "has_account" => true,
                "email" => $user->email,
                "is_active" => $user->is_active,
                "created_at" => $user->created_at?->toISOString(),
            ],
        ]);
    }

    private function noAccount(): JsonResponse
    {
        return response()->json(
            [
                "success" => false,
                "message" => "Pasien ini belum memiliki akun aplikasi",
            ],
            404,
        );
    }
}
