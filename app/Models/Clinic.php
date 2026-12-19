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

    public const VIA_PLATFORM = "platform";
    public const VIA_SELF_SIGNUP = "self_signup";

    /** Kode klinik: huruf/angka, dipakai pasien & kiosk (?clinic=KODE). */
    public const CODE_PATTERN = "/^[A-Z0-9]{3,20}$/";

    protected $attributes = [
        "plan" => self::PLAN_TRIAL,
        "is_active" => true,
    ];

    protected $fillable = [
        "code",
        "name",
        "plan",
        "registered_via",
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

    /**
     * Usulan kode unik dari nama klinik, mis. "Klinik Sehat Sentosa" → "SEHATSENTOSA".
     */
    public static function suggestCode(string $name): string
    {
        $words = preg_split("/\\s+/", strtoupper(trim($name))) ?: [];
        // Kata umum tidak membedakan klinik
        $words = array_filter($words, fn($w) => !in_array($w, ["KLINIK", "CLINIC", "PRATAMA", "UTAMA", "DR", "DR."], true));
        $base = preg_replace("/[^A-Z0-9]/", "", implode("", $words)) ?: "KLINIK";
        $base = substr(str_pad($base, 3, "X"), 0, 16);

        $code = $base;
        for ($i = 2; static::where("code", $code)->exists(); $i++) {
            $code = $base . $i;
        }
        return $code;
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
