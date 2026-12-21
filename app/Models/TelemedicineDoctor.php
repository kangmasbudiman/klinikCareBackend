<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dokter yang membuka layanan telemedisin, dengan tarif & durasi per sesi. */
class TelemedicineDoctor extends Model
{
    use BelongsToClinic;

    protected $fillable = ["doctor_id", "department_id", "fee", "duration_minutes", "is_active", "bio"];

    protected $casts = [
        "fee" => "integer",
        "duration_minutes" => "integer",
        "is_active" => "boolean",
    ];

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, "doctor_id");
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function scopeActive($query)
    {
        return $query->where("is_active", true);
    }
}
