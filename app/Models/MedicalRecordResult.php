<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Hasil pemeriksaan penunjang (lab/radiologi) satu layanan pada kunjungan. */
class MedicalRecordResult extends Model
{
    use BelongsToClinic;

    public const CATEGORIES = ["laboratorium", "radiologi"];

    public const INTERPRETATIONS = [
        "N" => "Normal",
        "H" => "Tinggi",
        "L" => "Rendah",
        "A" => "Abnormal",
    ];

    protected $fillable = [
        "medical_record_id", "service_id", "category", "loinc_code", "loinc_display",
        "value", "unit", "reference_range", "interpretation", "conclusion",
        "observed_at", "performer_id",
    ];

    protected $casts = [
        "observed_at" => "datetime",
        "satusehat_resource_ids" => "array",
        "satusehat_sent_at" => "datetime",
        "satusehat_queued_at" => "datetime",
    ];

    public function medicalRecord(): BelongsTo
    {
        return $this->belongsTo(MedicalRecord::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, "performer_id");
    }
}
