<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tanda tangan elektronik dokter: gambar, nomor SIP, dan PIN. */
class DoctorSignature extends Model
{
    use BelongsToClinic;

    protected $fillable = ["user_id", "sip_number", "image", "pin"];

    protected $hidden = ["pin", "image"];

    protected function casts(): array
    {
        return ["pin" => "hashed"];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
