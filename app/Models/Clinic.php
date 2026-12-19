<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Klinik pelanggan (tenant). Data global, tidak memakai BelongsToClinic.
 */
class Clinic extends Model
{
    public const PLAN_TRIAL = "trial";
    public const PLAN_BASIC = "basic";
    public const PLAN_PRO = "pro";

    public const PLANS = [self::PLAN_TRIAL, self::PLAN_BASIC, self::PLAN_PRO];

    protected $attributes = [
        "plan" => self::PLAN_TRIAL,
        "is_active" => true,
    ];

    protected $fillable = [
        "code",
        "name",
        "plan",
        "is_active",
        "subscription_ends_at",
        "contact_name",
        "contact_phone",
        "contact_email",
        "notes",
    ];

    protected $casts = [
        "is_active" => "boolean",
        "subscription_ends_at" => "date",
    ];

    protected $appends = ["is_subscription_valid"];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function setting(): HasOne
    {
        return $this->hasOne(ClinicSetting::class);
    }

    /** Aktif dan langganan belum lewat (tanpa tanggal = tanpa batas). */
    public function canOperate(): bool
    {
        return $this->is_active &&
            ($this->subscription_ends_at === null ||
                $this->subscription_ends_at->endOfDay()->isFuture());
    }

    public function getIsSubscriptionValidAttribute(): bool
    {
        return $this->canOperate();
    }

    public static function findByCode(?string $code): ?self
    {
        $code = strtoupper(trim((string) $code));
        return $code === "" ? null : self::where("code", $code)->first();
    }
}
