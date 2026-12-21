<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Konsultasi telemedisin (chat + video) antara pasien dan dokter.
 *
 * pending_payment → (upload bukti) awaiting_confirmation → (klinik konfirmasi)
 * confirmed → (dokter mulai) in_progress → (dokter selesai) completed.
 * Bukti ditolak → rejected (pasien boleh upload ulang sebelum batas waktu).
 * Tidak dibayar sampai batas waktu → expired. Dibatalkan → cancelled.
 */
class Teleconsultation extends Model
{
    use BelongsToClinic;

    public const PENDING_PAYMENT = "pending_payment";
    public const AWAITING_CONFIRMATION = "awaiting_confirmation";
    public const REJECTED = "rejected";
    public const CONFIRMED = "confirmed";
    public const IN_PROGRESS = "in_progress";
    public const COMPLETED = "completed";
    public const CANCELLED = "cancelled";
    public const EXPIRED = "expired";

    public const STATUS_LABELS = [
        self::PENDING_PAYMENT => "Menunggu pembayaran",
        self::AWAITING_CONFIRMATION => "Menunggu konfirmasi pembayaran",
        self::REJECTED => "Bukti pembayaran ditolak",
        self::CONFIRMED => "Terjadwal",
        self::IN_PROGRESS => "Sedang berlangsung",
        self::COMPLETED => "Selesai",
        self::CANCELLED => "Dibatalkan",
        self::EXPIRED => "Kedaluwarsa",
    ];

    /** Status yang masih memakai slot jadwal dokter. */
    public const HOLDS_SLOT = [
        self::PENDING_PAYMENT,
        self::AWAITING_CONFIRMATION,
        self::REJECTED,
        self::CONFIRMED,
        self::IN_PROGRESS,
    ];

    /** Status yang masih menunggu pembayaran (boleh upload bukti). */
    public const AWAITING_PROOF = [self::PENDING_PAYMENT, self::REJECTED];

    /** Ruang video boleh dibuka sejak N menit sebelum jadwal. */
    public const VIDEO_OPEN_BEFORE_MINUTES = 10;
    /** ...sampai N menit setelah sesi seharusnya selesai. */
    public const VIDEO_GRACE_AFTER_MINUTES = 60;

    protected $fillable = [
        "consult_number",
        "patient_id",
        "doctor_id",
        "department_id",
        "scheduled_at",
        "duration_minutes",
        "fee",
        "complaint",
        "status",
        "payment_due_at",
        "proof_path",
        "payer_name",
        "payer_bank",
        "transfer_date",
        "submitted_at",
        "payment_confirmed_by",
        "payment_confirmed_at",
        "payment_note",
        "invoice_id",
        "room_name",
        "started_at",
        "ended_at",
        "medical_record_id",
        "cancel_reason",
        "cancelled_by",
    ];

    protected $casts = [
        "scheduled_at" => "datetime:Y-m-d H:i:s",
        "payment_due_at" => "datetime",
        "transfer_date" => "date:Y-m-d",
        "submitted_at" => "datetime",
        "payment_confirmed_at" => "datetime",
        "started_at" => "datetime",
        "ended_at" => "datetime",
        "fee" => "integer",
        "duration_minutes" => "integer",
    ];

    protected $hidden = ["proof_path", "room_name", "clinic_id"];

    protected $appends = ["status_label", "ends_at", "has_proof", "can_join_video", "can_chat"];

    protected static function booted(): void
    {
        static::creating(function (self $c) {
            $c->consult_number ??= self::generateNumber();
            $c->room_name ??= "clinexa-" . Str::lower(Str::random(28));
        });
    }

    public static function generateNumber(): string
    {
        do {
            $number = "TM-" . now()->format("Ymd") . "-" . Str::upper(Str::random(5));
        } while (self::withoutGlobalScopes()->where("consult_number", $number)->exists());

        return $number;
    }

    // ---------- relasi ----------

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, "doctor_id");
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function medicalRecord(): BelongsTo
    {
        return $this->belongsTo(MedicalRecord::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, "payment_confirmed_by");
    }

    public function messages(): HasMany
    {
        return $this->hasMany(TeleconsultationMessage::class);
    }

    // ---------- scope ----------

    public function scopeHoldingSlot($query)
    {
        return $query->whereIn("status", self::HOLDS_SLOT);
    }

    /** Belum dibayar dan sudah lewat batas waktu bayar. */
    public function scopeOverdue($query)
    {
        return $query
            ->whereIn("status", self::AWAITING_PROOF)
            ->whereNotNull("payment_due_at")
            ->where("payment_due_at", "<", now());
    }

    // ---------- atribut ----------

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function getEndsAtAttribute(): ?string
    {
        return $this->scheduled_at?->copy()->addMinutes($this->duration_minutes)->format("Y-m-d H:i:s");
    }

    public function getHasProofAttribute(): bool
    {
        return $this->proof_path !== null;
    }

    public function getCanJoinVideoAttribute(): bool
    {
        return $this->videoIsOpen();
    }

    public function getCanChatAttribute(): bool
    {
        return $this->chatIsOpen();
    }

    // ---------- aturan ----------

    public function isOverdue(): bool
    {
        return in_array($this->status, self::AWAITING_PROOF, true)
            && $this->payment_due_at !== null
            && $this->payment_due_at->isPast();
    }

    /** Tandai kedaluwarsa bila belum dibayar lewat batas waktu. */
    public function expireIfOverdue(): bool
    {
        if (!$this->isOverdue()) {
            return false;
        }
        $this->update(["status" => self::EXPIRED]);

        return true;
    }

    public function chatIsOpen(): bool
    {
        return in_array($this->status, [self::CONFIRMED, self::IN_PROGRESS], true);
    }

    public function videoIsOpen(?Carbon $at = null): bool
    {
        if ($this->status === self::IN_PROGRESS) {
            return true;
        }
        if ($this->status !== self::CONFIRMED || !$this->scheduled_at) {
            return false;
        }
        $at ??= now();
        $opens = $this->scheduled_at->copy()->subMinutes(self::VIDEO_OPEN_BEFORE_MINUTES);
        $closes = $this->scheduled_at->copy()->addMinutes($this->duration_minutes + self::VIDEO_GRACE_AFTER_MINUTES);

        return $at->betweenIncluded($opens, $closes);
    }

    /** Tautan ruang video Jitsi untuk nama tampilan tertentu. */
    public function videoUrl(string $displayName): string
    {
        $base = rtrim((string) config("services.jitsi.base_url", "https://meet.jit.si"), "/");
        $config = [
            "config.prejoinPageEnabled=false",
            "config.prejoinConfig.enabled=false",
            "config.disableDeepLinking=true",
            'userInfo.displayName="' . rawurlencode($displayName) . '"',
            'config.subject="' . rawurlencode("Konsultasi " . $this->consult_number) . '"',
        ];

        return "{$base}/{$this->room_name}#" . implode("&", $config);
    }

    public function videoPayload(string $displayName): array
    {
        return [
            "url" => $this->videoUrl($displayName),
            "base_url" => rtrim((string) config("services.jitsi.base_url", "https://meet.jit.si"), "/"),
            "room" => $this->room_name,
            "display_name" => $displayName,
        ];
    }
}
