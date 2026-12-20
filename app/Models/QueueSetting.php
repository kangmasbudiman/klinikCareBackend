<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QueueSetting extends Model
{
    use BelongsToClinic;

    use HasFactory;

    protected $fillable = [
        'department_id',
        'prefix',
        'daily_quota',
        'start_number',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * Get the department
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * Check if quota is exceeded for today
     */
    public function isQuotaExceeded(): bool
    {
        $todayCount = Queue::where('department_id', $this->department_id)
            ->today()
            ->whereNotIn('status', ['cancelled'])
            ->count();

        return $todayCount >= $this->daily_quota;
    }

    /**
     * Get remaining quota for today
     */
    public function getRemainingQuota(): int
    {
        $todayCount = Queue::where('department_id', $this->department_id)
            ->today()
            ->whereNotIn('status', ['cancelled'])
            ->count();

        return max(0, $this->daily_quota - $todayCount);
    }

    /**
     * Scope for active settings
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Pengaturan antrian bawaan untuk poli yang belum diatur: aktif, kuota 100,
     * prefix huruf dari nama poli yang belum dipakai poli lain.
     */
    public static function createDefaultFor(Department $department): self
    {
        $used = static::pluck("prefix")->map(fn ($p) => strtoupper($p))->all();
        $name = preg_replace('/^(poli(klinik)?|klinik|unit|ruang)\s+/i', "", trim($department->name));
        $candidates = array_merge(
            str_split(strtoupper(preg_replace('/[^A-Za-z]/', "", $name . $department->code))),
            range("A", "Z"),
        );
        $prefix = collect($candidates)->first(fn ($c) => !in_array($c, $used, true)) ?? "Q";

        return static::create([
            "department_id" => $department->id,
            "prefix" => $prefix,
            "daily_quota" => 100,
            "start_number" => 1,
            "is_active" => true,
        ]);
    }
}
