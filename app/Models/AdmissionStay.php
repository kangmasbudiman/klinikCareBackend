<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu periode pasien menempati satu bed (berganti saat pindah kamar). */
class AdmissionStay extends Model
{
    use BelongsToClinic;

    protected $fillable = [
        "admission_id", "inpatient_bed_id", "room_name", "room_class", "bed_code",
        "daily_rate", "started_at", "ended_at",
    ];

    protected $casts = [
        "daily_rate" => "decimal:2",
        "started_at" => "datetime",
        "ended_at" => "datetime",
    ];

    public function admission(): BelongsTo
    {
        return $this->belongsTo(Admission::class);
    }

    /** Jumlah malam = selisih tanggal (hari pindah dihitung di kamar baru). */
    public function nights(?CarbonInterface $until = null): int
    {
        $end = $this->ended_at ?? $until ?? now();
        return (int) $this->started_at->copy()->startOfDay()->diffInDays($end->copy()->startOfDay());
    }
}
