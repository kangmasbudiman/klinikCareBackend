<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\PlatformSetting;
use App\Support\CurrentClinic;
use Illuminate\Http\JsonResponse;

/**
 * Info langganan klinik untuk admin klinik: paket, masa berlaku, modul,
 * dan kontak tim penjualan untuk perpanjang/upgrade.
 */
class SubscriptionController extends Controller
{
    /** Mulai diingatkan sekian hari sebelum langganan berakhir. */
    public const REMIND_DAYS = 14;

    public function show(): JsonResponse
    {
        $clinic = CurrentClinic::get();
        $planMatrix = Clinic::planModules();

        return response()->json([
            "success" => true,
            "data" => [
                "clinic" => ["name" => $clinic->name, "code" => $clinic->code],
                ...self::status($clinic),
                "entitled_modules" => $clinic->entitledModules(),
                "active_modules" => $clinic->activeModules(),
                "extra_modules" => $clinic->extra_modules ?? [],
                "plans" => collect(Clinic::PLANS)->map(fn ($p) => [
                    "key" => $p,
                    "label" => Clinic::PLAN_LABELS[$p] ?? $p,
                    "modules" => $planMatrix[$p],
                ])->values(),
                "modules" => collect(Clinic::MODULES)->map(fn ($m, $key) => ["key" => $key, ...$m])->values(),
                "contact" => self::contact(),
            ],
        ]);
    }

    /** Status langganan: trial | active | expiring | expired | inactive. */
    public static function status(Clinic $clinic): array
    {
        $ends = $clinic->subscription_ends_at;
        $daysLeft = $ends ? (int) now()->startOfDay()->diffInDays($ends->copy()->startOfDay(), false) : null;

        $status = match (true) {
            !$clinic->is_active => "inactive",
            $daysLeft !== null && $daysLeft < 0 => "expired",
            $clinic->plan === Clinic::PLAN_TRIAL => "trial",
            $daysLeft !== null && $daysLeft <= self::REMIND_DAYS => "expiring",
            default => "active",
        };

        return [
            "plan" => $clinic->plan,
            "plan_label" => Clinic::PLAN_LABELS[$clinic->plan] ?? $clinic->plan,
            "status" => $status,
            "subscription_ends_at" => $ends?->toDateString(),
            "days_left" => $daysLeft,
        ];
    }

    /** Kontak penjualan (diatur admin platform). */
    public static function contact(): array
    {
        $saved = PlatformSetting::getValue("sales_contact", []);
        return [
            "whatsapp" => $saved["whatsapp"] ?? null,
            "email" => $saved["email"] ?? null,
        ];
    }
}
