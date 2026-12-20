<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Models\SubscriptionOrder;
use App\Models\User;
use App\Notifications\SubscriptionOrderDecided;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin platform: cek bukti transfer langganan, konfirmasi (perpanjang
 * otomatis) atau tolak, dan atur rekening tujuan transfer.
 */
class SubscriptionOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SubscriptionOrder::with("clinic:id,code,name,plan,subscription_ends_at")->latest("id");
        if ($status = $request->get("status")) {
            $query->whereIn("status", explode(",", $status));
        }
        if ($search = $request->get("search")) {
            $query->where(fn ($q) => $q->where("order_number", "like", "%{$search}%")
                ->orWhereHas("clinic", fn ($c) => $c->where("name", "like", "%{$search}%")->orWhere("code", "like", "%{$search}%")));
        }
        $orders = $query->paginate((int) $request->get("per_page", 20));

        return response()->json([
            "success" => true,
            "data" => $orders->items(),
            "meta" => [
                "current_page" => $orders->currentPage(),
                "last_page" => $orders->lastPage(),
                "total" => $orders->total(),
                "awaiting" => SubscriptionOrder::where("status", SubscriptionOrder::STATUS_AWAITING)->count(),
            ],
            "bank" => SubscriptionController::bank(),
        ]);
    }

    public function proof(SubscriptionOrder $order): StreamedResponse
    {
        abort_unless($order->proof_path && Storage::disk("local")->exists($order->proof_path), 404);
        return Storage::disk("local")->response($order->proof_path);
    }

    /** Dana sudah masuk: paket diganti bila perlu & masa langganan diperpanjang. */
    public function confirm(Request $request, SubscriptionOrder $order): JsonResponse
    {
        $data = $request->validate(["admin_note" => ["nullable", "string", "max:500"]]);
        if (!in_array($order->status, SubscriptionOrder::OPEN, true)) {
            throw ValidationException::withMessages(["order" => ["Pesanan ini sudah diproses."]]);
        }

        DB::transaction(function () use ($order, $data, $request) {
            $clinic = $order->clinic()->lockForUpdate()->first();
            $clinic->changePlan($order->plan);
            [$start, $end] = $clinic->extendSubscription($order->months);
            $clinic->save();

            $order->update([
                "status" => SubscriptionOrder::STATUS_PAID,
                "admin_note" => $data["admin_note"] ?? null,
                "confirmed_by" => $request->user()->id,
                "decided_at" => now(),
                "period_start" => $start->toDateString(),
                "period_end" => $end->toDateString(),
            ]);
        });

        $this->notifyClinic($order->fresh());

        return response()->json([
            "success" => true,
            "message" => "Pembayaran dikonfirmasi, langganan diperpanjang",
            "data" => $order->fresh("clinic"),
        ]);
    }

    public function reject(Request $request, SubscriptionOrder $order): JsonResponse
    {
        $data = $request->validate(["admin_note" => ["required", "string", "max:500"]]);
        if (!in_array($order->status, SubscriptionOrder::OPEN, true)) {
            throw ValidationException::withMessages(["order" => ["Pesanan ini sudah diproses."]]);
        }
        $order->update([
            "status" => SubscriptionOrder::STATUS_REJECTED,
            "admin_note" => $data["admin_note"],
            "confirmed_by" => $request->user()->id,
            "decided_at" => now(),
        ]);
        $this->notifyClinic($order);

        return response()->json(["success" => true, "message" => "Pembayaran ditolak", "data" => $order->fresh("clinic")]);
    }

    /** Rekening tujuan transfer yang ditampilkan ke klinik. */
    public function updateBank(Request $request): JsonResponse
    {
        $data = $request->validate([
            "bank_name" => ["nullable", "string", "max:60"],
            "account_number" => ["nullable", "string", "max:40", "regex:/^[0-9\\-\\s]+$/"],
            "account_name" => ["nullable", "string", "max:120"],
            "instructions" => ["nullable", "string", "max:500"],
        ]);
        PlatformSetting::setValue("payment_bank", $data);

        return response()->json([
            "success" => true,
            "message" => "Rekening pembayaran disimpan",
            "data" => SubscriptionController::bank(),
        ]);
    }

    private function notifyClinic(SubscriptionOrder $order): void
    {
        $admins = User::withoutGlobalScopes()
            ->where("clinic_id", $order->clinic_id)
            ->whereIn("role", [User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN_KLINIK])
            ->where("is_active", true)
            ->whereNotNull("email")
            ->get();
        Notification::send($admins, new SubscriptionOrderDecided($order));
    }
}
