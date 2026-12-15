<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Patient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
}
