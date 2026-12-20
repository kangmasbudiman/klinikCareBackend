<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Kamar rawat inap dengan kelas dan tarif per malam. */
class InpatientRoom extends Model
{
    use BelongsToClinic;

    public const CLASSES = [
        "vip" => "VIP",
        "kelas_1" => "Kelas 1",
        "kelas_2" => "Kelas 2",
        "kelas_3" => "Kelas 3",
        "isolasi" => "Isolasi",
        "khusus" => "Khusus",
    ];

    protected $fillable = ["code", "name", "room_class", "daily_rate", "description", "is_active"];

    protected $casts = [
        "daily_rate" => "decimal:2",
        "is_active" => "boolean",
    ];

    protected $appends = ["room_class_label"];

    public function beds(): HasMany
    {
        return $this->hasMany(InpatientBed::class)->orderBy("code");
    }

    public function getRoomClassLabelAttribute(): string
    {
        return self::CLASSES[$this->room_class] ?? $this->room_class;
    }
}
