<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Resume medis yang sudah ditandatangani. Isinya salinan terkunci: koreksi
 * dibuat sebagai versi baru, versi lama berstatus superseded.
 */
class MedicalResume extends Model
{
    use BelongsToClinic;

    public const TYPE_OUTPATIENT = "rawat_jalan";
    public const TYPE_INPATIENT = "rawat_inap";

    public const STATUS_SIGNED = "signed";
    public const STATUS_SUPERSEDED = "superseded";

    protected $fillable = [
        "resume_number", "version", "type", "status", "medical_record_id", "admission_id",
        "patient_id", "doctor_id", "content", "content_hash", "signature_image",
        "doctor_name", "sip_number", "verify_token", "signed_at",
    ];

    protected $hidden = ["content", "content_hash", "signature_image", "verify_token"];

    protected $casts = [
        "version" => "integer",
        "signed_at" => "datetime",
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function shares(): HasMany
    {
        return $this->hasMany(MedicalResumeShare::class)->orderByDesc("id");
    }

    /** Isi resume sebagai array. */
    public function data(): array
    {
        return json_decode($this->content, true) ?: [];
    }

    /**
     * Sidik isi + identitas penanda tangan. Memakai APP_KEY: mengganti APP_KEY
     * membuat semua resume lama terbaca "berubah".
     */
    public function computeHash(): string
    {
        return hash_hmac("sha256", implode("|", [
            $this->clinic_id, $this->resume_number, $this->version, $this->doctor_id,
            $this->doctor_name, $this->sip_number, $this->verify_token, $this->signed_at?->getTimestamp(),
            hash("sha256", (string) $this->signature_image), $this->content,
        ]), (string) config("app.key"));
    }

    public function isIntact(): bool
    {
        return hash_equals($this->content_hash, $this->computeHash());
    }

    /** Versi yang berlaku untuk nomor resume ini. */
    public function latestVersion(): self
    {
        if ($this->status === self::STATUS_SIGNED) {
            return $this;
        }

        return static::withoutGlobalScopes()
            ->where("clinic_id", $this->clinic_id)
            ->where("resume_number", $this->resume_number)
            ->where("status", self::STATUS_SIGNED)
            ->orderByDesc("version")
            ->first() ?? $this;
    }

    public function verifyUrl(): string
    {
        return self::frontendUrl("/verifikasi/{$this->verify_token}");
    }

    public static function frontendUrl(string $path): string
    {
        return rtrim((string) config("app.frontend_url", config("app.url")), "/") . $path;
    }

    public static function generateNumber(): string
    {
        $prefix = "RSM-" . now()->format("Ym") . "-";
        $last = static::where("resume_number", "like", $prefix . "%")
            ->orderByDesc("resume_number")
            ->lockForUpdate()
            ->value("resume_number");

        return $prefix . str_pad((string) ($last ? ((int) substr($last, -5)) + 1 : 1), 5, "0", STR_PAD_LEFT);
    }
}
