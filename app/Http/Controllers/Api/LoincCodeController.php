<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LoincCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Pencarian kode LOINC (rekomendasi saat mengisi layanan lab/radiologi). */
class LoincCodeController extends Controller
{
    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            "q" => ["nullable", "string", "max:100"],
            "category" => ["nullable", Rule::in(array_keys(LoincCode::CATEGORIES))],
        ]);
        // Kata umum di nama layanan ("Cek Gula Darah", "Tes Kehamilan") tidak ikut dicari.
        $stop = ["cek", "tes", "test", "pemeriksaan", "periksa", "lab", "laboratorium", "dan", "+"];
        $words = collect(preg_split("/\s+/", mb_strtolower(trim($validated["q"] ?? "")), -1, PREG_SPLIT_NO_EMPTY))
            ->reject(fn ($w) => in_array($w, $stop, true))
            ->take(5)
            ->values();

        $base = fn () => LoincCode::where("is_active", true)
            ->when($validated["category"] ?? null, fn ($q, $c) => $q->where("category", $c));
        $match = function ($q, string $word) {
            $like = "%" . str_replace(["%", "_"], ["\\%", "\\_"], $word) . "%";
            $q->where(fn ($w) => $w->where("code", "like", $like)
                ->orWhere("name_id", "like", $like)
                ->orWhere("display", "like", $like));
        };
        $columns = ["id", "code", "display", "name_id", "category"];

        // Utamakan yang cocok semua kata; bila kosong, cukup salah satu kata.
        $query = $base();
        $words->each(fn ($w) => $match($query, $w));
        $items = $query->orderBy("name_id")->limit(10)->get($columns);

        if ($items->isEmpty() && $words->count() > 1) {
            $items = $base()
                ->where(fn ($q) => $words->each(fn ($w) => $q->orWhere(fn ($o) => $match($o, $w))))
                ->orderBy("name_id")->limit(10)->get($columns);
        }

        return response()->json(["success" => true, "data" => $items]);
    }
}
