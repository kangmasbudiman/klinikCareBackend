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
    // Paket: Perintis Rp199rb (10 klinik pertama, harga dikunci 12 bulan),
    // Klinik Rp249rb/bln, Klinik Plus Rp499rb/bln. Kunci basic/pro dipertahankan
    // agar data lama tetap valid.
    public const PLAN_TRIAL = "trial";
    public const PLAN_PERINTIS = "perintis";
    public const PLAN_BASIC = "basic";
    public const PLAN_PRO = "pro";

    public const PLANS = [self::PLAN_TRIAL, self::PLAN_PERINTIS, self::PLAN_BASIC, self::PLAN_PRO];

    public const PLAN_LABELS = [
        self::PLAN_TRIAL => "Trial",
        self::PLAN_PERINTIS => "Perintis",
        self::PLAN_BASIC => "Klinik",
        self::PLAN_PRO => "Klinik Plus",
    ];

    public const VIA_PLATFORM = "platform";
    public const VIA_SELF_SIGNUP = "self_signup";

    /**
     * Jenis klinik. Menentukan modul bawaan saat mendaftar; setelah itu
     * modul bisa diatur bebas oleh admin klinik / admin platform.
     */
    public const TYPES = [
        "umum" => [
            "label" => "Klinik Pratama / Umum",
            "modules" => ["farmasi", "penunjang", "antrian_mandiri", "satusehat", "surat_medis"],
        ],
        "utama" => [
            "label" => "Klinik Utama / Spesialis",
            "modules" => ["farmasi", "penunjang", "antrian_mandiri", "satusehat", "surat_medis"],
        ],
        "gigi" => [
            "label" => "Klinik Gigi",
            "modules" => ["farmasi", "antrian_mandiri", "satusehat", "surat_medis", "gigi"],
        ],
        "kecantikan" => [
            "label" => "Klinik Kecantikan / Estetika",
            "modules" => ["farmasi", "kecantikan"],
        ],
        "ibu_anak" => [
            "label" => "Klinik Ibu & Anak / Bersalin",
            "modules" => ["farmasi", "penunjang", "antrian_mandiri", "satusehat", "surat_medis", "rawat_inap"],
        ],
        "rawat_inap" => [
            "label" => "Klinik Rawat Inap",
            "modules" => ["farmasi", "penunjang", "antrian_mandiri", "satusehat", "surat_medis", "rawat_inap"],
        ],
    ];

    /**
     * Modul fitur. available=false: belum dibangun ("segera hadir"); boleh
     * dipilih sebagai minat, tapi belum menambah menu apa pun.
     */
    public const MODULES = [
        "farmasi" => ["label" => "Farmasi & Stok Obat", "available" => true],
        "penunjang" => ["label" => "Laboratorium & Radiologi", "available" => true],
        "antrian_mandiri" => ["label" => "Anjungan & Layar Antrian", "available" => true],
        "satusehat" => ["label" => "Integrasi SATUSEHAT", "available" => true],
        "surat_medis" => ["label" => "Surat Medis", "available" => true],
        "rawat_inap" => ["label" => "Rawat Inap", "available" => true],
        "kecantikan" => ["label" => "Perawatan Kecantikan", "available" => false],
        "gigi" => ["label" => "Odontogram Gigi", "available" => false],
        "bpjs" => ["label" => "Bridging BPJS (PCare)", "available" => true],
    ];

    /** Kode klinik: huruf/angka, dipakai pasien & kiosk (?clinic=KODE). */
    public const CODE_PATTERN = "/^[A-Z0-9]{3,20}$/";

    protected $attributes = [
        "type" => "umum",
        "plan" => self::PLAN_TRIAL,
        "is_active" => true,
    ];

    protected $fillable = [
        "code",
        "name",
        "type",
        "modules",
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
        "subscription_ends_at" => "date:Y-m-d",
        "modules" => "array",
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

    public static function defaultModulesFor(string $type): array
    {
        return self::TYPES[$type]["modules"] ?? self::TYPES["umum"]["modules"];
    }

    /** Modul tanpa duplikat & hanya kunci yang dikenal, urut sesuai MODULES. */
    public static function normalizeModules(array $modules): array
    {
        return array_values(array_filter(
            array_keys(self::MODULES),
            fn ($key) => in_array($key, $modules, true),
        ));
    }

    public function hasModule(string $module): bool
    {
        // modules null = data lama sebelum ada modul: anggap semua aktif
        return $this->modules === null || in_array($module, $this->modules, true);
    }

    public function getTypeLabelAttribute(): string
    {
        return self::TYPES[$this->type]["label"] ?? $this->type;
    }
}
