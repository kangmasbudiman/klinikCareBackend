<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Support\CurrentClinic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Pencarian klinik untuk aplikasi pasien (tanpa login).
 * Hanya profil publik klinik yang aktif dan memilih tampil di aplikasi.
 */
class PublicClinicController extends Controller
{
    private const LIMIT = 20;

    public function search(Request $request): JsonResponse
    {
        $data = $request->validate([
            "q" => "required|string|min:2|max:60",
        ]);
        $q = trim($data["q"]);
        $like = "%" . str_replace(["\\", "%", "_"], ["\\\\", "\\%", "\\_"], $q) . "%";

        // Lintas klinik: abaikan header X-Clinic-Code yang mungkin dikirim aplikasi.
        $clinics = CurrentClinic::run(null, fn () => Clinic::query()
            ->with("setting")
            ->where("is_active", true)
            ->where(function (Builder $w) {
                $w->whereNull("subscription_ends_at")->orWhereDate("subscription_ends_at", ">=", now()->toDateString());
            })
            // Klinik tanpa baris pengaturan dianggap tampil (default).
            ->where(function (Builder $w) {
                $w->whereDoesntHave("setting")->orWhereHas("setting", fn (Builder $s) => $s->where("listed_in_app", true));
            })
            ->where(function (Builder $w) use ($q, $like) {
                $w->where("code", strtoupper($q))
                    ->orWhere("name", "like", $like)
                    ->orWhereHas("setting", function (Builder $s) use ($like) {
                        $s->where("name", "like", $like)
                            ->orWhere("city", "like", $like)
                            ->orWhere("province", "like", $like)
                            ->orWhere("address", "like", $like);
                    });
            })
            ->orderBy("name")
            ->limit(self::LIMIT)
            ->get());

        return response()->json([
            "success" => true,
            "data" => $clinics->map(fn (Clinic $c) => $this->present($c))->values(),
        ]);
    }

    private function present(Clinic $clinic): array
    {
        $s = $clinic->setting;

        return [
            "code" => $clinic->code,
            "name" => $s?->name && $s->name !== "Klinik Anda" ? $s->name : $clinic->name,
            "type_label" => Clinic::TYPES[$clinic->type]["label"] ?? null,
            "address" => $s?->full_address ?: null,
            "city" => $s?->city,
            "phone" => $s?->phone,
            "logo" => $s?->logo ? Storage::disk("public")->url($s->logo) : null,
            "telemedicine" => $clinic->hasModule("telemedisin"),
        ];
    }
}
