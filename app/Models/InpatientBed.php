<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InpatientBed extends Model
{
    use BelongsToClinic;

    public const STATUS_AVAILABLE = "available";
    public const STATUS_OCCUPIED = "occupied";
    public const STATUS_CLEANING = "cleaning";
    public const STATUS_MAINTENANCE = "maintenance";

    public const STATUSES = [
        self::STATUS_AVAILABLE => "Kosong",
        self::STATUS_OCCUPIED => "Terisi",
        self::STATUS_CLEANING => "Dibersihkan",
        self::STATUS_MAINTENANCE => "Perbaikan",
    ];

    protected $fillable = ["inpatient_room_id", "code", "status"];

    public function room(): BelongsTo
    {
        return $this->belongsTo(InpatientRoom::class, "inpatient_room_id");
    }

    /** Pasien yang sedang menempati bed ini. */
    public function currentAdmission(): HasOne
    {
        return $this->hasOne(Admission::class)->where("status", Admission::STATUS_ACTIVE);
    }
}
