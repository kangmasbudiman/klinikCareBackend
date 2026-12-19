<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Catatan setiap panggilan ke API SATUSEHAT (untuk audit & kirim ulang). */
class SatuSehatLog extends Model
{
    use BelongsToClinic;

    public const UPDATED_AT = null;

    protected $table = "satusehat_logs";

    protected $fillable = [
        "resource_type",
        "action",
        "subject_type",
        "subject_id",
        "http_method",
        "url",
        "status_code",
        "success",
        "error_message",
        "request_body",
        "response_body",
        "duration_ms",
    ];

    protected $casts = [
        "success" => "boolean",
        "request_body" => "array",
        "response_body" => "array",
    ];

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
