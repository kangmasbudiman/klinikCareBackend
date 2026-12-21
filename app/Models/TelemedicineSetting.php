<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;

/** Pengaturan telemedisin per klinik: rekening tujuan transfer pasien. */
class TelemedicineSetting extends Model
{
    use BelongsToClinic;

    protected $fillable = [
        "bank_name",
        "account_number",
        "account_name",
        "payment_window_minutes",
        "payment_instructions",
    ];

    protected $casts = [
        "payment_window_minutes" => "integer",
    ];

    /** Pengaturan klinik aktif (dibuat kosong bila belum ada). */
    public static function current(): self
    {
        return self::firstOrCreate([]);
    }

    public function isPaymentReady(): bool
    {
        return filled($this->bank_name) && filled($this->account_number) && filled($this->account_name);
    }
}
