<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeleconsultationMessage extends Model
{
    use BelongsToClinic;

    public const FROM_PATIENT = "patient";
    public const FROM_DOCTOR = "doctor";
    public const FROM_STAFF = "staff";
    public const FROM_SYSTEM = "system";

    protected $fillable = [
        "teleconsultation_id",
        "sender_id",
        "sender_type",
        "body",
        "attachment_path",
        "attachment_mime",
        "read_at",
    ];

    protected $casts = ["read_at" => "datetime"];

    protected $hidden = ["attachment_path", "clinic_id"];

    protected $appends = ["has_attachment"];

    public function teleconsultation(): BelongsTo
    {
        return $this->belongsTo(Teleconsultation::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, "sender_id");
    }

    public function getHasAttachmentAttribute(): bool
    {
        return $this->attachment_path !== null;
    }
}
