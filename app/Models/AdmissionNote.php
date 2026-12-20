<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Catatan visite / CPPT harian (SOAP + tanda vital). */
class AdmissionNote extends Model
{
    use BelongsToClinic;

    protected $fillable = [
        "admission_id", "user_id", "author_role", "noted_at",
        "subjective", "objective", "assessment", "plan",
        "blood_pressure_systolic", "blood_pressure_diastolic", "heart_rate",
        "respiratory_rate", "temperature", "oxygen_saturation",
    ];

    protected $casts = [
        "noted_at" => "datetime",
        "temperature" => "decimal:1",
    ];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, "user_id");
    }
}
