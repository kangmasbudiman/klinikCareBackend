<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pesanan paket langganan (transfer manual). Data lintas klinik milik
 * platform, jadi tidak memakai BelongsToClinic; akses klinik selalu
 * difilter clinic_id secara eksplisit.
 */
class SubscriptionOrder extends Model
{
    public const STATUS_PENDING = "pending_payment";
    public const STATUS_AWAITING = "awaiting_confirmation";
    public const STATUS_PAID = "paid";
    public const STATUS_REJECTED = "rejected";
    public const STATUS_CANCELLED = "cancelled";

    /** Pesanan yang masih berjalan (klinik hanya boleh punya satu). */
    public const OPEN = [self::STATUS_PENDING, self::STATUS_AWAITING];

    public const STATUS_LABELS = [
        self::STATUS_PENDING => "Menunggu Pembayaran",
        self::STATUS_AWAITING => "Menunggu Konfirmasi",
        self::STATUS_PAID => "Lunas",
        self::STATUS_REJECTED => "Ditolak",
        self::STATUS_CANCELLED => "Dibatalkan",
    ];

    protected $fillable = [
        "clinic_id", "order_number", "plan", "months", "amount", "status",
        "proof_path", "payer_name", "payer_bank", "transfer_date", "notes",
        "admin_note", "created_by", "confirmed_by", "submitted_at", "decided_at",
        "period_start", "period_end",
    ];

    protected $casts = [
        "months" => "integer",
        "amount" => "integer",
        "transfer_date" => "date:Y-m-d",
        "period_start" => "date:Y-m-d",
        "period_end" => "date:Y-m-d",
        "submitted_at" => "datetime",
        "decided_at" => "datetime",
    ];

    protected $hidden = ["proof_path"];

    protected $appends = ["status_label", "plan_label", "has_proof"];

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function getPlanLabelAttribute(): string
    {
        return Clinic::PLAN_LABELS[$this->plan] ?? $this->plan;
    }

    public function getHasProofAttribute(): bool
    {
        return (bool) $this->proof_path;
    }

    public static function nextNumber(): string
    {
        $prefix = "LGN-" . now()->format("Ymd") . "-";
        $last = static::where("order_number", "like", "{$prefix}%")->orderByDesc("order_number")->value("order_number");
        $seq = $last ? ((int) substr($last, -4)) + 1 : 1;
        return $prefix . str_pad((string) $seq, 4, "0", STR_PAD_LEFT);
    }
}
