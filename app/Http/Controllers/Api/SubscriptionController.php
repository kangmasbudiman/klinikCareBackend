<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\PlatformSetting;
use App\Models\SubscriptionOrder;
use App\Models\User;
use App\Notifications\SubscriptionProofSubmitted;
use App\Support\CurrentClinic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Info langganan klinik untuk admin klinik: paket, masa berlaku, modul,
 * kontak penjualan, serta pembelian/perpanjangan via transfer manual
 * (buat tagihan → upload bukti → dikonfirmasi admin platform).
 * Tetap bisa diakses admin saat langganan habis (lihat ResolveClinic).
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
                "bank" => self::bank(),
                "prices" => collect($clinic->purchasablePlans())->map(fn ($prices, $plan) => [
                    "plan" => $plan,
                    "label" => Clinic::PLAN_LABELS[$plan] ?? $plan,
                    "prices" => collect($prices)->map(fn ($amount, $months) => [
                        "months" => $months,
                        "amount" => $amount,
                    ])->values(),
                ])->values(),
                "open_order" => SubscriptionOrder::where("clinic_id", $clinic->id)
                    ->whereIn("status", SubscriptionOrder::OPEN)->latest("id")->first(),
                "orders" => SubscriptionOrder::where("clinic_id", $clinic->id)
                    ->latest("id")->limit(12)->get(),
            ],
        ]);
    }

    /** Buat tagihan paket. Satu klinik hanya punya satu tagihan berjalan. */
    public function createOrder(Request $request): JsonResponse
    {
        $clinic = CurrentClinic::get();
        $options = $clinic->purchasablePlans();
        $data = $request->validate([
            "plan" => ["required", "string", "in:" . implode(",", array_keys($options))],
            "months" => ["required", "integer"],
        ]);
        $amount = $options[$data["plan"]][(int) $data["months"]] ?? null;
        if ($amount === null) {
            throw ValidationException::withMessages(["months" => ["Durasi tidak tersedia untuk paket ini."]]);
        }

        $open = SubscriptionOrder::where("clinic_id", $clinic->id)->whereIn("status", SubscriptionOrder::OPEN)->first();
        if ($open?->status === SubscriptionOrder::STATUS_AWAITING) {
            throw ValidationException::withMessages([
                "plan" => ["Masih ada pembayaran yang menunggu konfirmasi ({$open->order_number})."],
            ]);
        }
        // Tagihan yang belum dibayar diganti dengan pilihan baru
        $open?->update(["status" => SubscriptionOrder::STATUS_CANCELLED, "decided_at" => now()]);

        $order = SubscriptionOrder::create([
            "clinic_id" => $clinic->id,
            "order_number" => SubscriptionOrder::nextNumber(),
            "plan" => $data["plan"],
            "months" => (int) $data["months"],
            "amount" => $amount,
            "status" => SubscriptionOrder::STATUS_PENDING,
            "created_by" => $request->user()->id,
        ]);

        return response()->json(["success" => true, "message" => "Tagihan dibuat", "data" => $order], 201);
    }

    /** Upload bukti transfer → menunggu konfirmasi admin platform. */
    public function submitProof(Request $request, SubscriptionOrder $order): JsonResponse
    {
        $this->ownOrder($order);
        if (!in_array($order->status, SubscriptionOrder::OPEN, true)) {
            throw ValidationException::withMessages(["proof" => ["Tagihan ini sudah tidak bisa diubah."]]);
        }
        $data = $request->validate([
            "proof" => ["required", "file", "mimes:jpg,jpeg,png,webp,pdf", "max:5120"],
            "payer_name" => ["required", "string", "max:120"],
            "payer_bank" => ["required", "string", "max:60"],
            "transfer_date" => ["required", "date", "before_or_equal:today"],
            "notes" => ["nullable", "string", "max:500"],
        ]);

        if ($order->proof_path) {
            Storage::disk("local")->delete($order->proof_path);
        }
        $path = $request->file("proof")->store("subscription-proofs/{$order->clinic_id}", "local");

        $order->update([
            "proof_path" => $path,
            "payer_name" => $data["payer_name"],
            "payer_bank" => $data["payer_bank"],
            "transfer_date" => $data["transfer_date"],
            "notes" => $data["notes"] ?? null,
            "status" => SubscriptionOrder::STATUS_AWAITING,
            "submitted_at" => now(),
        ]);

        $admins = User::withoutGlobalScopes()->where("role", User::ROLE_PLATFORM_ADMIN)->where("is_active", true)->get();
        Notification::send($admins, new SubscriptionProofSubmitted($order));

        return response()->json([
            "success" => true,
            "message" => "Bukti transfer terkirim. Kami akan mengonfirmasi secepatnya.",
            "data" => $order->fresh(),
        ]);
    }

    public function cancelOrder(SubscriptionOrder $order): JsonResponse
    {
        $this->ownOrder($order);
        if ($order->status !== SubscriptionOrder::STATUS_PENDING) {
            throw ValidationException::withMessages(["order" => ["Hanya tagihan yang belum dibayar yang bisa dibatalkan."]]);
        }
        $order->update(["status" => SubscriptionOrder::STATUS_CANCELLED, "decided_at" => now()]);

        return response()->json(["success" => true, "message" => "Tagihan dibatalkan", "data" => $order]);
    }

    private function ownOrder(SubscriptionOrder $order): void
    {
        abort_unless($order->clinic_id === CurrentClinic::id(), 404);
    }

    /** Rekening tujuan transfer (diatur admin platform). */
    public static function bank(): array
    {
        $saved = PlatformSetting::getValue("payment_bank", []);
        return [
            "bank_name" => $saved["bank_name"] ?? null,
            "account_number" => $saved["account_number"] ?? null,
            "account_name" => $saved["account_name"] ?? null,
            "instructions" => $saved["instructions"] ?? null,
        ];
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
