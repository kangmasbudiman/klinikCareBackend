<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Satu episode rawat inap pasien, dari masuk sampai pulang. */
class Admission extends Model
{
    use BelongsToClinic;

    public const STATUS_ACTIVE = "active";
    public const STATUS_DISCHARGED = "discharged";
    public const STATUS_CANCELLED = "cancelled";

    public const DISCHARGE_TYPES = [
        "sembuh" => "Sembuh",
        "membaik" => "Membaik / kontrol rawat jalan",
        "rujuk" => "Dirujuk",
        "aps" => "Pulang atas permintaan sendiri",
        "meninggal" => "Meninggal",
    ];

    protected $fillable = [
        "admission_number", "patient_id", "medical_record_id", "doctor_id", "inpatient_bed_id",
        "admitted_at", "discharged_at", "status", "admission_diagnosis", "admission_notes",
        "discharge_type", "discharge_diagnosis", "discharge_notes", "created_by", "discharged_by",
    ];

    protected $casts = [
        "admitted_at" => "datetime",
        "discharged_at" => "datetime",
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, "doctor_id");
    }

    public function bed(): BelongsTo
    {
        return $this->belongsTo(InpatientBed::class, "inpatient_bed_id");
    }

    public function stays(): HasMany
    {
        return $this->hasMany(AdmissionStay::class)->orderBy("started_at")->orderBy("id");
    }

    public function notes(): HasMany
    {
        return $this->hasMany(AdmissionNote::class)->orderByDesc("noted_at")->orderByDesc("id");
    }

    public function charges(): HasMany
    {
        return $this->hasMany(AdmissionCharge::class)->orderByDesc("charged_at")->orderByDesc("id");
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    public static function generateNumber(): string
    {
        $prefix = "RI-" . now()->format("ymd") . "-";
        $last = static::where("admission_number", "like", $prefix . "%")
            ->orderByDesc("admission_number")
            ->value("admission_number");
        $next = $last ? ((int) substr($last, -3)) + 1 : 1;

        return $prefix . str_pad((string) $next, 3, "0", STR_PAD_LEFT);
    }

    /**
     * Rincian biaya kamar per periode menginap. Malam dihitung dari selisih
     * tanggal; bila total 0 (masuk & pulang di hari yang sama) dihitung 1 malam.
     *
     * @return array<int, array{room_name:string, room_class:string, bed_code:string, daily_rate:float, nights:int, total:float, started_at:mixed, ended_at:mixed}>
     */
    public function roomCharges(): array
    {
        $stays = $this->stays;
        $rows = $stays->map(fn (AdmissionStay $s) => [
            "room_name" => $s->room_name,
            "room_class" => $s->room_class,
            "bed_code" => $s->bed_code,
            "daily_rate" => (float) $s->daily_rate,
            "nights" => $s->nights(),
            "started_at" => $s->started_at,
            "ended_at" => $s->ended_at,
        ])->all();

        if ($rows && array_sum(array_column($rows, "nights")) === 0) {
            $rows[count($rows) - 1]["nights"] = 1;
        }

        return array_map(fn ($r) => [...$r, "total" => $r["nights"] * $r["daily_rate"]], $rows);
    }

    /** Ringkasan biaya berjalan (kamar + tindakan/obat). */
    public function billingSummary(): array
    {
        $rooms = $this->roomCharges();
        $roomTotal = array_sum(array_column($rooms, "total"));
        $chargeTotal = (float) $this->charges->sum("total_price");

        return [
            "rooms" => $rooms,
            "nights" => array_sum(array_column($rooms, "nights")),
            "room_total" => $roomTotal,
            "charge_total" => $chargeTotal,
            "total" => $roomTotal + $chargeTotal,
        ];
    }
}
