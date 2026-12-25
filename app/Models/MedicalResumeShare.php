<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tautan sementara resume medis untuk pasien (dibuka dengan tanggal lahir). */
class MedicalResumeShare extends Model
{
    use BelongsToClinic;

    public const VALID_DAYS = 7;
    public const MAX_ATTEMPTS = 5;

    protected $fillable = [
        "medical_resume_id", "channel", "recipient", "token_hash",
        "failed_attempts", "expires_at", "opened_at", "created_by",
    ];

    protected $hidden = ["token_hash"];

    protected $casts = [
        "failed_attempts" => "integer",
        "expires_at" => "datetime",
        "opened_at" => "datetime",
    ];

    public function resume(): BelongsTo
    {
        return $this->belongsTo(MedicalResume::class, "medical_resume_id");
    }

    public function isUsable(): bool
    {
        return $this->failed_attempts < self::MAX_ATTEMPTS && (bool) $this->expires_at?->isFuture();
    }
}
