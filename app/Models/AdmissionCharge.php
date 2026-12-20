<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tindakan, obat, atau biaya lain selama rawat inap. */
class AdmissionCharge extends Model
{
    use BelongsToClinic;

    public const TYPES = ["service", "medicine", "other"];

    protected $fillable = [
        "admission_id", "item_type", "service_id", "medicine_id", "item_name",
        "quantity", "unit_price", "total_price", "charged_at", "user_id", "notes",
    ];

    protected $casts = [
        "unit_price" => "decimal:2",
        "total_price" => "decimal:2",
        "charged_at" => "datetime",
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
