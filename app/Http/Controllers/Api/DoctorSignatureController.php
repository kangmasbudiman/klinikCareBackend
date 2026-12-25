<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DoctorSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** Tanda tangan elektronik milik akun yang sedang login. */
class DoctorSignatureController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(["success" => true, "data" => self::present($request->user()->id)]);
    }

    /** Buat atau ubah tanda tangan. Selalu butuh password akun. */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        $signature = DoctorSignature::where("user_id", $user->id)->first();
        $required = $signature ? "nullable" : "required";

        $data = $request->validate([
            "sip_number" => ["required", "string", "max:80"],
            "image" => [$required, "string", "max:400000"],
            "pin" => [$required, "digits:6"],
            "password" => ["required", "string"],
        ], [
            "sip_number.required" => "Nomor SIP wajib diisi",
            "image.required" => "Buat tanda tangan terlebih dahulu",
            "pin.required" => "PIN wajib diisi",
            "pin.digits" => "PIN harus 6 angka",
        ]);

        $key = "doctor-signature:{$user->id}";
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(["password" => "Terlalu banyak percobaan. Coba lagi beberapa menit."]);
        }
        if (!Hash::check($data["password"], $user->password)) {
            RateLimiter::hit($key, 900);
            throw ValidationException::withMessages(["password" => "Password akun salah"]);
        }
        RateLimiter::clear($key);

        $signature ??= new DoctorSignature(["user_id" => $user->id]);
        $signature->sip_number = trim($data["sip_number"]);
        if (!empty($data["image"])) {
            $signature->image = $this->jpeg($data["image"]);
        }
        if (!empty($data["pin"])) {
            $signature->pin = $data["pin"];
            RateLimiter::clear(self::pinKey($user->id));
        }
        $signature->save();

        return response()->json([
            "success" => true,
            "message" => "Tanda tangan disimpan",
            "data" => self::present($user->id),
        ]);
    }

    public static function pinKey(int $userId): string
    {
        return "resume-pin:{$userId}";
    }

    public static function present(int $userId): array
    {
        $s = DoctorSignature::where("user_id", $userId)->first();

        return [
            "configured" => (bool) $s,
            "sip_number" => $s?->sip_number,
            "image" => $s ? "data:image/jpeg;base64,{$s->image}" : null,
            "updated_at" => $s?->updated_at?->toIso8601String(),
        ];
    }

    /** Hanya JPEG asli yang diterima (peramban mengubah gambar ke JPEG). */
    private function jpeg(string $dataUrl): string
    {
        $bytes = str_starts_with($dataUrl, "data:image/jpeg;base64,")
            ? base64_decode(substr($dataUrl, 23), true)
            : false;
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        if (!$info || $info[2] !== IMAGETYPE_JPEG || $info[0] > 2000 || $info[1] > 2000) {
            throw ValidationException::withMessages(["image" => "Gambar tanda tangan tidak valid"]);
        }

        return base64_encode($bytes);
    }
}
